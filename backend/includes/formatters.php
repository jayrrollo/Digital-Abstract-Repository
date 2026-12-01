<?php
// includes/formatters.php

/**
 * Always show ONLY the first author + "et al."
 * Example:
 *  - "Juan Dela Cruz, Maria Clara" => "Juan Dela Cruz et al."
 *  - "Juan Dela Cruz"              => "Juan Dela Cruz et al."
 *  - "Reyes, Juan"                 => "Reyes, Juan et al." (treated as single author format)
 */
function authors_et_al(string $authorsRaw): string {
  $s = trim($authorsRaw);
  if ($s === '') return '-';

  // Normalize <br> into newlines
  $s = preg_replace('/<\s*br\s*\/?\s*>/i', "\n", $s);
  $s = str_replace("\r", "", $s);

  // Remove any existing "et al" (avoid "et al. et al.")
  $s = preg_replace('/\bet\s+al\.?/i', '', $s);
  $s = trim(preg_replace('/\s+/', ' ', $s));

  $first = '';

  // 1) Prefer newline-separated authors
  $lines = array_values(array_filter(array_map('trim', explode("\n", $s))));
  if (count($lines) >= 1) {
    $first = $lines[0];
  }

  // 2) If still looks like one line, try other separators to get the FIRST author
  if ($first === $s) {
    if (strpos($s, ';') !== false) {
      $parts = array_values(array_filter(array_map('trim', explode(';', $s))));
      $first = $parts[0] ?? $s;

    } elseif (strpos($s, '|') !== false) {
      $parts = array_values(array_filter(array_map('trim', explode('|', $s))));
      $first = $parts[0] ?? $s;

    } elseif (stripos($s, ' and ') !== false) {
      $parts = array_values(array_filter(array_map('trim', preg_split('/\s+and\s+/i', $s))));
      $first = $parts[0] ?? $s;

    } elseif (strpos($s, ',') !== false) {
      // If exactly 1 comma, could be:
      //  - "Juan Dela Cruz, Maria Clara" (list)  -> take first part
      //  - "Reyes, Juan" (Last, First)          -> keep whole
      $commaCount = substr_count($s, ',');

      if ($commaCount >= 2) {
        $parts = array_values(array_filter(array_map('trim', explode(',', $s))));
        $first = $parts[0] ?? $s;
      } else {
        $before = trim(strstr($s, ',', true)); // text before first comma
        if (preg_match('/\s/', $before)) {
          // has space before comma => likely "First Last, Second..." => list
          $parts = array_values(array_filter(array_map('trim', explode(',', $s))));
          $first = $parts[0] ?? $s;
        } else {
          // likely "Last, First" => single author format, keep full string
          $first = $s;
        }
      }
    }
  }

  $first = trim(preg_replace('/\s+/', ' ', $first));
  if ($first === '') return '-';

  return $first . ' et al.';
}
