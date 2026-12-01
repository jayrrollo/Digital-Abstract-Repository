<?php
/**
 * keyword_extractor.php
 *
 * A dependency-free implementation of RAKE (Rapid Automatic Keyword
 * Extraction) for pulling representative keywords/phrases out of a block
 * of plain text (e.g. a research abstract). No external libraries, no
 * API calls, no Python — pure PHP, safe to run on your existing stack.
 *
 * How RAKE works, briefly:
 *   1. Split text into candidate phrases at stopwords/punctuation
 *      (so "offline-first research repository for kiosk deployment"
 *      stays together as one candidate, since none of those words are
 *      stopwords, but "repository FOR limited connectivity" splits at
 *      "for").
 *   2. Score each individual word by how often it appears, and how often
 *      it co-occurs with other words in a phrase ("degree").
 *   3. Score each phrase as the sum of its words' scores.
 *   4. Return the highest-scoring phrases as the extracted keywords.
 *
 * This tends to surface multi-word technical terms (e.g. "lan-based
 * digital thesis repository") rather than single generic words, which
 * is usually what you want for tagging academic abstracts.
 */

if (!defined('KEYWORD_EXTRACTOR')) {
  define('KEYWORD_EXTRACTOR', 1);

  /**
   * A reasonably sized English stopword list. These words never start,
   * end, or appear inside a candidate keyword phrase.
   */
  function rake_stopwords(): array {
    static $list = null;
    if ($list !== null) return $list;
    $words = [
      'a','about','above','after','again','against','all','am','an','and','any','are',
      'as','at','be','because','been','before','being','below','between','both','but',
      'by','can','could','did','do','does','doing','down','during','each','few','for',
      'from','further','had','has','have','having','he','her','here','hers','herself',
      'him','himself','his','how','i','if','in','into','is','it','its','itself','just',
      'me','more','most','my','myself','no','nor','not','now','of','off','on','once',
      'only','or','other','our','ours','ourselves','out','over','own','same','she',
      'should','so','some','such','than','that','the','their','theirs','them',
      'themselves','then','there','these','they','this','those','through','to','too',
      'under','until','up','very','was','we','were','what','when','where','which',
      'while','who','whom','why','will','with','would','you','your','yours','yourself',
      'yourselves','also','using','used','use','based','study','studies','research',
      'paper','propose','proposed','present','presents','presented','result','results',
      'show','shows','shown','may','might','one','two','three','among','across',
    ];
    $list = array_fill_keys($words, true);
    return $list;
  }

  /**
   * Split raw text into candidate phrases: runs of consecutive
   * non-stopword words, breaking at stopwords, sentence punctuation,
   * and most other punctuation.
   */
  function rake_candidate_phrases(string $text): array {
    $text = mb_strtolower($text);
    // Normalize punctuation/breaks to a single delimiter character we
    // can split on, while keeping internal hyphens (e.g. "offline-first").
    $text = preg_replace('/[\r\n]+/u', ' . ', $text);
    $text = preg_replace('/[.!?,;:()\[\]{}"\'\/\\\\]+/u', ' . ', $text);

    $words = preg_split('/\s+/u', trim($text));
    $stop  = rake_stopwords();

    $phrases = [];
    $current = [];
    foreach ($words as $w) {
      $w = trim($w, "-. \t");
      if ($w === '' || $w === '.' ) {
        if (!empty($current)) { $phrases[] = $current; $current = []; }
        continue;
      }
      // Reject symbol-heavy garbage (e.g. "+*", "*$+&%", "0# #$%&") that
      // can come from PDFs whose font encoding didn't decode cleanly —
      // a valid word/phrase-fragment must contain at least one real
      // letter, and be mostly letters/digits rather than punctuation.
      $letterCount = preg_match_all('/\p{L}/u', $w);
      $junkCount   = preg_match_all('/[^\p{L}\p{N}\-]/u', $w);
      $isJunk = ($letterCount === 0) || ($junkCount > $letterCount);

      if (isset($stop[$w]) || is_numeric($w) || mb_strlen($w) < 2 || $isJunk) {
        if (!empty($current)) { $phrases[] = $current; $current = []; }
        continue;
      }
      $current[] = $w;
    }
    if (!empty($current)) { $phrases[] = $current; }

    return $phrases; // array of arrays-of-words
  }

  /**
   * Run RAKE over $text and return up to $topN keyword phrases, ranked
   * highest-scoring first. Each result is
   *   ['phrase' => 'offline-first research repository', 'score' => 12.5]
   */
  function extract_keywords(string $text, int $topN = 10): array {
    $text = trim($text);
    if ($text === '') return [];

    $phrases = rake_candidate_phrases($text);
    if (empty($phrases)) return [];

    // word_freq[w]   = how many times w appears across all candidates
    // word_degree[w] = sum of (phrase length - 1) for every phrase w appears in,
    //                  i.e. how many OTHER words it co-occurs with, counted
    //                  once per co-occurrence
    $word_freq   = [];
    $word_degree = [];

    foreach ($phrases as $phrase) {
      $len = count($phrase);
      foreach ($phrase as $w) {
        $word_freq[$w]   = ($word_freq[$w]   ?? 0) + 1;
        $word_degree[$w] = ($word_degree[$w] ?? 0) + ($len - 1);
      }
    }
    // degree should include the word's own frequency (RAKE convention:
    // degree(w) = co-occurrences + freq(w))
    foreach ($word_freq as $w => $f) {
      $word_degree[$w] = ($word_degree[$w] ?? 0) + $f;
    }

    $word_score = [];
    foreach ($word_freq as $w => $f) {
      $word_score[$w] = $word_degree[$w] / $f; // degree/frequency ratio
    }

    // Score each distinct phrase as the sum of its words' scores.
    $phrase_scores = []; // phraseText => score
    $phrase_display = []; // phraseText => original-cased display form
    foreach ($phrases as $phrase) {
      $key = implode(' ', $phrase);
      if (isset($phrase_scores[$key])) continue; // already scored this exact phrase
      $score = 0.0;
      foreach ($phrase as $w) {
        $score += $word_score[$w] ?? 0;
      }
      $phrase_scores[$key] = $score;
    }

    arsort($phrase_scores);

    $out = [];
    $i = 0;
    foreach ($phrase_scores as $phrase => $score) {
      if ($i >= $topN) break;
      // skip single-character junk or anything degenerate
      if (mb_strlen($phrase) < 3) continue;
      // defense in depth: every word in the phrase was already validated
      // when candidates were built, but double-check the whole phrase is
      // majority real letters before it's ever offered as a tag.
      $letterCount = preg_match_all('/\p{L}/u', $phrase);
      $totalCount  = mb_strlen(preg_replace('/\s+/', '', $phrase));
      if ($totalCount === 0 || ($letterCount / $totalCount) < 0.6) continue;
      $out[] = ['phrase' => $phrase, 'score' => round($score, 3)];
      $i++;
    }
    return $out;
  }

  /**
   * Convenience wrapper: extract keywords and return just the phrase
   * strings, title-cased, ready to insert as tags
   * (e.g. into tbl_researchtags.researchTagName).
   */
  function extract_keyword_tags(string $text, int $topN = 8): array {
    $kw = extract_keywords($text, $topN);
    return array_map(function ($row) {
      return mb_convert_case($row['phrase'], MB_CASE_TITLE, 'UTF-8');
    }, $kw);
  }

  /* =====================================================================
   * APA-STYLE KEYWORDS
   *
   * APA 7 asks for 3-5 keywords that name the main concepts of the
   * study, written in lowercase except proper nouns and acronyms
   * (e.g. "Android application, animal anatomy, 3D model").
   *
   * Rules used here:
   *   1. If the abstract already ends with an author-written line
   *      ("Keywords:", "Key words:", "Mga Susing Salita:"), those are the
   *      official keywords and are used first.
   *   2. Otherwise (or to top up to 3), short phrases of 1-3 words are
   *      generated from the title's main topic and the abstract, favoring
   *      terms that appear in the title and subject terms from the school
   *      categories (categorizer.php).
   *   3. In both cases, BENEFICIARIES are never returned: the people,
   *      institution or place the study is for (the "for/at/in/to ..."
   *      part of the title, words such as students, learners, residents,
   *      Grade 8, and place/institution names such as Tagaytay, barangay,
   *      college, national high school).
   * ===================================================================== */

  /** Extra words that never start, end or form a generated keyword. */
  function apa_extra_stopwords(): array {
    static $list = null;
    if ($list !== null) return $list;
    $words = [
      // research-report verbs and filler
      'aim','aimed','aims','develop','developed','developing','designed',
      'evaluate','evaluated','evaluation','assess','assessed','determine','determined',
      'conclude','concludes','concluded','conclusion','findings','finding','future','work',
      'provide','provides','provided','help','helps','helped','allow','allows','let','lets',
      'include','includes','included','including','follow','followed','following','gather',
      'gathered','obtain','obtained','obtains','interpret','interpreted','composed','rated',
      'ready','effective','effectively','overall','mean','means','highest','lowest',
      'excellent','good','new','various','several','many','within','well','able','ability',
      'researchers','researcher','respondents','respondent','questionnaire','survey','surveys',
      'interviews','interview','testing','tested','test','unit','integration','acceptance',
      'procedure','prototype','prototyping','methodology','method',
      'existing','current','proposed','make','makes',
      'made','given','give','gives','need','needs','often','also','however','thus','therefore',
      'whether','because','since','towards','toward','via','per','etc','like','first','second',
      'third','four','five','six','seven','eight','nine','ten','year','years','day','days',
      'way','ways','part','parts','number','numbers','type','types','set','sets','area','areas',
      'study','studies','paper','project',
      'users','user','use','used','using','based',
      'learn','teach','interactively','readily','real',
      'time','hour','hours','any','every','able','still','even','much','less','lot',
      'affecting','affect','affects','influencing','influence','enhancing','enhance','improving',
      'improve','increasing','increase','receiving','developing','supporting','toward',
      'effects','effect','impact','factors','selected','among','basis','lived','experiences',
      // Filipino function words (for Filipino-language abstracts)
      'ang','ng','sa','na','mga','at','ay','para','ito','iyon','nito','kung','upang','dahil',
      'si','ni','kay','nang','pag','pagkatapos','bilang','tungkol','isang','ating','kanilang',
      'paggamit','nakasulat','ikalawang','unang','ikatlong','ikaapat','taon','antas','pagsasama',
      'epekto','bisa','kahalagahan','mula','hanggang',
    ];
    $list = array_fill_keys($words, true);
    return $list;
  }

  /**
   * Words that never make a keyword on their own but are fine INSIDE a
   * longer phrase (e.g. "system" alone is too vague, "queueing system"
   * is fine; "learning" alone is vague, "mobile learning" is fine).
   */
  function apa_weak_single_words(): array {
    return array_fill_keys([
      'system','application','app','tool','data','information','learning','teaching',
      'interactive','model','design','management','monitoring','service','services',
      'quality','skills','performance','practices','strategies','analysis','assessment',
      'program','training','users','online','digital','web','mobile','smart','based',
      'systems','applications','tools','process','approach','level','levels','testing',
      'development','models','students','study',
    ], true);
  }

  /** Population / beneficiary nouns: a keyword ending in one of these names WHO, not WHAT. */
  function apa_population_nouns(): array {
    return array_fill_keys([
      'student','students','learner','learners','pupil','pupils','teacher','teachers',
      'faculty','instructor','instructors','educator','educators','resident','residents',
      'tourist','tourists','visitor','visitors','guest','guests','client','clients',
      'customer','customers','consumer','consumers','employee','employees','worker','workers',
      'staff','personnel','respondent','respondents','participant','participants','member',
      'members','user','users','youth','children','child','parent','parents','farmer',
      'farmers','household','households','community','communities','citizen','citizens',
      'patient','patients','elderly','seniors','women','men','people','population','owners',
      'entrepreneurs','vendors','millennials','graduates','alumni','officials','administrators',
      'mag-aaral','guro','residente',
    ], true);
  }

  /** Place / institution words: a keyword containing one of these names WHERE or WHICH INSTITUTION. */
  function apa_place_institution_words(): array {
    return array_fill_keys([
      'tagaytay','cavite','philippines','philippine-based','luzon','manila','calabarzon',
      'amadeo','silang','alfonso','mendez','indang','barangay','brgy','municipality',
      'province','city','town','college','university','school','schools','academy',
      'institute','cct','deped','ched','shs','jhs','elementary','sekondarya','elementarya',
    ], true);
  }

  /** Split "Keywords: a, b, c" (or Filipino "Mga Susing Salita:") off the abstract. */
  function apa_split_author_keywords(string $text): array {
    $pattern = '/\b(?:key\s*words?|index\s+terms|mga\s+susing\s+salita|susing\s+salita)\s*[:\-–—]\s*(.+)$/isu';
    if (!preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE)) return [[], $text];
    $raw  = $m[1][0];
    // stop at the first blank line / obvious next section
    $raw  = preg_split('/\n\s*\n|\b(?:introduction|chapter\s+\d|i\.\s+introduction)\b/iu', $raw)[0];
    $parts = preg_split('/\s*[,;•·]\s*/u', trim($raw));
    $out = [];
    foreach ($parts as $p) {
      $p = trim(preg_replace('/\s+/u', ' ', $p), " .\t\r\n");
      if ($p === '' || mb_strlen($p) > 60) continue;
      $out[] = $p;
    }
    $rest = trim(substr($text, 0, $m[0][1]));   // byte offset
    return [$out, $rest];
  }

  /** Lowercase word tokens of a string (letters, digits, inner hyphens). */
  function apa_tokens(string $s): array {
    $s = mb_strtolower($s, 'UTF-8');
    $s = preg_replace('/[’\']s\b/u', '', $s);
    preg_match_all('/[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*/u', $s, $m);
    return $m[0];
  }

  /**
   * Split a title into its topic part and its beneficiary part.
   * The beneficiary part is what follows the LAST " for / at / in / to /
   * among " that introduces a population, institution or place
   * ("... Using Android Application for Tagaytay City National High
   * School" -> topic "Interactive 3D Animal Dissection Using Android
   * Application", beneficiary "Tagaytay City National High School").
   */
  function apa_split_title(string $title): array {
    $t = trim(preg_replace('/\s+/u', ' ', $title));
    if ($t === '') return ['', ''];
    if (preg_match_all('/\s(for|at|in|to|among|of)\s/iu', $t, $mm, PREG_OFFSET_CAPTURE)) {
      $pop = apa_population_nouns();
      $plc = apa_place_institution_words();
      // walk from the last connector backwards; take the earliest one whose
      // tail is entirely "beneficiary-like" (population/place words, proper
      // nouns, grade levels)
      $cut = null;
      $end = strlen($t);
      for ($i = count($mm[0]) - 1; $i >= 0; $i--) {
        $pos  = $mm[0][$i][1];                          // byte offset (PREG_OFFSET_CAPTURE)
        $from = $pos + strlen($mm[0][$i][0]);
        $seg  = substr($t, $from, $end - $from);
        if (apa_tail_is_beneficiary($seg, $pop, $plc)) { $cut = $pos; $end = $pos; } else { break; }
      }
      if ($cut !== null && $cut > 0) {
        return [trim(substr($t, 0, $cut)), trim(substr($t, $cut))];
      }
    }
    return [$t, ''];
  }

  /**
   * Does one title segment ("for Tourists", "of Picnic Grove, Tagaytay
   * City", "at the Office") name a population, place or institution?
   * Yes when its last word is a population noun (students, residents...),
   * or it contains a place/institution word (Tagaytay, barangay, school,
   * office, department...).
   */
  function apa_tail_is_beneficiary(string $seg, array $pop, array $plc): bool {
    $stop = rake_stopwords();
    $toks = array_values(array_filter(apa_tokens($seg), fn($w) => !isset($stop[$w])));
    if (!$toks) return false;
    if (isset($pop[end($toks)])) return true;
    foreach ($toks as $w) {
      if (isset($plc[$w]) || $w === 'office' || $w === 'department' || $w === 'barangay') return true;
    }
    return false;
  }

  /** Is this keyword about a beneficiary rather than a concept of the study? */
  function apa_is_beneficiary(string $phrase, array $benefTokens): bool {
    $toks = apa_tokens($phrase);
    if (!$toks) return true;
    $pop = apa_population_nouns();
    $plc = apa_place_institution_words();
    if (isset($pop[end($toks)])) return true;                    // "... students", "residents"
    foreach ($toks as $w) {
      if (isset($plc[$w])) return true;                            // Tagaytay, barangay, college...
      if (isset($benefTokens[$w])) return true;                    // words from the title's "for ..." part
    }
    if (preg_match('/\bgrade\s*\d+|\b(first|second|third|fourth)\s+year\b|\b(senior|junior)\s+high\b|\bhigh\s+school\b/iu', $phrase)) return true;
    return false;
  }

  /** Seed phrases from all school categories (domain vocabulary). */
  function apa_domain_terms(): array {
    static $terms = null;
    if ($terms !== null) return $terms;
    $terms = [];
    if (!function_exists('categorizer_default_categories')) {
      $cat = __DIR__ . '/categorizer.php';
      if (is_file($cat)) require_once $cat;
    }
    if (function_exists('categorizer_default_categories')) {
      foreach (categorizer_default_categories() as $seeds) {
        foreach ($seeds as $s) $terms[implode(' ', apa_tokens($s))] = true;
      }
    }
    return $terms;
  }

  /** Known product / proper names and acronyms, with their correct spelling. */
  function apa_known_casing(): array {
    return [
      'android'=>'Android','ios'=>'iOS','arduino'=>'Arduino','raspberry'=>'Raspberry','pi'=>'Pi',
      'geogebra'=>'GeoGebra','firebase'=>'Firebase','php'=>'PHP','mysql'=>'MySQL','javascript'=>'JavaScript',
      'flutter'=>'Flutter','kotlin'=>'Kotlin','unity'=>'Unity','openai'=>'OpenAI','api'=>'API',
      'ai'=>'AI','ar'=>'AR','vr'=>'VR','iot'=>'IoT','qr'=>'QR','rfid'=>'RFID','sms'=>'SMS','gps'=>'GPS',
      'gis'=>'GIS','iso'=>'ISO','nlp'=>'NLP','ui'=>'UI','ux'=>'UX','lan'=>'LAN','pos'=>'POS',
      'sme'=>'SME','msme'=>'MSME','msmes'=>'MSMEs','servqual'=>'SERVQUAL','covid-19'=>'COVID-19',
      'filipino'=>'Filipino','english'=>'English','araling'=>'Araling','panlipunan'=>'Panlipunan',
      'tds'=>'TDS','hmi'=>'HMI','ph'=>'pH','uv'=>'UV','4ps'=>'4Ps','tvl'=>'TVL','stem'=>'STEM',
      'hrm'=>'HRM','csr'=>'CSR','ict'=>'ICT',
    ];
  }

  /**
   * APA casing: lowercase, except proper nouns and acronyms. A word keeps
   * its capitals when it is a known name/acronym, mixes letters and
   * digits ("3D"), or is never written in lowercase in the abstract.
   */
  function apa_case(string $phrase, string $evidenceText): string {
    $known = apa_known_casing();
    $words = preg_split('/\s+/u', trim($phrase));
    $out = [];
    foreach ($words as $w) {
      $lw = mb_strtolower($w, 'UTF-8');
      if (isset($known[$lw])) { $out[] = $known[$lw]; continue; }
      if (strpos($lw, '-') !== false) {                 // e.g. arduino-based -> Arduino-based
        $parts = explode('-', $lw);
        $out[] = implode('-', array_map(fn($p) => $known[$p] ?? (preg_match('/\d/', $p) && preg_match('/\p{L}/u', $p) ? mb_strtoupper($p, 'UTF-8') : $p), $parts));
        continue;
      }
      if (preg_match('/\d/u', $w) && preg_match('/\p{L}/u', $w)) { $out[] = mb_strtoupper($w, 'UTF-8'); continue; } // 3D, 25010-based stays digits
      // proper noun if the abstract writes it capitalized and never lowercase
      $q = preg_quote($lw, '/');
      $lowerUse = preg_match('/(?<![\p{L}\p{N}])' . $q . '(?![\p{L}\p{N}])/u', $evidenceText);
      $capUse   = preg_match('/(?<![\p{L}\p{N}])' . preg_quote(mb_convert_case($lw, MB_CASE_TITLE, 'UTF-8'), '/') . '(?![\p{L}\p{N}])/u', $evidenceText)
               || preg_match('/(?<![\p{L}\p{N}])' . preg_quote(mb_strtoupper($lw, 'UTF-8'), '/') . '(?![\p{L}\p{N}])/u', $evidenceText);
      if (!$lowerUse && $capUse && preg_match('/(?<=[a-z,;]\s)' . preg_quote(mb_convert_case($lw, MB_CASE_TITLE, 'UTF-8'), '/') . '\b/u', $evidenceText)) {
        $out[] = mb_convert_case($lw, MB_CASE_TITLE, 'UTF-8');   // mid-sentence capital = proper noun
      } elseif (!$lowerUse && preg_match('/(?<![\p{L}])' . preg_quote(mb_strtoupper($lw, 'UTF-8'), '/') . '(?![\p{L}])/u', $evidenceText) && mb_strlen($lw) <= 6) {
        $out[] = mb_strtoupper($lw, 'UTF-8');                      // acronym such as OSES, TDS
      } else {
        $out[] = $lw;
      }
    }
    return str_replace('-and-', ' and ', implode(' ', $out));
  }

  /** Fixed "X and Y" concepts that must not be split at "and". */
  function apa_and_compounds(): array {
    return ['food and beverage','earth and space','research and development','hotel and restaurant',
            'travel and tours','reading and writing','listening and speaking','teaching and learning',
            'rest and recreation','arts and crafts','sales and marketing','supply and demand'];
  }

  /** Candidate phrases (1-3 words) from text, split at stopwords and punctuation. */
  function apa_candidate_runs(string $text): array {
    $stop  = rake_stopwords() + apa_extra_stopwords();
    // grade/year levels and school levels describe WHO, never WHAT
    $text  = preg_replace('/\bgrade\s*\d+\b|\b(first|second|third|fourth)\s+year\b|\b(senior|junior)\s+high\s+school\b|\bhigh\s+school\b/iu', ' , ', $text);
    foreach (apa_and_compounds() as $c) {
      $text = preg_replace('/\b' . str_replace(' ', '\s+', preg_quote($c, '/')) . '\b/iu', str_replace(' ', '-', $c), $text);
    }
    $text  = preg_replace('/[“”"()\[\]{}]/u', ' , ', $text);
    $chunks = preg_split('/[.!?,;:\n\r\/]+|\s[–—-]\s/u', $text);
    $runs = [];
    foreach ($chunks as $chunk) {
      $cur = [];
      foreach (apa_tokens($chunk) as $w) {
        $isNum = preg_match('/^\d+(?:\.\d+)?$/u', $w);
        if (isset($stop[$w]) || $isNum || mb_strlen($w) < 2) {
          if ($cur) { $runs[] = $cur; $cur = []; }
          continue;
        }
        $cur[] = $w;
      }
      if ($cur) $runs[] = $cur;
    }
    return $runs;
  }

  /**
   * APA-style keywords for one study.
   *
   * @param string $abstractText  abstract text (may end with "Keywords: ...")
   * @param string $title         research title (used for the main topic and
   *                              to recognise the beneficiary part)
   * @param int    $max           APA: 3-5 keywords
   * @return array list of ['keyword' => string, 'source' => 'author'|'generated']
   */
  function extract_apa_keywords(string $abstractText, string $title = '', int $max = 5, int $min = 3): array {
    $max = max(1, min(5, $max));
    [$titleTopic, $titleBenef] = apa_split_title($title);
    $stop = rake_stopwords() + apa_extra_stopwords();

    // words that only appear in the beneficiary part of the title
    $topicTok = array_flip(apa_tokens($titleTopic));
    $benefTokens = [];
    foreach (apa_tokens($titleBenef) as $w) {
      if (!isset($stop[$w]) && !isset($topicTok[$w])) $benefTokens[$w] = true;
    }

    [$authorKw, $body] = apa_split_author_keywords($abstractText);
    $evidence = $body !== '' ? $body : $abstractText;

    $chosen = [];   // lowercase key => ['keyword','source']
    $seenTok = [];  // for redundancy checks
    $banned = [];   // sub-phrases of beneficiary phrases (filled below)
    $add = function (string $phrase, string $source) use (&$chosen, &$seenTok, &$banned, $benefTokens, $evidence, $max) {
      if (count($chosen) >= $max) return;
      $toks = apa_tokens($phrase);
      if ($source === 'generated' && isset($banned[implode(' ', $toks)])) return;
      if (!$toks || apa_is_beneficiary($phrase, $benefTokens)) return;
      $key = implode(' ', $toks);
      if (isset($chosen[$key])) return;
      $stem = fn($w) => preg_replace('/(?<=[a-z])s$/u', '', $w);   // forms ~ form
      foreach ($seenTok as $okey => $other) {
        $a = array_diff(array_map($stem, $toks), array_map($stem, $other));
        $b = array_diff(array_map($stem, $other), array_map($stem, $toks));
        if (!$a) return;                                       // already covered by a chosen keyword
        if (!$b) {                                             // more specific than a chosen keyword
          if ($chosen[$okey]['source'] === 'author') return;   // never replace the author's keyword
          unset($chosen[$okey], $seenTok[$okey]);              // e.g. "filtration" -> "Arduino-based filtration"
          continue;
        }
        if (count(array_intersect(array_map($stem, $toks), array_map($stem, $other))) >= 2) return; // near-duplicate
      }
      $chosen[$key] = [
        'keyword' => $source === 'author' ? apa_case($phrase, $evidence . ' ' . $phrase) : apa_case($phrase, $evidence),
        'source'  => $source,
      ];
      $seenTok[$key] = $toks;
    };

    // 1. author-written keywords
    foreach ($authorKw as $k) $add($k, 'author');
    if (count($chosen) >= $min && $authorKw) return array_values($chosen);

    // 2. generated keywords
    $domain = apa_domain_terms();
    $weak   = apa_weak_single_words();
    $titleTokSet = $topicTok;
    $scores = [];
    $runs = array_merge(apa_candidate_runs($titleTopic), apa_candidate_runs($evidence));
    $titleRuns = apa_candidate_runs($titleTopic);
    $titleNgrams = [];
    foreach ($titleRuns as $r) {
      for ($n = 1; $n <= 3; $n++) for ($i = 0; $i + $n <= count($r); $i++) $titleNgrams[implode(' ', array_slice($r, $i, $n))] = true;
    }
    $endsRun = [];   // n-gram => true when it ends at the end of a phrase (its head noun)
    foreach ($runs as $r) {
      $L = count($r);
      for ($n = 1; $n <= 3; $n++) {
        for ($i = 0; $i + $n <= $L; $i++) {
          $g = implode(' ', array_slice($r, $i, $n));
          $scores[$g] = ($scores[$g] ?? 0) + 1;
          if ($i + $n === $L) $endsRun[$g] = true;
        }
      }
    }
    // "solo parents" is a beneficiary, so "solo" alone must not survive either
    foreach (array_keys($scores) as $g) {
      if (apa_is_beneficiary($g, $benefTokens)) {
        $bt = explode(' ', $g);
        for ($n = 1; $n <= count($bt); $n++) for ($i = 0; $i + $n <= count($bt); $i++) $banned[implode(' ', array_slice($bt, $i, $n))] = true;
      }
    }
    $ranked = [];
    foreach ($scores as $g => $tf) {
      if (isset($banned[$g])) continue;
      $toks = explode(' ', $g);
      $n = count($toks);
      $last = end($toks);
      if ($n === 1 && (isset($weak[$g]) || mb_strlen($g) < 4)) continue;
      if ($n === 1 && !isset($titleNgrams[$g]) && !isset($domain[$g]) && $tf < 4) continue;
      if (preg_match('/(ed|ly)$/u', $last) && !isset($domain[$g])) continue;   // verb/adverb endings: "collected", "interactively"
      if (preg_match('/ly$/u', $toks[0])) continue;
      // a multi-word phrase that is neither in the title nor a subject term
      // must appear at least twice in the abstract ("forms come" appears once)
      if ($n >= 2 && !isset($titleNgrams[$g]) && !isset($domain[$g]) && $tf < 2) continue;
      $s = $tf;
      if (isset($titleNgrams[$g])) $s += isset($endsRun[$g]) ? 4 + $n : 1;  // main topic of the title (full concepts only)
      if (isset($domain[$g]))      $s += 2.5;              // subject term of a school category
      if ($n >= 2)                 $s += 1.0 * ($n - 1);   // specific multi-word concept
      if (!isset($endsRun[$g])) continue;                   // must end at the head noun: "3D animal dissection", not "interactive 3D"
      $s += 2.0;
      if ($n === 1)                $s -= 1.0;              // APA keywords are usually short phrases
      if ($n === 3 && !isset($titleNgrams[$g]) && $tf < 2) $s -= 2; // rare 3-word fragments
      $ranked[$g] = $s;
    }
    arsort($ranked);
    // APA allows 3-5: the 4th and 5th keyword must be strong, otherwise stop at 3
    foreach ($ranked as $g => $sc) {
      if (count($chosen) >= $max) break;
      if (count($chosen) >= $min && $sc < 6) break;
      $add($g, 'generated');
    }
    return array_values($chosen);
  }

  /** Just the keyword strings (convenience for display). */
  function extract_apa_keyword_list(string $abstractText, string $title = '', int $max = 5): array {
    return array_column(extract_apa_keywords($abstractText, $title, $max), 'keyword');
  }
}
