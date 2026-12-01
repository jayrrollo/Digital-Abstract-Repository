<?php
/**
 * pdf_text_extractor.php
 *
 * Minimal, dependency-free plain-text extraction from PDF files. Works by
 * reading the PDF's internal structure directly:
 *   1. Find every "stream ... endstream" block (PDFs store page content as
 *      compressed byte streams).
 *   2. Decompress any that use FlateDecode (the standard PDF compression —
 *      what nearly every PDF produced by Word, LibreOffice, browsers, or a
 *      LaTeX toolchain uses).
 *   3. Inside each decompressed stream, find the text-showing operators
 *      (Tj, TJ, ', ") and pull the string content out of them — both the
 *      ordinary "(literal string)" form AND the "<hex string>" form some
 *      PDF generators use instead (common with embedded/subset fonts that
 *      map custom glyph-index codes to real characters via a per-font
 *      ToUnicode CMap).
 *   4. For hex-string text, resolve each font's own ToUnicode CMap (by
 *      walking the PDF's object graph: content-stream font tag -> the
 *      page/resource dict's /Font entry -> that font object -> its
 *      /ToUnicode stream) and use it to decode glyph codes back to real
 *      Unicode text, tracking which font is active via Tf operators as the
 *      content stream is scanned.
 *   5. Decode PDF literal-string escape sequences and concatenate
 *      everything.
 *
 * This is NOT a full PDF parser — it won't handle every PDF in existence
 * (e.g. scanned/image-only PDFs with no real text layer, CID/Type0 fonts
 * with 2-byte codes split across multiple distinct encodings in ways this
 * doesn't anticipate, or encrypted PDFs). For a thesis repository where
 * abstracts are produced as normal text documents exported to PDF by a
 * variety of tools (Word, LibreOffice, Google Docs, LaTeX, etc.), this
 * covers the overwhelming majority of real files. If a PDF genuinely has
 * no extractable text layer, this returns an empty string rather than
 * throwing, so callers should treat an empty result as "nothing to
 * extract from," not as an error.
 */

