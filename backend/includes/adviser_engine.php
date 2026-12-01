<?php
/**
 * adviser_engine.php
 *
 * Research Adviser Specialization & Recommendation module.
 *
 * WHAT IT DOES
 *   1. Identifies each research adviser from the free-text
 *      tbl_research.adviserName field, grouping spelling variants of the
 *      same person ("Prof. Jay R T. Rollo", "JayR T. Rollo", ...) under
 *      one adviser record via a normalized "name key".
 *   2. Derives each adviser's areas of specialization from the research
 *      they have actually supervised (the autoCategory already assigned by
 *      categorizer.php), weighted toward recent work, and combines this
 *      with specializations declared/verified by the Research Head or
 *      Research Coordinator.
 *   3. Recommends advisers for a student's proposed research topic by
 *      combining (a) TF-IDF cosine similarity between the topic and every
 *      study each adviser supervised (similarity_engine.php) with
 *      (b) the affinity between the topic's subject categories
 *      (categorizer.php) and the adviser's specialization strengths.
 *
 * SCHOOL-SPECIFIC CATEGORIES
 *   Every category belongs to a school (categorizer_school_profiles()).
 *   A study is categorized with its own school's categories, an
 *   adviser can only be given verified specializations from the
 *   adviser's school, and a recommendation for a school categorizes
 *   the topic with that school's categories and ranks only that
 *   school's advisers.
 *
 * DESIGN NOTES
 *   - The pure functions (name keys, profile building, recommendation)
 *     take plain arrays and have no mysqli dependency, so they can be
 *     unit-tested and every score can be explained.
 *   - The database functions follow the same guarded, self-healing
 *     pattern used elsewhere in this project (CREATE TABLE IF NOT EXISTS,
 *     column checks), so the feature works on an install that has not
 *     run the NLP migration yet (it then categorizes from titles live).
 *   - No foreign keys on the new tables, for the same reason given in
 *     sdg_schema_migration.sql; the application keeps them consistent.
 */