if (!defined('PDF_TEXT_EXTRACTOR')) {
  define('PDF_TEXT_EXTRACTOR', 1);

  /**
   * Decode a PDF literal string's escape sequences, e.g. \( \) \\ \n \r \t
   * and octal escapes like \101.
   */
  function pdf_decode_literal_string(string $s): string {
    $out = '';
    $len = strlen($s);
    for ($i = 0; $i < $len; $i++) {
      $c = $s[$i];
      if ($c === '\\' && $i + 1 < $len) {
        $n = $s[$i + 1];
        switch ($n) {
          case 'n': $out .= "\n"; $i++; break;
          case 'r': $out .= "\r"; $i++; break;
          case 't': $out .= "\t"; $i++; break;
          case 'b': case 'f': $i++; break; // drop backspace/formfeed
          case '(': $out .= '('; $i++; break;
          case ')': $out .= ')'; $i++; break;
          case '\\': $out .= '\\'; $i++; break;
          default:
            if (ctype_digit($n)) {
              // up to 3 octal digits
              $oct = '';
              $j = $i + 1;
              while ($j < $len && $j < $i + 4 && ctype_digit($s[$j]) && $s[$j] < '8') {
                $oct .= $s[$j];
                $j++;
              }
              if ($oct !== '') {
                $out .= chr(octdec($oct) & 0xFF);
                $i = $j - 1;
              } else {
                $out .= $n;
                $i++;
              }
            } else {
              $out .= $n; // unknown escape — keep the literal char
              $i++;
            }
        }
      } else {
        $out .= $c;
      }
    }
    return $out;
  }

  /**
   * Convert a single Unicode codepoint to a UTF-8 character. Returns ''
   * for an invalid/zero codepoint rather than throwing.
   */
  function pdf_codepoint_to_utf8(int $cp): string {
    if ($cp <= 0) return '';
    try {
      return mb_chr($cp, 'UTF-8');
    } catch (\Throwable $e) {
      return '';
    }
  }

  /**
   * Decode a ToUnicode CMap "destination" hex value (one bfchar/bfrange
   * target) into UTF-8. The destination is UTF-16BE and may be more than
   * one code unit (including surrogate pairs for codepoints above U+FFFF,
   * or a short multi-character sequence for ligature-style mappings).
   */
  function pdf_cmap_dest_hex_to_utf8(string $hex): string {
    $bytes = @hex2bin($hex);
    if ($bytes === false) return '';
    $out = '';
    $len = strlen($bytes);
    for ($i = 0; $i + 1 < $len; $i += 2) {
      $unit = (ord($bytes[$i]) << 8) | ord($bytes[$i + 1]);
      if ($unit >= 0xD800 && $unit <= 0xDBFF && $i + 3 < $len) {
        $unit2 = (ord($bytes[$i + 2]) << 8) | ord($bytes[$i + 3]);
        if ($unit2 >= 0xDC00 && $unit2 <= 0xDFFF) {
          $cp = (($unit - 0xD800) << 10) + ($unit2 - 0xDC00) + 0x10000;
          $out .= pdf_codepoint_to_utf8($cp);
          $i += 2;
          continue;
        }
      }
      $out .= pdf_codepoint_to_utf8($unit);
    }
    return $out;
  }

  /**
   * Parse a ToUnicode CMap stream (the decompressed content of a
   * /ToUnicode font's referenced stream object) into a glyph-code -> real
   * Unicode text map, plus the byte width of each glyph code (from
   * begincodespacerange — almost always 1 or 2 bytes).
   */
  function pdf_parse_tounicode_cmap(string $cmap): array {
    $codeLen = 1;
    if (preg_match('/begincodespacerange\s*<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $cmap, $m)) {
      $codeLen = (int) (strlen($m[1]) / 2);
      if ($codeLen < 1) $codeLen = 1;
    }

    $map = [];

    // beginbfchar ... endbfchar: pairs of <srcCode> <dstUnicodeHex>
    if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $cmap, $blocks)) {
      foreach ($blocks[1] as $block) {
        if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $pairs)) {
          foreach ($pairs[1] as $i => $srcHex) {
            $map[hexdec($srcHex)] = pdf_cmap_dest_hex_to_utf8($pairs[2][$i]);
          }
        }
      }
    }

    // beginbfrange ... endbfrange: either
    //   <srcLo> <srcHi> <dstLo>              (sequential range)
    //   <srcLo> <srcHi> [ <dst1> <dst2> ... ] (explicit per-code list)
    if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $cmap, $blocks)) {
      foreach ($blocks[1] as $block) {
        // Array form first, then strip those matches out so the scalar
        // form below doesn't also try (and fail) to match the same text.
        if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*\[(.*?)\]/s', $block, $arrm)) {
          foreach ($arrm[1] as $i => $loHex) {
            $lo = hexdec($loHex);
            $hi = hexdec($arrm[2][$i]);
            preg_match_all('/<([0-9A-Fa-f]+)>/', $arrm[3][$i], $vals);
            $code = $lo;
            foreach ($vals[1] as $vhex) {
              if ($code > $hi) break;
              $map[$code] = pdf_cmap_dest_hex_to_utf8($vhex);
              $code++;
            }
          }
          $block = preg_replace('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*\[(.*?)\]/s', '', $block);
        }
        if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $sm)) {
          foreach ($sm[1] as $i => $loHex) {
            $lo = hexdec($loHex);
            $hi = hexdec($sm[2][$i]);
            $dstStart = hexdec($sm[3][$i]);
            for ($code = $lo; $code <= $hi; $code++) {
              $map[$code] = pdf_codepoint_to_utf8($dstStart + ($code - $lo));
            }
          }
        }
      }
    }

    return ['codeLen' => $codeLen, 'map' => $map];
  }

  /**
   * Decode a run of hex digits (the inside of a PDF "<...>" hex string)
   * using a font's parsed ToUnicode CMap.
   */
  function pdf_decode_hex_run(string $hex, array $cmap): string {
    $hex = preg_replace('/\s+/', '', $hex);
    if ($hex === '' || $hex === null) return '';
    if (strlen($hex) % 2 !== 0) $hex = substr($hex, 0, -1);
    $codeLen = $cmap['codeLen'] ?? 1;
    $map = $cmap['map'] ?? [];
    $byteLen = max(2, $codeLen * 2); // hex chars per glyph code
    $out = '';
    for ($i = 0; $i + $byteLen <= strlen($hex); $i += $byteLen) {
      $code = hexdec(substr($hex, $i, $byteLen));
      if (isset($map[$code])) {
        $out .= $map[$code];
      }
    }
    return $out;
  }

  /**
   * Parse every "N 0 obj ... endobj" object in a raw PDF file into
   * [objectNumber => ['dict' => dictionary text, 'stream' => decoded
   * stream bytes or null]]. This is a shallow, regex-based pass (not a
   * full PDF parser) good enough to resolve the indirect references
   * needed for font/ToUnicode lookup. If an object number is defined more
   * than once (an incrementally-updated PDF), the later definition in the
   * file wins, since that's the more recent revision.
   */
  function pdf_parse_all_objects(string $data): array {
    $objects = [];
    if (!preg_match_all('/(\d+)\s+0\s+obj(.*?)endobj/s', $data, $m, PREG_SET_ORDER)) {
      return $objects;
    }
    foreach ($m as $om) {
      $num = (int) $om[1];
      $body = $om[2];
      $streamText = null;
      $dict = $body;
      if (preg_match('/^(.*?)stream\r?\n(.*?)\r?\nendstream/s', $body, $sm)) {
        $dict = $sm[1];
        $raw = $sm[2];
        if (stripos($dict, 'FlateDecode') !== false) {
          $dec = @gzuncompress($raw);
          if ($dec === false) $dec = @gzinflate(substr($raw, 2));
          if ($dec !== false) $streamText = $dec;
        } else {
          $streamText = $raw;
        }
      }
      $objects[$num] = ['dict' => $dict, 'stream' => $streamText];
    }
    return $objects;
  }

  /**
   * Pull "/Name N 0 R" pairs out of a dictionary body into $map (by
   * reference), e.g. a /Font resource dict like "<</F1 16 0 R/F2 26 0
   * R>>" becomes ['F1' => 16, 'F2' => 26].
   */
  function pdf_extract_name_to_obj_refs(string $dictBody, array &$map): void {
    if (preg_match_all('/\/([A-Za-z0-9_#.+-]+)\s+(\d+)\s+0\s+R/', $dictBody, $mm)) {
      foreach ($mm[1] as $i => $name) {
        $map[$name] = (int) $mm[2][$i];
      }
    }
  }

  /**
   * Build a map of content-stream font tag (e.g. "F1", as used in "/F1 12
   * Tf") to the font object's number, by finding every "/Font" resource
   * entry in the PDF (inline dict or indirect reference) and resolving
   * what it points to. This doesn't try to tie a font tag to a specific
   * page's Resources dict — for the simple, few-page cover/abstract PDFs
   * this repository handles, scanning every object for a /Font key is
   * sufficient and considerably simpler than full Resources resolution.
   */
  function pdf_build_tag_to_font_map(array $objects): array {
    $map = [];
    foreach ($objects as $obj) {
      $dict = $obj['dict'];
      if (preg_match('/\/Font\s+(\d+)\s+0\s+R/', $dict, $fm)) {
        $target = (int) $fm[1];
        if (isset($objects[$target])) {
          pdf_extract_name_to_obj_refs($objects[$target]['dict'], $map);
        }
      }
      if (preg_match('/\/Font\s*<<(.*?)>>/s', $dict, $fm2)) {
        pdf_extract_name_to_obj_refs($fm2[1], $map);
      }
    }
    return $map;
  }

  /**
   * Build [fontObjectNumber => parsedCMap] for every font object in the
   * PDF that declares a /ToUnicode stream.
   */
  function pdf_build_font_cmaps(array $objects): array {
    $cmaps = [];
    foreach ($objects as $num => $obj) {
      $dict = $obj['dict'];
      if (stripos($dict, '/Type/Font') === false && stripos($dict, '/Type /Font') === false) {
        continue;
      }
      if (!preg_match('/\/ToUnicode\s+(\d+)\s+0\s+R/', $dict, $tm)) {
        continue;
      }
      $cmapNum = (int) $tm[1];
      if (!isset($objects[$cmapNum]) || $objects[$cmapNum]['stream'] === null) {
        continue;
      }
      $cmaps[$num] = pdf_parse_tounicode_cmap($objects[$cmapNum]['stream']);
    }
    return $cmaps;
  }

  /**
   * Pull text out of one decompressed PDF content stream.
   * Handles, in document order (so hex strings are decoded with whichever
   * font was most recently selected via Tf):
   *   /FontTag size Tf              (font selection — tracked, not emitted)
   *   (literal string) Tj / ' / "
   *   <hex string> Tj / ' / "       (decoded via that font's ToUnicode CMap)
   *   [ (str) -120 (str2) <hex> ... ] TJ
   *
   * $tagToFontObj and $fontCmaps (both optional) enable hex-string
   * decoding; without them, hex strings are silently skipped (this is the
   * same behavior as before hex support existed) while literal-string
   * extraction is unchanged.
   */
  function pdf_extract_text_from_content_stream(string $stream, array $tagToFontObj = [], array $fontCmaps = []): string {
    $out = '';
    $currentCmap = null;

    $re = '/(?:\/([A-Za-z0-9_#.+-]+)\s+[-\d.]+\s+Tf)'
        . '|(?:<([0-9A-Fa-f\s]*)>\s*(?:Tj|\'|"))'
        . '|(?:\(((?:[^()\\\\]|\\\\.)*)\)\s*(?:Tj|\'|"))'
        . '|(?:\[((?:[^\[\]]|\\\\.)*)\]\s*TJ)'
        . '/s';

    if (!preg_match_all($re, $stream, $matches, PREG_SET_ORDER)) {
      return '';
    }

    foreach ($matches as $m) {
      if (isset($m[1]) && $m[1] !== '') {
        // Font selection (Tf) — switch the active CMap, emit nothing.
        $tag = $m[1];
        $currentCmap = (isset($tagToFontObj[$tag]) && isset($fontCmaps[$tagToFontObj[$tag]]))
          ? $fontCmaps[$tagToFontObj[$tag]]
          : null;
        continue;
      }
      if (array_key_exists(2, $m) && $m[0] !== '' && $m[0][0] === '<') {
        // Hex-string Tj/'/"
        if ($currentCmap) {
          $out .= pdf_decode_hex_run($m[2], $currentCmap) . ' ';
        }
        continue;
      }
      if (isset($m[3]) && $m[0] !== '' && $m[0][0] === '(') {
        // Literal-string Tj/'/"
        $out .= pdf_decode_literal_string($m[3]) . ' ';
        continue;
      }
      if (isset($m[4]) && $m[0] !== '' && $m[0][0] === '[') {
        // TJ array — may mix literal and hex strings.
        $inner = $m[4];
        if (preg_match_all('/<([0-9A-Fa-f\s]*)>|\(((?:[^()\\\\]|\\\\.)*)\)/s', $inner, $parts, PREG_SET_ORDER)) {
          foreach ($parts as $p) {
            if ($p[0] !== '' && $p[0][0] === '<') {
              if ($currentCmap) $out .= pdf_decode_hex_run($p[1], $currentCmap);
            } elseif ($p[0] !== '' && $p[0][0] === '(') {
              $out .= pdf_decode_literal_string($p[2]);
            }
          }
        }
        $out .= ' ';
      }
    }

    return $out;
  }

  /**
   * Extract all plain text from a PDF file on disk.
   * Returns '' (not an exception) if nothing could be extracted — callers
   * should treat that as "no text layer available," not a fatal error.
   */
  function extract_text_from_pdf(string $absPath): string {
    if (!is_file($absPath) || !is_readable($absPath)) return '';

    $data = @file_get_contents($absPath);
    if ($data === false || $data === '') return '';

    $text = '';

    // Resolve the PDF's font objects once up front, so hex-encoded text
    // (common with fonts subsetted by Word/LibreOffice/Chrome's "Save as
    // PDF" and similar tools) can be decoded via each font's own
    // ToUnicode CMap. A PDF with no hex-encoded text at all simply
    // produces empty maps here, which is harmless.
    $objects     = pdf_parse_all_objects($data);
    $tagToFont   = pdf_build_tag_to_font_map($objects);
    $fontCmaps   = pdf_build_font_cmaps($objects);

    // Find every "stream\r?\n ... \r?\nendstream" block, together with the
    // dictionary text immediately before it (so we can check its /Filter).
    if (!preg_match_all(
      '/<<(.*?)>>\s*stream\r?\n(.*?)\r?\nendstream/s',
      $data,
      $matches,
      PREG_SET_ORDER
    )) {
      return '';
    }

    foreach ($matches as $m) {
      $dict   = $m[1];
      $stream = $m[2];

      // Only attempt streams that declare FlateDecode (zlib/deflate
      // compression) — the standard for PDF content streams. Anything
      // else (raw, or an image/font stream we don't care about) is
      // skipped rather than guessed at.
      if (strpos($dict, 'FlateDecode') === false) {
        continue;
      }

      $decompressed = @gzuncompress($stream);
      if ($decompressed === false) {
        // Some PDFs have trailing bytes after the zlib data that trip up
        // gzuncompress's strict length check — retry with gzinflate on
        // the raw deflate body (skipping the 2-byte zlib header).
        $decompressed = @gzinflate(substr($stream, 2));
      }
      if ($decompressed === false || $decompressed === '') {
        continue;
      }

      // Only bother parsing streams that actually look like content
      // streams (contain text-showing operators), skipping font/metadata
      // streams that happen to also use FlateDecode. Hex-string text
      // ("<...>Tj") still contains the literal substring "Tj", so this
      // check covers both literal- and hex-encoded content streams.
      if (strpos($decompressed, 'Tj') === false
          && strpos($decompressed, 'TJ') === false
          && strpos($decompressed, "'") === false) {
        continue;
      }

      $text .= pdf_extract_text_from_content_stream($decompressed, $tagToFont, $fontCmaps) . "\n";
    }

    // Collapse excess whitespace for cleaner downstream NLP processing.
    $text = preg_replace('/[ \t]+/', ' ', $text);
    $text = preg_replace('/\n{2,}/', "\n", $text);

    return trim($text);
  }

  /**
   * Many abstract PDFs have a cover-page header (title/authors/adviser/
   * department/etc.) before the actual abstract paragraph. For keyword
   * extraction we want the abstract body itself, not those labels, so
   * this trims everything up to (and including) an "ABSTRACT" marker
   * when one is present. If no such marker is found, the full text is
   * returned unchanged — better to over-include than to silently return
   * nothing.
   */
  function pdf_isolate_abstract_section(string $text): string {
    if (preg_match('/\bABSTRACT\b\s*[:\-]?\s*(.*)/is', $text, $m)) {
      $body = trim($m[1]);
      if ($body !== '') return $body;
    }
    return $text;
  }
}