if (!defined('ADVISER_ENGINE')) {
  define('ADVISER_ENGINE', 1);

  require_once __DIR__ . '/categorizer.php';
  require_once __DIR__ . '/similarity_engine.php';

  /* =====================================================================
   * Tunable constants (documented so they can be justified in the paper)
   * ===================================================================== */

  /** Weight of content similarity in the final recommendation score. */
  define('ADVISER_W_CONTENT', 0.60);
  /** Weight of category/specialization affinity in the final score. */
  define('ADVISER_W_CATEGORY', 0.40);
  /**
   * TF-IDF cosine similarity at which content evidence is treated as
   * "full strength" (1.0). Similarities between a short topic statement
   * and an abstract rarely exceed ~0.30, so raw cosine values are scaled
   * against this ceiling instead of against 1.0.
   */
  define('ADVISER_CONTENT_CEILING', 0.30);
  /** Number of advised studies at which a category strength saturates. */
  define('ADVISER_STRENGTH_SATURATION', 3.0);
  /** A declared (staff-verified) specialization counts as this many studies. */
  define('ADVISER_DECLARED_WEIGHT', 2.0);
  /** Studies from the last N years get a recency bonus in the expertise score. */
  define('ADVISER_RECENT_YEARS', 3);
  /** Recency bonus per recent study, in the expertise (display) score. */
  define('ADVISER_RECENT_BONUS', 0.5);
  /** Minimum final score (0-1) for an adviser to be recommended. */
  define('ADVISER_MIN_SCORE', 0.10);
  /**
   * Minimum TF-IDF cosine similarity (on the cleaned text, see
   * adviser_match_tokens) for an advised study to be listed under
   * "Similar studies they advised" and to count as content evidence.
   */
  define('ADVISER_SIMILAR_MIN', 0.06);
  /** How many times a study's title is repeated in its matching text (titles are the most representative words). */
  define('ADVISER_TITLE_WEIGHT', 2);

  /* =====================================================================
   * 1. Name normalization (pure)
   * ===================================================================== */

  /** Honorifics stripped from the START of a name. */
  function adviser_title_tokens(): array {
    return array_fill_keys([
      'prof','professor','dr','doc','engr','eng','chef','mr','mrs','ms','miss',
      'sir','maam','madam','atty','arch','asst','assoc','rev','fr','hon','instr',
    ], true);
  }

  /** Degree/licence suffixes stripped from the END of a name. */
  function adviser_suffix_tokens(): array {
    return array_fill_keys([
      'phd','edd','dit','dba','dpa','mit','msit','mscs','mscpe','mscs','mba','maed',
      'med','mst','ms','ma','mpa','mae','lpt','cpa','rn','ece','ree','cpe','msc',
    ], true);
  }

  /** Fold common accented letters so "Peñaredonda" == "Penaredonda". */
  function adviser_fold_accents(string $s): string {
    return strtr($s, [
      'ñ'=>'n','Ñ'=>'n','á'=>'a','à'=>'a','â'=>'a','ä'=>'a','ã'=>'a','é'=>'e','è'=>'e',
      'ê'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','ô'=>'o',
      'ö'=>'o','õ'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c',
    ]);
  }

  /**
   * Normalized identity key for an adviser name.
   *
   * Lowercases, folds accents, drops parenthesized text and punctuation,
   * strips leading honorifics and trailing degree suffixes, then joins
   * the remaining tokens WITHOUT spaces, so spacing differences in
   * initials collapse together:
   *   "Prof. Jay R T. Rollo"  -> "jayrtrollo"
   *   "JayR T. Rollo"         -> "jayrtrollo"
   *   "Juan dela Cruz, MIT"   -> "juandelacruz"
   * Returns '' when nothing name-like remains.
   */
  function adviser_name_key(string $name): string {
    $n = mb_strtolower(trim($name), 'UTF-8');
    if ($n === '') return '';
    $n = adviser_fold_accents($n);
    $n = preg_replace('/\(.*?\)/u', ' ', $n);
    $n = str_replace(["ma'am", 'ma’am'], 'maam', $n);
    $n = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $n);
    $tokens = preg_split('/\s+/u', trim($n), -1, PREG_SPLIT_NO_EMPTY);
    if (!$tokens) return '';

    $titles = adviser_title_tokens();
    while (count($tokens) > 1 && isset($titles[$tokens[0]])) array_shift($tokens);

    $suffixes = adviser_suffix_tokens();
    while (count($tokens) > 1 && isset($suffixes[$tokens[count($tokens) - 1]])) array_pop($tokens);

    $key = implode('', $tokens);
    return mb_substr($key, 0, 190, 'UTF-8');
  }

  /* =====================================================================
   * 2. Category helpers (pure)
   * ===================================================================== */

  /**
   * Specialization list for a school (= that school's category names).
   * null / unknown school = every category (used for "All schools").
   */
  function adviser_category_list(?string $departmentName = null): array {
    if ($departmentName === null || trim($departmentName) === '') {
      return array_keys(categorizer_default_categories());
    }
    return categorizer_category_names_for_department($departmentName);
  }

  /**
   * departmentID => list of category names, for building school-aware
   * forms. $departments is a list of ['id' => ..., 'name' => ...].
   */
  function adviser_department_category_map(array $departments): array {
    $map = [];
    foreach ($departments as $d) {
      $map[(int)$d['id']] = adviser_category_list((string)$d['name']);
    }
    return $map;
  }

  /**
   * Category of one study: the stored autoCategory when it is a real
   * category; otherwise categorized live from the abstract text, falling
   * back to the title (same "content first, title last" rule as the rest
   * of the NLP pipeline).
   */
  function adviser_study_category(array $study): string {
    $deptName = (string)($study['departmentName'] ?? '');
    $valid = array_flip(adviser_category_list($deptName));
    $stored = trim((string)($study['autoCategory'] ?? ''));
    // A stored category from another school (e.g. saved before the
    // school-specific lists existed) is not trusted; recategorize live.
    if ($stored !== '' && isset($valid[$stored])) return $stored;

    $text = trim((string)($study['abstractText'] ?? ''));
    if ($text === '') $text = (string)($study['title'] ?? '');
    if ($text === '') return 'Uncategorized';
    return categorize_text($text, categorizer_categories_for_department($deptName))['category'];
  }

  /* =====================================================================
   * 3. Profile building (pure)
   * ===================================================================== */

  /**
   * Attach each study to its adviser and compute specialization data.
   *
   * @param array $advisers  [adviserID => ['id','name','departmentID','status','declared'=>[category,...]]]
   * @param array $studies   list of ['id','title','year','adviserID','autoCategory','abstractText', ...]
   * @param int   $currentYear
   * @return array [adviserID => adviser + 'studies','categoryCounts','recentCounts','expertise','totalStudies']
   *   'expertise' is a list of ['category','studies','recent','declared','score','strength'],
   *   sorted strongest first.
   */
  function adviser_build_profiles(array $advisers, array $studies, int $currentYear): array {
    $profiles = [];
    foreach ($advisers as $aid => $a) {
      $a['studies'] = [];
      $a['categoryCounts'] = [];
      $a['recentCounts'] = [];
      // Only verified specializations that belong to the adviser's school
      // count (they may be left over if the adviser changed school).
      $allowed = array_flip(adviser_category_list($a['departmentName'] ?? null));
      $a['declared'] = array_values(array_filter(array_unique($a['declared'] ?? []), fn($c) => isset($allowed[$c])));
      $profiles[$aid] = $a;
    }

    foreach ($studies as $s) {
      $aid = $s['adviserID'] ?? null;
      if ($aid === null || !isset($profiles[$aid])) continue;
      $cat = $s['category'] ?? adviser_study_category($s);
      $s['category'] = $cat;
      $profiles[$aid]['studies'][] = $s;
      if ($cat === 'Uncategorized') continue;
      $profiles[$aid]['categoryCounts'][$cat] = ($profiles[$aid]['categoryCounts'][$cat] ?? 0) + 1;
      if ((int)($s['year'] ?? 0) >= $currentYear - ADVISER_RECENT_YEARS + 1) {
        $profiles[$aid]['recentCounts'][$cat] = ($profiles[$aid]['recentCounts'][$cat] ?? 0) + 1;
      }
    }

    foreach ($profiles as $aid => &$p) {
      usort($p['studies'], function ($x, $y) {
        return [(int)($y['year'] ?? 0), (string)($x['title'] ?? '')] <=> [(int)($x['year'] ?? 0), (string)($y['title'] ?? '')];
      });
      $cats = array_unique(array_merge(array_keys($p['categoryCounts']), $p['declared']));
      $exp = [];
      foreach ($cats as $c) {
        $n        = (int)($p['categoryCounts'][$c] ?? 0);
        $recent   = (int)($p['recentCounts'][$c] ?? 0);
        $declared = in_array($c, $p['declared'], true);
        $exp[] = [
          'category' => $c,
          'studies'  => $n,
          'recent'   => $recent,
          'declared' => $declared,
          'score'    => round($n + $recent * ADVISER_RECENT_BONUS + ($declared ? ADVISER_DECLARED_WEIGHT : 0), 2),
          'strength' => adviser_category_strength($n, $declared),
        ];
      }
      usort($exp, function ($x, $y) {
        return [$y['score'], $y['studies'], $x['category']] <=> [$x['score'], $x['studies'], $y['category']];
      });
      $p['expertise'] = $exp;
      $p['totalStudies'] = count($p['studies']);
    }
    unset($p);
    return $profiles;
  }

  /** Strength (0-1) of an adviser in one category. */
  function adviser_category_strength(int $studies, bool $declared): float {
    $evidence = $studies + ($declared ? ADVISER_DECLARED_WEIGHT : 0.0);
    return round(min(1.0, $evidence / ADVISER_STRENGTH_SATURATION), 4);
  }

  /* =====================================================================
   * 4. Recommendation (pure)
   * ===================================================================== */

  /**
   * Words that appear in almost every capstone title/abstract of this
   * college and say nothing about WHAT a study is about: the type of
   * output ("system", "application", "web-based"), the research process
   * ("developed", "evaluated", "respondents", "ISO"), and the institution
   * or place ("City College of Tagaytay", "school", "barangay").
   *
   * Without this list, a topic such as "Inventory management system for a
   * coffee shop" was matched to "2D Mapping and Management System for
   * Tagaytay Memorial Park" only because both contain "management system".
   * Listed in singular form; adviser_stem() is applied before the check.
   */
  function adviser_generic_words(): array {
    static $list = null;
    if ($list !== null) return $list;
    $words = [
      // kind of output
      'system','application','app','software','program','platform','tool','prototype','website','site',
      'web','based','online','digital','computerized','automated','integrative','interactive','smart',
      'management','information','solution','module','feature','function','functionality',
      // research process & write-up
      'develop','developed','developing','development','design','designed','designing','create','created',
      'implement','implemented','implementation','propose','proposed','aim','aimed','objective','goal',
      'evaluate','evaluated','evaluation','assess','assessed','assessment','test','tested','testing','unit',
      'integration','acceptance','researcher','research','respondent','participant','survey','questionnaire',
      'interview','iso','mean','overall','weighted','rated','rating','interpreted','excellent','very','good',
      'effective','effectively','efficient','efficiency','usability','reliability','portability',
      'maintainability','compatibility','quality','characteristic','standard','criteria',
      'methodology','method','model','prototyping','iterative','agile','waterfall','sdlc','framework',
      'conceptual','theoretical','diagram','context','case','fishbone','finding','conclude','concluded',
      'conclusion','recommend','recommended','recommendation','future','version','deployment','ready',
      'keyword','abstract','chapter','provide','provided','help','helped','allow','allows','enable',
      'make','need','needed','new','current','existing','problem','process','user','end','client',
      'customer','member','people','person','individual','student','faculty','staff','personnel','teacher',
      'one','two','three','first','second','well','able','within','various','many','among','toward',
      // institution & place
      'city','college','cct','tagaytay','cavite','philippine','philippines','school','university',
      'institution','national','integrated','senior','high','office','department','barangay','municipality',
      'province','local','community','area','computer','studies',
    ];
    $list = [];
    foreach ($words as $w) $list[adviser_stem($w)] = true;
    return $list;
  }

  /**
   * Light English stemmer so different forms of a word match:
   *   systems/system, studies/study, archive/archived/archiving,
   *   monitor/monitoring, detect/detected/detecting.
   * Deliberately simple (suffix stripping only) so results stay explainable.
   */
  function adviser_stem(string $w): string {
    $len = mb_strlen($w, 'UTF-8');
    if ($len <= 3 || preg_match('/\d/', $w)) return $w;
    $end = fn(string $suffix) => mb_substr($w, -mb_strlen($suffix, 'UTF-8'), null, 'UTF-8') === $suffix;

    if ($len > 4 && $end('ies')) {
      $w = mb_substr($w, 0, -3, 'UTF-8') . 'y';
    } elseif ($len > 4 && $end('s') && !$end('ss') && !$end('us') && !$end('is')) {
      $w = mb_substr($w, 0, -1, 'UTF-8');
    }
    $len = mb_strlen($w, 'UTF-8');
    if ($len > 5 && $end('ing')) {
      $w = mb_substr($w, 0, -3, 'UTF-8');
    } elseif ($len > 4 && $end('ed') && !$end('eed')) {
      $w = mb_substr($w, 0, -2, 'UTF-8');
    }
    // archive/archiv(ing): drop a final silent "e"
    if (mb_strlen($w, 'UTF-8') > 4 && mb_substr($w, -1, null, 'UTF-8') === 'e') {
      $w = mb_substr($w, 0, -1, 'UTF-8');
    }
    return $w;
  }

  /** Short (2-character) words worth keeping: common technology abbreviations. */
  function adviser_short_terms(): array {
    return array_fill_keys(['ai', 'ar', 'vr', 'xr', 'ml', 'ui', 'ux', 'qr', 'os', 'ip', 'pc'], true);
  }

  /**
   * Meaningful words of a text for adviser matching, in text order, each
   * as [stem, word as written]. Hyphenated words are split ("arduino-based" ->
   * "arduino"), word forms are folded (adviser_stem), and generic capstone
   * words are removed (adviser_generic_words).
   *
   * @return array list of [stem, surfaceWord]
   */
  function adviser_match_pairs(string $text): array {
    $text = str_replace(['-', '–', '—', '/', '_'], ' ', $text);
    $stop  = adviser_generic_words();
    $short = adviser_short_terms();
    $out = [];
    foreach (tfidf_tokenize($text) as $w) {
      $len = mb_strlen($w, 'UTF-8');
      // keep 2-character words only if they are tech terms or contain a digit ("3d", "2d")
      if ($len < 3 && !isset($short[$w]) && !preg_match('/\d/', $w)) continue;
      $stem = adviser_stem($w);
      if (isset($stop[$stem])) continue;
      $out[] = [$stem, $w];
    }
    return $out;
  }

  /** Meaningful (stemmed) words of a text for adviser matching. */
  function adviser_match_tokens(string $text): array {
    return array_column(adviser_match_pairs($text), 0);
  }

  /**
   * Rank advisers for a proposed research topic.
   *
   * final = W_CONTENT * contentScore + W_CATEGORY * categoryAffinity
   *   contentScore     = min(1, mean(top-2 cosine similarities between the
   *                      topic and the adviser's studies) / CONTENT_CEILING)
   *   categoryAffinity = sum over categories c of
   *                      P(topic in c) * strength(adviser, c)
   *   where P(topic in c) is the topic's normalized category-score share.
   *
   * Text matching (content score) uses only MEANINGFUL words: generic
   * capstone words (system, web-based, developed, respondents, City
   * College of Tagaytay, ...) are removed and word forms are folded
   * (archive/archiving, systems/system); see adviser_match_tokens().
   * A study counts as related (and is listed under "Similar studies")
   * only if its similarity >= ADVISER_SIMILAR_MIN and it shares at least
   * two meaningful words with the topic, or one word in its title.
   *
   * An adviser is recommended only if final >= ADVISER_MIN_SCORE AND
   * there is evidence of fit: at least one related study, or a staff-
   * verified specialization in one of the topic's main categories.
   *
   * @param string $topic     the student's proposed title/description
   * @param array  $profiles  from adviser_build_profiles()
   * @param int    $topN
   * @param bool   $includeAll  true = return every adviser with its scores (for staff testing)
   * @param int    $departmentID  >0 = only rank this school's advisers and
   *                              categorize the topic with this school's categories
   * @param string $departmentName name of that school (used to pick its categories)
   * @return array ['ok'=>bool, 'error'=>?string, 'topicCategories'=>[cat=>share], 'results'=>[...]]
   */
  function adviser_recommend(string $topic, array $profiles, int $topN = 5, bool $includeAll = false,
                             int $departmentID = 0, string $departmentName = ''): array {
    $topic = trim($topic);
    $out = ['ok' => false, 'error' => null, 'topicCategories' => [], 'results' => [],
            'departmentID' => $departmentID, 'departmentName' => $departmentName];

    if ($departmentID > 0) {
      $profiles = array_filter($profiles, fn($p) => (int)($p['departmentID'] ?? 0) === $departmentID);
    }

    if (count(tfidf_tokenize($topic)) < 2) {
      $out['error'] = 'Please describe your topic in a few more words (for example, a working title).';
      return $out;
    }
    $topicPairs  = adviser_match_pairs($topic);
    $topicTokens = array_column($topicPairs, 0);
    if (!$topicTokens) {
      $out['error'] = 'Please describe what your study is about (for example, the problem, the users, or the technology), '
                    . 'not only the type of system.';
      return $out;
    }
    $topicSet = []; // stem => the word as the student wrote it (for display)
    foreach ($topicPairs as [$stem, $word]) if (!isset($topicSet[$stem])) $topicSet[$stem] = $word;

    // ---- Topic category distribution ----
    $cat = categorize_text($topic, $departmentID > 0 ? categorizer_categories_for_department($departmentName) : null, 0.0);
    $sum = 0.0;
    foreach ($cat['all_scores'] as $s) if ($s > 0) $sum += $s;
    $p = [];
    if ($sum > 0) {
      foreach ($cat['all_scores'] as $c => $s) if ($s > 0) $p[$c] = $s / $sum;
      arsort($p);
    }
    $out['topicCategories'] = array_map(fn($v) => round($v, 4), $p);

    // ---- Content similarity against every supervised study ----
    // Both the topic and each study are reduced to their meaningful words
    // (adviser_match_tokens), and the title is weighted ADVISER_TITLE_WEIGHT
    // times, so studies match on WHAT they are about, not on generic words.
    $docs = [];
    $docSets = [];
    $titleSets = [];
    foreach ($profiles as $aid => $prof) {
      if (($prof['status'] ?? 'Active') !== 'Active') continue;
      foreach ($prof['studies'] as $s) {
        $docKey = 's' . $s['id'];
        $title  = (string)($s['title'] ?? '');
        $tokens = adviser_match_tokens(str_repeat($title . ' . ', ADVISER_TITLE_WEIGHT) . ($s['abstractText'] ?? ''));
        $docs[$docKey]      = implode(' ', $tokens);
        $docSets[$docKey]   = array_flip($tokens);
        $titleSets[$docKey] = array_flip(adviser_match_tokens($title));
      }
    }
    $sims = [];
    if ($docs) {
      foreach (find_most_similar(implode(' ', $topicTokens), $docs, count($docs), 0.0) as $row) {
        $sims[$row['id']] = (float)$row['score'];
      }
    }

    // ---- Score each active adviser ----
    $results = [];
    foreach ($profiles as $aid => $prof) {
      if (($prof['status'] ?? 'Active') !== 'Active') continue;
      if (empty($prof['studies']) && empty($prof['declared'])) continue;

      $studySims = [];
      foreach ($prof['studies'] as $s) {
        $docKey = 's' . $s['id'];
        $score  = $sims[$docKey] ?? 0.0;
        // The topic's words that this study also contains, as the student
        // wrote them (shown so every listed study visibly relates to the topic).
        $shared = [];
        $titleHit = false;
        foreach ($topicSet as $stem => $word) {
          if (!isset($docSets[$docKey][$stem])) continue;
          $shared[] = $word;
          if (isset($titleSets[$docKey][$stem])) $titleHit = true;
        }
        // A study counts as related only when it is similar enough AND
        // shares at least two meaningful words with the topic, or one word
        // that is in its title. Otherwise it only shares a stray word
        // somewhere in its abstract, which is not evidence of fit.
        if ($score < ADVISER_SIMILAR_MIN || (count($shared) < 2 && !$titleHit)) $score = 0.0;
        $studySims[] = ['study' => $s, 'score' => $score, 'matched' => array_slice($shared, 0, 4)];
      }
      usort($studySims, fn($x, $y) => $y['score'] <=> $x['score']);
      $top = array_slice(array_column($studySims, 'score'), 0, 2);
      $rawContent = $top ? array_sum($top) / count($top) : 0.0;
      $content = min(1.0, $rawContent / ADVISER_CONTENT_CEILING);

      $strengths = [];
      foreach ($prof['expertise'] as $e) $strengths[$e['category']] = $e;
      $affinity = 0.0;
      $reasons = [];
      $verifiedFit = false; // staff-verified specialization in one of the topic's main categories
      foreach ($p as $c => $share) {
        if (!isset($strengths[$c])) continue;
        $affinity += $share * $strengths[$c]['strength'];
        if ($share >= 0.15 && $strengths[$c]['declared']) $verifiedFit = true;
        if ($share >= 0.15) {
          $reasons[] = [
            'category' => $c,
            'studies'  => $strengths[$c]['studies'],
            'declared' => $strengths[$c]['declared'],
          ];
        }
      }
      $affinity = min(1.0, $affinity);

      $final = ADVISER_W_CONTENT * $content + ADVISER_W_CATEGORY * $affinity;

      $similar = [];
      foreach ($studySims as $ss) {
        if ($ss['score'] <= 0.0 || count($similar) >= 3) break;
        $similar[] = [
          'id'      => $ss['study']['id'],
          'title'   => $ss['study']['title'],
          'year'    => $ss['study']['year'] ?? null,
          'score'   => round($ss['score'], 4),
          'matched' => $ss['matched'],
        ];
      }

      // An adviser is only suggested when there is real evidence of fit:
      // at least one advised study related to the topic, or a specialization
      // in the topic's area verified by the research office. Category share
      // alone is not enough, because broad categories (e.g. "Software &
      // Mobile Development") cover almost every topic.
      $eligible = ($similar !== []) || $verifiedFit;

      $results[] = [
        'adviserID'    => $aid,
        'name'         => $prof['name'],
        'departmentID' => $prof['departmentID'] ?? null,
        'final'        => round($final, 4),
        'percent'      => (int)round($final * 100),
        'content'      => round($content, 4),
        'rawContent'   => round($rawContent, 4),
        'affinity'     => round($affinity, 4),
        'reasons'      => $reasons,
        'similar'      => $similar,
        'eligible'     => $eligible,
        'totalStudies' => $prof['totalStudies'] ?? count($prof['studies']),
        'expertise'    => array_slice($prof['expertise'], 0, 3),
      ];
    }

    usort($results, function ($x, $y) {
      return [$y['final'], $y['totalStudies'], $x['name']] <=> [$x['final'], $x['totalStudies'], $y['name']];
    });

    if (!$includeAll) {
      $results = array_values(array_filter($results, fn($r) => $r['eligible'] && $r['final'] >= ADVISER_MIN_SCORE));
      $results = array_slice($results, 0, $topN);
    }

    $out['ok'] = true;
    $out['results'] = $results;
    return $out;
  }

  /* =====================================================================
   * 5. Database layer
   * ===================================================================== */

  function adviser_table_exists(mysqli $conn, string $table): bool {
    $t = $conn->real_escape_string($table);
    $res = $conn->query("SHOW TABLES LIKE '{$t}'");
    return $res && $res->num_rows > 0;
  }

  function adviser_column_exists(mysqli $conn, string $table, string $column): bool {
    $t = $conn->real_escape_string($table);
    $c = $conn->real_escape_string($column);
    $res = $conn->query("SHOW COLUMNS FROM `{$t}` LIKE '{$c}'");
    return $res && $res->num_rows > 0;
  }

  /** Create the module's tables if they do not exist yet. Returns true when ready. */
  function adviser_ensure_tables(mysqli $conn): bool {
    if (adviser_table_exists($conn, 'tbl_advisers')
        && adviser_table_exists($conn, 'tbl_adviseralias')
        && adviser_table_exists($conn, 'tbl_adviserspecialization')) {
      return true;
    }
    $ok = true;
    try {
    $ok = $conn->query("
      CREATE TABLE IF NOT EXISTS tbl_advisers (
        adviserID        INT UNSIGNED NOT NULL AUTO_INCREMENT,
        adviserName      VARCHAR(150) NOT NULL,
        departmentID     INT UNSIGNED NULL,
        adviserStatus    ENUM('Active','Inactive') NOT NULL DEFAULT 'Active',
        adviserCreatedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        adviserUpdatedAt TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (adviserID),
        KEY idx_adviser_department (departmentID),
        KEY idx_adviser_status (adviserStatus)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ") && $ok;
    $ok = $conn->query("
      CREATE TABLE IF NOT EXISTS tbl_adviseralias (
        aliasKey  VARCHAR(190) NOT NULL,
        adviserID INT UNSIGNED NOT NULL,
        PRIMARY KEY (aliasKey),
        KEY idx_alias_adviser (adviserID)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ") && $ok;
    $ok = $conn->query("
      CREATE TABLE IF NOT EXISTS tbl_adviserspecialization (
        adviserSpecID INT UNSIGNED NOT NULL AUTO_INCREMENT,
        adviserID     INT UNSIGNED NOT NULL,
        category      VARCHAR(100) NOT NULL,
        verifiedBy    INT UNSIGNED NULL,
        createdAt     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (adviserSpecID),
        UNIQUE KEY uq_adviser_category (adviserID, category),
        KEY idx_spec_category (category)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ") && $ok;
    } catch (Throwable $e) {
      error_log('adviser_ensure_tables failed: ' . $e->getMessage());
      return false;
    }
    if (!$ok) error_log('adviser_ensure_tables failed: ' . $conn->error);
    return $ok;
  }

  /** Columns each adviser table must have for this module to work. */
  function adviser_required_columns(): array {
    return [
      'tbl_advisers'              => ['adviserID', 'adviserName', 'departmentID', 'adviserStatus'],
      'tbl_adviseralias'          => ['aliasKey', 'adviserID'],
      'tbl_adviserspecialization' => ['adviserSpecID', 'adviserID', 'category', 'verifiedBy'],
    ];
  }

  /** Column names a table actually has ([] when the table is missing). */
  function adviser_table_columns(mysqli $conn, string $table): array {
    $cols = [];
    if (!adviser_table_exists($conn, $table)) return $cols;
    $t = $conn->real_escape_string($table);
    if ($res = $conn->query("SHOW COLUMNS FROM `{$t}`")) {
      while ($r = $res->fetch_assoc()) $cols[] = (string)$r['Field'];
      $res->close();
    }
    return $cols;
  }

  /**
   * Adviser tables that EXIST but have a different structure than this
   * module needs (for example, created by hand or by an older version).
   * @return array [table => ['missing' => [...], 'has' => [...]]]
   */
  function adviser_schema_problems(mysqli $conn): array {
    $problems = [];
    foreach (adviser_required_columns() as $table => $need) {
      if (!adviser_table_exists($conn, $table)) continue; // missing tables are simply created
      $has = adviser_table_columns($conn, $table);
      $hasLower = array_map('strtolower', $has);
      $missing = array_values(array_filter($need, fn($c) => !in_array(strtolower($c), $hasLower, true)));
      if ($missing) $problems[$table] = ['missing' => $missing, 'has' => $has];
    }
    return $problems;
  }

  /**
   * Repair: rename every adviser table with the wrong structure to
   * "<table>_old_<timestamp>" (nothing is deleted), then create fresh
   * tables and detect advisers from tbl_research again.
   *
   * If tbl_advisers itself is replaced, its adviserIDs change, so the
   * alias and specialization tables (which point to those IDs) are set
   * aside too and rebuilt.
   *
   * @return array ['ok'=>bool, 'renamed'=>[old=>new], 'created'=>int, 'error'=>string]
   */
  function adviser_repair_tables(mysqli $conn): array {
    $out = ['ok' => false, 'renamed' => [], 'created' => 0, 'error' => ''];
    try {
      $problems = adviser_schema_problems($conn);
      $toRename = array_keys($problems);
      if (isset($problems['tbl_advisers'])) {
        $toRename = array_unique(array_merge($toRename, ['tbl_adviseralias', 'tbl_adviserspecialization']));
      }
      $stamp = date('Ymd_His');
      foreach ($toRename as $table) {
        if (!adviser_table_exists($conn, $table)) continue;
        $new = $table . '_old_' . $stamp;
        if (!$conn->query("RENAME TABLE `{$table}` TO `{$new}`")) {
          $out['error'] = "Could not rename {$table}: " . $conn->error;
          return $out;
        }
        $out['renamed'][$table] = $new;
      }
      if (!adviser_ensure_tables($conn)) {
        $out['error'] = 'Could not create the adviser tables' . ($conn->error ? ': ' . $conn->error : '.');
        return $out;
      }
      $out['created'] = adviser_sync_from_research($conn);
      $out['ok'] = true;
    } catch (Throwable $e) {
      $out['error'] = $e->getMessage();
    }
    return $out;
  }

  /** aliasKey => adviserID */
  function adviser_load_alias_map(mysqli $conn): array {
    $map = [];
    if ($res = $conn->query("SELECT aliasKey, adviserID FROM tbl_adviseralias")) {
      while ($r = $res->fetch_assoc()) $map[(string)$r['aliasKey']] = (int)$r['adviserID'];
      $res->close();
    }
    return $map;
  }

  /**
   * Create an adviser record (and alias) for every adviser name in
   * tbl_research that is not yet known. Safe to call on every page load.
   * @return int number of new advisers created
   */
  function adviser_sync_from_research(mysqli $conn): int {
    $aliasMap = adviser_load_alias_map($conn);

    // name variants with their most common department
    $byKey = [];
    $sql = "SELECT TRIM(adviserName) AS name, departmentID, COUNT(*) AS n
            FROM tbl_research
            WHERE adviserName IS NOT NULL AND TRIM(adviserName) <> ''
            GROUP BY TRIM(adviserName), departmentID";
    if ($res = $conn->query($sql)) {
      while ($r = $res->fetch_assoc()) {
        $key = adviser_name_key((string)$r['name']);
        if ($key === '' || isset($aliasMap[$key])) continue;
        $n = (int)$r['n'];
        if (!isset($byKey[$key])) $byKey[$key] = ['names' => [], 'depts' => []];
        $byKey[$key]['names'][$r['name']] = ($byKey[$key]['names'][$r['name']] ?? 0) + $n;
        $d = (int)$r['departmentID'];
        $byKey[$key]['depts'][$d] = ($byKey[$key]['depts'][$d] ?? 0) + $n;
      }
      $res->close();
    }
    if (!$byKey) return 0;

    $created = 0;
    $insA = $conn->prepare("INSERT INTO tbl_advisers (adviserName, departmentID) VALUES (?, ?)");
    $insK = $conn->prepare("INSERT IGNORE INTO tbl_adviseralias (aliasKey, adviserID) VALUES (?, ?)");
    if (!$insA || !$insK) return 0;
    foreach ($byKey as $key => $info) {
      arsort($info['names']);
      arsort($info['depts']);
      $name = mb_substr((string)array_key_first($info['names']), 0, 150, 'UTF-8');
      $dept = (int)array_key_first($info['depts']);
      $deptOrNull = $dept > 0 ? $dept : null;
      $insA->bind_param('si', $name, $deptOrNull);
      if (!$insA->execute()) continue;
      $aid = (int)$conn->insert_id;
      $insK->bind_param('si', $key, $aid);
      $insK->execute();
      $created++;
    }
    $insA->close();
    $insK->close();
    return $created;
  }

  /**
   * Load advisers with their declared specializations and alias keys.
   * @return array [adviserID => ['id','name','departmentID','departmentName','status','declared'=>[],'aliases'=>[]]]
   */
  function adviser_load_advisers(mysqli $conn): array {
    $advisers = [];
    $sql = "SELECT a.adviserID, a.adviserName, a.departmentID, a.adviserStatus, d.departmentName
            FROM tbl_advisers a
            LEFT JOIN tbl_departments d ON d.departmentID = a.departmentID
            ORDER BY a.adviserName ASC";
    if ($res = $conn->query($sql)) {
      while ($r = $res->fetch_assoc()) {
        $id = (int)$r['adviserID'];
        $advisers[$id] = [
          'id'             => $id,
          'name'           => (string)$r['adviserName'],
          'departmentID'   => $r['departmentID'] !== null ? (int)$r['departmentID'] : null,
          'departmentName' => (string)($r['departmentName'] ?? ''),
          'status'         => (string)$r['adviserStatus'],
          'declared'       => [],
          'aliases'        => [],
        ];
      }
      $res->close();
    }
    if ($res = $conn->query("SELECT adviserID, category FROM tbl_adviserspecialization ORDER BY category ASC")) {
      while ($r = $res->fetch_assoc()) {
        $id = (int)$r['adviserID'];
        if (isset($advisers[$id])) $advisers[$id]['declared'][] = (string)$r['category'];
      }
      $res->close();
    }
    foreach (adviser_load_alias_map($conn) as $key => $id) {
      if (isset($advisers[$id])) $advisers[$id]['aliases'][] = $key;
    }
    return $advisers;
  }

  /**
   * Load every research record that names an adviser, already mapped to
   * an adviserID via the alias table. Uses abstractText/autoCategory when
   * the NLP migration has been applied.
   */
  function adviser_load_studies(mysqli $conn, ?array $aliasMap = null): array {
    $aliasMap = $aliasMap ?? adviser_load_alias_map($conn);
    $hasText = adviser_column_exists($conn, 'tbl_research', 'abstractText');
    $hasCat  = adviser_column_exists($conn, 'tbl_research', 'autoCategory');

    $cols = "r.researchID, r.researchTitle, r.researchYear, r.researchStatus, r.adviserName, r.departmentID, r.abstractPDF, d.departmentName";
    if ($hasText) $cols .= ", r.abstractText";
    if ($hasCat)  $cols .= ", r.autoCategory";

    $studies = [];
    $sql = "SELECT {$cols} FROM tbl_research r
            LEFT JOIN tbl_departments d ON d.departmentID = r.departmentID
            WHERE r.adviserName IS NOT NULL AND TRIM(r.adviserName) <> ''
            ORDER BY r.researchYear DESC, r.researchID DESC";
    if ($res = $conn->query($sql)) {
      while ($r = $res->fetch_assoc()) {
        $key = adviser_name_key((string)$r['adviserName']);
        $studies[] = [
          'id'           => (int)$r['researchID'],
          'title'        => (string)$r['researchTitle'],
          'year'         => (int)$r['researchYear'],
          'status'       => (string)$r['researchStatus'],
          'departmentID' => (int)$r['departmentID'],
          'departmentName' => (string)($r['departmentName'] ?? ''),
          'abstractPDF'  => (string)($r['abstractPDF'] ?? ''),
          'adviserName'  => (string)$r['adviserName'],
          'adviserID'    => $aliasMap[$key] ?? null,
          'abstractText' => $hasText ? (string)($r['abstractText'] ?? '') : '',
          'autoCategory' => $hasCat ? (string)($r['autoCategory'] ?? '') : '',
        ];
      }
      $res->close();
    }
    return $studies;
  }

  /**
   * One-call loader used by the pages: ensures tables, syncs new names,
   * and returns built profiles.
   * @return array ['ready'=>bool, 'created'=>int, 'profiles'=>[], 'studies'=>[]]
   */
  function adviser_load_everything(mysqli $conn): array {
    // 'error' says which step failed and why. Staff pages show it;
    // student pages only show a generic message.
    $empty = ['ready' => false, 'created' => 0, 'profiles' => [], 'studies' => [], 'aliasMap' => [], 'error' => ''];
    $step = 'checking/creating the adviser tables';
    try {
      if (!adviser_ensure_tables($conn)) {
        $empty['error'] = 'Could not find or create the tables tbl_advisers, tbl_adviseralias and tbl_adviserspecialization'
                        . ($conn->error ? ' (MySQL: ' . $conn->error . ')' : '') . '.';
        return $empty;
      }
      $step = 'checking the structure of the adviser tables';
      $problems = adviser_schema_problems($conn);
      if ($problems) {
        $parts = [];
        foreach ($problems as $t => $p) {
          $parts[] = "{$t} is missing column(s) " . implode(', ', $p['missing'])
                   . ' (it has: ' . (implode(', ', $p['has']) ?: 'no columns') . ')';
        }
        $empty['error']        = 'The adviser tables in the database have a different structure than this module needs: '
                               . implode('; ', $parts) . '.';
        $empty['schemaBroken'] = true;
        return $empty;
      }
      $step = 'detecting advisers from tbl_research';
      $created  = adviser_sync_from_research($conn);
      $step = 'loading adviser name variants';
      $aliasMap = adviser_load_alias_map($conn);
      $step = 'loading advisers';
      $advisers = adviser_load_advisers($conn);
      $step = 'loading advised studies';
      $studies  = adviser_load_studies($conn, $aliasMap);
      $step = 'building specialization profiles';
      $profiles = adviser_build_profiles($advisers, $studies, (int)date('Y'));
      return ['ready' => true, 'created' => $created, 'profiles' => $profiles, 'studies' => $studies, 'aliasMap' => $aliasMap, 'error' => ''];
    } catch (Throwable $e) {
      $empty['error'] = 'Failed while ' . $step . ': ' . $e->getMessage()
                      . ' (' . basename($e->getFile()) . ' line ' . $e->getLine() . ')';
      error_log('adviser_load_everything: ' . $empty['error']);
      return $empty;
    }
  }

  /** Map a raw adviserName to its adviserID (for linking from other pages). */
  function adviser_id_for_name(array $aliasMap, string $name): ?int {
    $key = adviser_name_key($name);
    return ($key !== '' && isset($aliasMap[$key])) ? (int)$aliasMap[$key] : null;
  }

  /**
   * Replace an adviser's declared specializations. Only categories of
   * the adviser's school ($departmentName) are accepted.
   */
  function adviser_save_declared(mysqli $conn, int $adviserID, array $categories, int $verifiedBy, ?string $departmentName = null): bool {
    $valid = array_flip(adviser_category_list($departmentName));
    $categories = array_values(array_unique(array_filter(array_map('strval', $categories), fn($c) => isset($valid[$c]))));

    $conn->begin_transaction();
    try {
      $del = $conn->prepare("DELETE FROM tbl_adviserspecialization WHERE adviserID = ?");
      $del->bind_param('i', $adviserID);
      $del->execute();
      $del->close();
      if ($categories) {
        $ins = $conn->prepare("INSERT INTO tbl_adviserspecialization (adviserID, category, verifiedBy) VALUES (?, ?, ?)");
        foreach ($categories as $c) {
          $ins->bind_param('isi', $adviserID, $c, $verifiedBy);
          $ins->execute();
        }
        $ins->close();
      }
      $conn->commit();
      return true;
    } catch (Throwable $e) {
      $conn->rollback();
      error_log('adviser_save_declared failed: ' . $e->getMessage());
      return false;
    }
  }

  /**
   * Merge adviser $sourceID into $targetID: name variants (aliases) and
   * declared specializations move to the target, then the source record
   * is removed. Research records follow automatically, because they are
   * linked through the alias keys.
   */
  function adviser_merge(mysqli $conn, int $sourceID, int $targetID): bool {
    if ($sourceID <= 0 || $targetID <= 0 || $sourceID === $targetID) return false;
    $conn->begin_transaction();
    try {
      $u = $conn->prepare("UPDATE tbl_adviseralias SET adviserID = ? WHERE adviserID = ?");
      $u->bind_param('ii', $targetID, $sourceID);
      $u->execute();
      $u->close();

      $c = $conn->prepare("INSERT IGNORE INTO tbl_adviserspecialization (adviserID, category, verifiedBy)
                           SELECT ?, category, verifiedBy FROM tbl_adviserspecialization WHERE adviserID = ?");
      $c->bind_param('ii', $targetID, $sourceID);
      $c->execute();
      $c->close();

      $d = $conn->prepare("DELETE FROM tbl_adviserspecialization WHERE adviserID = ?");
      $d->bind_param('i', $sourceID);
      $d->execute();
      $d->close();

      $x = $conn->prepare("DELETE FROM tbl_advisers WHERE adviserID = ?");
      $x->bind_param('i', $sourceID);
      $x->execute();
      $x->close();

      $conn->commit();
      return true;
    } catch (Throwable $e) {
      $conn->rollback();
      error_log('adviser_merge failed: ' . $e->getMessage());
      return false;
    }
  }
}
