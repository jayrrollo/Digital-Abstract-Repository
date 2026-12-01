<?php
/**
 * ip_classifier.php
 *
 * Intellectual Property (IP) potential classifier.
 *
 * Reads a research abstract and RECOMMENDS which kind(s) of intellectual
 * property protection its output may qualify for under the Intellectual
 * Property Code of the Philippines (R.A. 8293), administered by IPOPHL:
 *
 *   Copyright          software, apps, websites, modules, instructional
 *                      materials, manuals, scales/tests, written works
 *   Utility Model      a new, practical device, tool or prototype
 *                      (no inventive step required)
 *   Patent             a new invention with an inventive step: a machine,
 *                      process, formulation or composition
 *   Industrial Design  the new look/shape of a product (e.g. packaging)
 *   Trademark          a brand name, logo or business identity
 *   Trade Secret       an undisclosed recipe/formulation kept confidential
 *                      (R.A. 8293 "protection of undisclosed information")
 *
 * HOW IT DECIDES (transparent, rule-based — same approach as the category
 * and SDG classifiers, so every result can be explained in a defense):
 *
 *   1. Research type. Only studies that CREATE something (a system, a
 *      device, a material, a product/formulation, a business proposal)
 *      produce an output that can be registered. Descriptive, correlational
 *      and survey-based studies only get "Copyright" for the manuscript
 *      itself, since copyright exists automatically from creation.
 *   2. Scoring. For a creative study, the title + abstract are scored
 *      against each IP type's seed vocabulary (weighted: specific terms
 *      such as "arduino" or "packaging design" count more than general
 *      ones). Matches in the title get a small bonus, and so do the
 *      study's school and auto-category (e.g. an IoT & Embedded Systems
 *      study leans towards Utility Model).
 *   3. A type is recommended when its score reaches that type's threshold.
 *      "Strong" = at least twice the threshold, otherwise "Possible".
 *      Copyright is always included (as "Baseline" when nothing else
 *      about the output is copyrightable beyond the paper).
 *
 * The result is a RECOMMENDATION for the RDE office. Whether a study can
 * actually be granted a patent or utility model depends on novelty, which
 * needs a prior-art search and IPOPHL examination; the Research Head
 * confirms or changes the recommendation on the IP Potential page.
 *
 * Storage: columns on tbl_research (added automatically by
 * ip_ensure_schema(); see also ip_schema_migration.sql):
 *   ipRecommendation  comma-separated recommended types, best first
 *   ipResearchType    Developmental / Product Development / ...
 *   ipDetails         JSON with scores, matched words and reasons
 *   ipAnalyzedAt      when the recommendation was computed
 *   ipFinal           types confirmed by the Research Head
 *   ipStatus          review / filing status
 *   ipRemarks         notes (e.g. IPOPHL application number)
 *   ipReviewedBy, ipReviewedAt
 */

require_once __DIR__ . '/categorizer.php';

if (!defined('IP_CLASSIFIER_LOADED')) {
  define('IP_CLASSIFIER_LOADED', 1);

  if (!defined('IP_RT_SYSTEM')) define('IP_RT_SYSTEM', 'Developmental (System / Software)');
  if (!defined('IP_RT_DEVICE')) define('IP_RT_DEVICE', 'Developmental (Device / Prototype)');
  if (!defined('IP_RT_MATERIAL')) define('IP_RT_MATERIAL', 'Developmental (Material / Module)');
  if (!defined('IP_RT_PRODUCT')) define('IP_RT_PRODUCT', 'Product Development / Experimental');
  if (!defined('IP_RT_BUSINESS')) define('IP_RT_BUSINESS', 'Business Proposal');
  if (!defined('IP_RT_NONDEV')) define('IP_RT_NONDEV', 'Non-developmental (Descriptive / Survey)');

  /** IP types: display info + recommendation threshold. Order = display order. */
  function ip_types(): array {
    return [
      'Patent' => [
        'threshold' => 3.0, 'icon' => 'fa-lightbulb', 'color' => '#6f42c1',
        'desc' => 'New invention with an inventive step (machine, process, formulation).',
      ],
      'Utility Model' => [
        'threshold' => 3.0, 'icon' => 'fa-cogs', 'color' => '#e67e22',
        'desc' => 'New, practical device, tool or prototype (no inventive step required).',
      ],
      'Industrial Design' => [
        'threshold' => 2.0, 'icon' => 'fa-drafting-compass', 'color' => '#17a2b8',
        'desc' => 'New appearance or shape of a product, such as packaging.',
      ],
      'Trademark' => [
        'threshold' => 2.0, 'icon' => 'fa-registered', 'color' => '#c0392b',
        'desc' => 'Brand name, logo or business identity.',
      ],
      'Trade Secret' => [
        'threshold' => 2.5, 'icon' => 'fa-user-secret', 'color' => '#5a5c69',
        'desc' => 'Undisclosed recipe or formulation kept confidential.',
      ],
      'Copyright' => [
        'threshold' => 2.0, 'icon' => 'fa-copyright', 'color' => '#1f7a3a',
        'desc' => 'Software, apps, modules, materials, manuals and written works.',
      ],
    ];
  }

  /** Review / filing status options for the Research Head. */
  function ip_status_options(): array {
    return ['For Review', 'Confirmed', 'For Filing', 'Filed with IPOPHL', 'Registered', 'Not Pursued'];
  }

  /**
   * Seed vocabulary per IP type: phrase => weight.
   * Hyphens and spaces inside a phrase match each other ("web-based" =
   * "web based"), and a trailing plural "s"/"es" is accepted.
   */
  function ip_seeds(): array {
    return [
      'Copyright' => [
        'mobile application' => 2, 'android application' => 2, 'web application' => 2,
        'desktop application' => 2, 'mobile app' => 2, 'web app' => 2, 'ios application' => 2,
        'web-based' => 1.5, 'website' => 1.5, 'software' => 1.5, 'information system' => 2,
        'management system' => 2, 'monitoring system' => 1, 'chatbot' => 2, 'game' => 1.5,
        'e-learning' => 1.5, 'learning management system' => 2, 'database' => 1,
        'dashboard' => 1, 'kiosk' => 1, 'application' => 0.5, 'source code' => 2,
        'iso 25010' => 1, 'iso/iec 25010' => 1, 'iso 9126' => 1, 'user interface' => 1,
        'learning module' => 2, 'self-learning module' => 2, 'instructional module' => 2,
        'training module' => 2, 'instructional material' => 2, 'learning material' => 2,
        'strategic intervention material' => 2, 'workbook' => 2, 'worksheet' => 1.5,
        'user manual' => 2, 'training manual' => 2, 'laboratory manual' => 2,
        'handbook' => 1.5, 'courseware' => 2, 'multimedia' => 1.5, 'video lesson' => 2,
        'animation' => 1.5, 'storybook' => 2, 'big book' => 2, 'comic' => 1.5,
        'virtual tour' => 1.5, '3d map' => 1.5, 'augmented reality' => 1.5, 'virtual reality' => 1.5,
        'psychological test' => 2, 'assessment tool' => 1.5, 'scale development' => 2,
        'psychoeducational program' => 1.5, 'module' => 0.5,
      ],
      'Utility Model' => [
        'device' => 2, 'prototype' => 1.5, 'arduino' => 2, 'raspberry pi' => 2,
        'microcontroller' => 2, 'esp32' => 2, 'esp8266' => 2, 'nodemcu' => 2,
        'sensor' => 1.5, 'hardware' => 1.5, 'apparatus' => 2, 'machine' => 2,
        'equipment' => 1.5, 'gadget' => 2, 'mechanism' => 1, 'circuit' => 1, 'motor' => 1,
        'servo' => 1, 'solar-powered' => 1.5, 'solar panel' => 1.5, 'iot' => 1.5,
        'internet of things' => 1.5, 'automated' => 1, 'automatic' => 1,
        'coin slot' => 1.5, 'coin-operated' => 1.5, 'coin hopper' => 1.5, 'dispenser' => 2,
        'trap' => 1.5, 'robot' => 1.5, 'robotic' => 1.5, 'drone' => 1.5, 'gsm module' => 1.5,
        'rfid' => 1.5, 'relay' => 1, 'fabricated' => 1.5, 'fabrication' => 1.5,
        'filtration' => 1, 'filter' => 1, 'ultraviolet sterilization' => 1, 'lcd' => 0.5,
        'touchscreen' => 0.5, 'thermal printer' => 1, 'power supply' => 0.5,
      ],
      'Patent' => [
        'novel' => 1.5, 'invention' => 2, 'inventive' => 2, 'new process' => 2,
        'new method' => 2, 'method of producing' => 2, 'process of producing' => 2,
        'formulation' => 1.5, 'composition' => 1.5, 'compound' => 1, 'synthesis' => 1.5,
        'synthesized' => 1.5, 'chemical' => 1, 'extract' => 1.5, 'extraction' => 1,
        'catalyst' => 1.5, 'patent' => 2, 'bioplastic' => 1.5, 'biodegradable' => 1,
        'fertilizer' => 1, 'pesticide' => 1.5, 'repellent' => 1.5, 'antibacterial' => 1.5,
        'antimicrobial' => 1.5, 'antifungal' => 1.5, 'mechanism' => 1, 'apparatus' => 1,
      ],
      'Industrial Design' => [
        'packaging design' => 2.5, 'package design' => 2.5, 'packaging' => 2,
        'label design' => 2, 'product design' => 2, 'bottle design' => 2, 'container design' => 2,
        'ornamental' => 2, 'aesthetic design' => 1.5, 'furniture' => 1.5, 'textile design' => 2,
        'handicraft' => 1.5, 'souvenir' => 1.5, 'casing' => 1, 'enclosure' => 1, '3d-printed' => 1,
        'shape' => 0.5, 'container' => 0.5,
      ],
      'Trademark' => [
        'brand name' => 2.5, 'branding' => 2, 'brand' => 1.5, 'logo' => 2, 'trade name' => 2.5,
        'business name' => 2, 'product name' => 2, 'slogan' => 1.5, 'tagline' => 1.5,
        'trademark' => 2.5, 'mascot' => 1.5, 'feasibility study' => 2, 'business plan' => 2,
        'proposed business' => 2, 'start-up' => 1, 'startup' => 1,
      ],
      'Trade Secret' => [
        'recipe' => 2, 'formulation' => 1.5, 'ingredient' => 1.5, 'proportion' => 1.5,
        'ratio' => 1, 'sensory evaluation' => 1.5, 'acceptability' => 1, 'hedonic' => 1.5,
        'product development' => 1.5, 'food product' => 1.5, 'flavor' => 1, 'flavour' => 1,
        'blend' => 1, 'mixture' => 1, 'shelf life' => 1.5, 'proximate analysis' => 1.5,
        'secret' => 1.5,
      ],
    ];
  }

  /** Lowercase, unify quotes/dashes, collapse spaces. Keeps hyphens. */
  function ip_normalize(string $text): string {
    $t = mb_strtolower($text, 'UTF-8');
    $t = str_replace(["\u{2019}", "\u{2018}", "\u{201C}", "\u{201D}", "\u{2013}", "\u{2014}"], ["'", "'", '"', '"', '-', '-'], $t);
    $t = preg_replace('/\s+/u', ' ', $t);
    return trim((string)$t);
  }

  /** Regex for one seed phrase (hyphen/space-insensitive, optional plural). */
  function ip_seed_pattern(string $seed): string {
    $parts = preg_split('/[\s\-]+/u', trim($seed));
    $quoted = array_map(fn($p) => preg_quote($p, '/'), $parts);
    return '/(?<![\p{L}\p{N}])' . implode('[\s\-]?', $quoted) . '(?:s|es)?(?![\p{L}\p{N}])/u';
  }

  /**
   * Drop sentences that only talk about what SHOULD be done later
   * ("It is recommended that the school develop a system ...",
   * "Future studies may ..."). Those describe ideas, not the study's
   * own output, and must not make a descriptive study "developmental".
   */
  function ip_strip_recommendations(string $norm): string {
    $sentences = preg_split('/(?<=[.!?])\s+/u', $norm) ?: [$norm];
    $keep = [];
    foreach ($sentences as $s) {
      if (preg_match('/\b(recommend\w*|future (research|stud\w*|work|versions?|researchers?)|further stud\w*|suggest\w*|keywords?\s*:)/u', $s)) continue;
      $keep[] = $s;
    }
    return implode(' ', $keep);
  }

  /** Words that name a thing a study can build (used with "develop/design/build ..."). */
  function ip_artifact_groups(): array {
    return [
      'system'   => 'system|application|app|website|web\s?site|platform|software|chatbot|game|kiosk|dashboard|database|portal|simulator|simulation|3d\s?map|virtual tour',
      'device'   => 'device|prototype|machine|apparatus|gadget|equipment|robot|drone|dispenser|feeder|trap|incubator|dryer|cooker|vending machine|sensor|kit',
      'material' => 'module|instructional materials?|learning materials?|intervention materials?|workbook|worksheet|courseware|manual|handbook|storybook|big book|comic|video lessons?|e-?book|assessment tool|psychological test',
      'product'  => 'product|recipe|formulation|formula|extract|mixture|bioplastic|briquette|fertilizer|repellent|soap|candle|dye|ink|packaging|beverage|bread|cake|cookie|brownie|muffin|pastry|pastries|polvoron|jam|jelly|sauce|juice|tea|wine|vinegar|chips|noodles?|pasta|ice cream|yogurt|candy|pastillas|dessert|snack|delicacy|spread|flour|burger|patty|nuggets|longganisa|tocino|siomai|dumplings?|pickles?|atchara|kakanin|puto|kutsinta|bibingka|suman|empanada|pie|tart|biscuits?|crackers?|granola',
    ];
  }

  /**
   * Classify the research type and collect the evidence.
   * Returns ['type' => one of IP_RT_*, 'evidence' => [phrases]].
   */
  function ip_detect_research_type(string $norm, string $normTitle): array {
    $body = ip_strip_recommendations($norm);
    $groups = ip_artifact_groups();
    $verbs  = '(?:develop|design|build|built|construct|creat|fabricat|implement|assembl|program|produc|formulat|invent|innovat|propos|prepar|bak|cook)\w*';

    $hits = ['system' => [], 'device' => [], 'material' => [], 'product' => []];
    foreach ($groups as $g => $nouns) {
      // verb ... (up to 8 words) ... artifact noun, inside one sentence
      $re = '/\b' . $verbs . '\b(?:[^.!?]{0,80}?)\b(' . $nouns . ')s?\b/u';
      if (preg_match_all($re, $body, $m)) {
        foreach ($m[0] as $phrase) $hits[$g][] = trim(mb_substr($phrase, 0, 70, 'UTF-8'));
      }
    }

    // Development-methodology cues (software / hardware engineering)
    $methodCues = [];
    foreach (['prototyping model', 'prototyping methodology', 'iterative model', 'agile', 'scrum',
              'waterfall', 'sdlc', 'software development life cycle', 'rapid application development',
              'iso 25010', 'iso/iec 25010', 'iso 9126', 'unit testing', 'integration testing',
              'acceptance testing', 'use case diagram', 'context diagram', 'system testing'] as $cue) {
      if (preg_match(ip_seed_pattern($cue), $body)) $methodCues[] = $cue;
    }
    // Product-development / experimental cues
    $expCues = [];
    foreach (['sensory evaluation', 'acceptability', 'hedonic', 'proximate analysis', 'shelf life',
              'formulated', 'formulation', 'treatments', 'experimental design', 'true experimental',
              'laboratory', 'taste', 'aroma', 'texture'] as $cue) {
      if (preg_match(ip_seed_pattern($cue), $body)) $expCues[] = $cue;
    }
    $titleDev = (bool)preg_match('/^(the\s+)?(design|development|designing|developing|construction|fabrication|formulation|production|creation)\b/u', $normTitle);
    $business = (bool)preg_match('/\b(feasibility stud(y|ies)|business plan)\b/u', $normTitle . ' ' . $body);

    $evidence = [];
    $add = function (array $list) use (&$evidence) { foreach ($list as $x) if (!in_array($x, $evidence, true)) $evidence[] = $x; };

    // Product development needs a product noun AND experimental cues
    // (rules out quasi-experimental teaching-strategy studies).
    if ($hits['product'] && count($expCues) >= 2) {
      $add($hits['product']); $add($expCues);
      return ['type' => IP_RT_PRODUCT, 'evidence' => $evidence];
    }
    // A built device needs real hardware words, so a software study that
    // merely mentions "equipment" or "sensor data" stays a system study.
    $hardware = (bool)preg_match('/\b(arduino|raspberry pi|microcontroller|esp32|esp8266|nodemcu|sensors?|hardware|circuit|motors?|servo|actuators?|solar panel|coin (slot|hopper)|relay|fabricat\w*|prototype)\b/u', $body);
    if ($hits['device'] && ($hardware || !$hits['system'])) {
      $add($hits['device']); $add($methodCues);
      return ['type' => IP_RT_DEVICE, 'evidence' => $evidence];
    }
    if ($hits['system']) {
      $add($hits['system']); $add($methodCues);
      return ['type' => IP_RT_SYSTEM, 'evidence' => $evidence];
    }
    if (count($methodCues) >= 2) {
      $add($methodCues);
      return ['type' => IP_RT_SYSTEM, 'evidence' => $evidence];
    }
    if ($hits['material']) {
      $add($hits['material']);
      return ['type' => IP_RT_MATERIAL, 'evidence' => $evidence];
    }
    if ($hits['product'] && ($expCues || $titleDev)) {
      $add($hits['product']); $add($expCues);
      return ['type' => IP_RT_PRODUCT, 'evidence' => $evidence];
    }
    if ($business) {
      return ['type' => IP_RT_BUSINESS, 'evidence' => ['feasibility study / business plan']];
    }
    if ($titleDev) {
      return ['type' => IP_RT_MATERIAL, 'evidence' => ['title: development/design study']];
    }
    return ['type' => IP_RT_NONDEV, 'evidence' => []];
  }

  /** Bonus per IP type from the study's school (only added when the type already matched). */
  function ip_school_bonus(string $departmentName): array {
    $key = function_exists('categorizer_school_key') ? categorizer_school_key($departmentName) : null;
    $map = [
      'computer_studies'    => ['Copyright' => 0.5, 'Utility Model' => 0.5],
      'hospitality_tourism' => ['Trade Secret' => 0.5, 'Trademark' => 0.5, 'Industrial Design' => 0.5],
      'business'            => ['Trademark' => 0.5, 'Industrial Design' => 0.5],
      'education'           => ['Copyright' => 0.5],
      'arts_sciences'       => ['Copyright' => 0.5],
    ];
    return $map[$key] ?? [];
  }

  /** Bonus per IP type from the auto-category (added whenever the study is creative). */
  function ip_category_bonus(string $category): array {
    $c = mb_strtolower($category, 'UTF-8');
    if ($c === '') return [];
    if (str_contains($c, 'iot') || str_contains($c, 'embedded')) return ['Utility Model' => 1.0];
    if (preg_match('/software|artificial intelligence|kiosk|cybersecurity|multimedia|data analytics/u', $c)) return ['Copyright' => 1.0];
    if (str_contains($c, 'instructional')) return ['Copyright' => 1.0];
    if (str_contains($c, 'food') || str_contains($c, 'culinary')) return ['Trade Secret' => 1.0];
    if (str_contains($c, 'marketing') || str_contains($c, 'entrepreneur')) return ['Trademark' => 0.5];
    return [];
  }

  /** Which types each research type can lead to (others are not considered). */
  function ip_types_for_research_type(string $rt): array {
    switch ($rt) {
      case IP_RT_SYSTEM:   return ['Copyright', 'Utility Model', 'Patent', 'Trademark'];
      case IP_RT_DEVICE:   return ['Utility Model', 'Patent', 'Industrial Design', 'Copyright', 'Trademark'];
      case IP_RT_MATERIAL: return ['Copyright', 'Trademark'];
      case IP_RT_PRODUCT:  return ['Patent', 'Utility Model', 'Trade Secret', 'Industrial Design', 'Trademark', 'Copyright'];
      case IP_RT_BUSINESS: return ['Trademark', 'Industrial Design', 'Trade Secret', 'Copyright'];
      default:             return ['Copyright'];
    }
  }

  /** Short explanation for a recommended type. */
  function ip_reason(string $type, string $level, string $rt): string {
    switch ($type) {
      case 'Copyright':
        if ($level === 'Baseline') {
          return $rt === IP_RT_NONDEV
            ? 'The manuscript is a scholarly work protected by copyright from the moment it is created. No registrable invention, design or mark is described.'
            : 'The manuscript (and any written material produced) is protected by copyright from creation; it can be registered with the IPOPHL/National Library for proof of ownership.';
        }
        return 'The study produces software or an original material (program, app, module, manual), which is protected as a copyrighted work and can be deposited/registered with IPOPHL.';
      case 'Utility Model':
        return 'The study builds a practical device or prototype. A utility model protects new and industrially applicable devices without requiring an inventive step (7-year term).';
      case 'Patent':
        return 'The output may be a new machine, process or formulation. Patentable only if it is new AND involves an inventive step — a prior-art search is required first (20-year term).';
      case 'Industrial Design':
        return 'The study creates a new product appearance (e.g. packaging, label or shape), which can be protected as an industrial design.';
      case 'Trademark':
        return 'The study proposes a brand, product or business name/logo that can be registered as a trademark.';
      case 'Trade Secret':
        return 'The output includes a recipe or formulation whose exact ingredients and proportions can be kept confidential as undisclosed information (trade secret).';
    }
    return '';
  }

  /**
   * Main entry point.
   *
   * @return array{
   *   researchType:string, typeEvidence:array, primary:string, summary:string,
   *   recommendations:array<int,array{type:string,level:string,score:float,matched:array,reason:string}>,
   *   scores:array, note:string, version:int
   * }
   */
  function ip_classify(string $abstractText, string $title, string $category = '', string $departmentName = ''): array {
    $normTitle = ip_normalize($title);
    $normBody  = ip_normalize($abstractText);
    if (function_exists('sdg_strip_institution')) {
      $normBody = ip_normalize(sdg_strip_institution($normBody));
    }
    $norm = trim($normTitle . '. ' . $normBody, '. ');

    $rt = ip_detect_research_type($norm, $normTitle);
    $rtype = $rt['type'];
    $allowed = ip_types_for_research_type($rtype);
    $typesInfo = ip_types();

    $scored = [];
    $scoresOut = [];
    if ($rtype !== IP_RT_NONDEV) {
      $scanText  = ip_strip_recommendations($norm);
      $schoolB   = ip_school_bonus($departmentName);
      $categoryB = ip_category_bonus($category);

      foreach (ip_seeds() as $type => $seeds) {
        if (!in_array($type, $allowed, true)) continue;
        $score = 0.0; $matched = [];
        foreach ($seeds as $seed => $w) {
          $pat = ip_seed_pattern($seed);
          if (preg_match($pat, $scanText)) {
            $score += (float)$w;
            if (preg_match($pat, $normTitle)) $score += 0.5;   // title bonus
            $matched[] = $seed;
          }
        }
        if ($score > 0 && isset($schoolB[$type])) $score += $schoolB[$type];
        if (isset($categoryB[$type])) {
          $score += $categoryB[$type];
          $matched[] = 'category: ' . $category;
        }
        // Patent stays conservative: needs a genuine invention/formulation
        // signal, not just hardware words shared with Utility Model.
        if ($type === 'Patent' && !array_intersect($matched, ['novel', 'invention', 'inventive', 'new process', 'new method',
              'method of producing', 'process of producing', 'formulation', 'composition', 'synthesis', 'synthesized',
              'extract', 'catalyst', 'patent', 'bioplastic', 'compound'])) {
          $score = min($score, $typesInfo['Patent']['threshold'] - 0.5);
        }
        $score = round($score, 2);
        $scoresOut[$type] = $score;
        $th = $typesInfo[$type]['threshold'];
        if ($score >= $th) {
          $level = $score >= 2 * $th ? 'Strong' : 'Possible';
          // Novelty and inventive step can't be judged from an abstract,
          // so a patent is never more than "Possible".
          if ($type === 'Patent') $level = 'Possible';
          $scored[] = ['type' => $type, 'level' => $level, 'score' => $score, 'matched' => $matched,
                       'reason' => ip_reason($type, $level, $rtype)];
        }
      }
      usort($scored, function ($a, $b) {
        $rank = ['Strong' => 2, 'Possible' => 1, 'Baseline' => 0];
        return [$rank[$b['level']], $b['score']] <=> [$rank[$a['level']], $a['score']];
      });
    }

    // A "system" whose hardware vocabulary reaches the Utility Model
    // threshold (e.g. an Arduino kiosk, an ESP32 feeder) is a device study.
    if ($rtype === IP_RT_SYSTEM && in_array('Utility Model', array_column($scored, 'type'), true)) {
      $rtype = IP_RT_DEVICE;
      foreach ($scored as &$s) $s['reason'] = ip_reason($s['type'], $s['level'], $rtype);
      unset($s);
    }

    // Copyright is always part of the result.
    $hasCopyright = false;
    foreach ($scored as $s) if ($s['type'] === 'Copyright') { $hasCopyright = true; break; }
    if (!$hasCopyright) {
      $scored[] = ['type' => 'Copyright', 'level' => 'Baseline', 'score' => (float)($scoresOut['Copyright'] ?? 0),
                   'matched' => [], 'reason' => ip_reason('Copyright', 'Baseline', $rtype)];
    }

    $typesList = array_column($scored, 'type');
    $note = 'Recommendation only — for RDE review. Final eligibility for a patent or utility model requires a prior-art search and IPOPHL examination.';

    return [
      'version'         => 1,
      'researchType'    => $rtype,
      'typeEvidence'    => array_slice($rt['evidence'], 0, 6),
      'primary'         => $typesList[0] ?? 'Copyright',
      'summary'         => implode(', ', $typesList),
      'recommendations' => $scored,
      'scores'          => $scoresOut,
      'note'            => $note,
    ];
  }

  /* ======================= Database helpers ======================= */

  /** Column definitions added to tbl_research. */
  function ip_column_definitions(): array {
    return [
      'ipRecommendation' => 'VARCHAR(255) NULL DEFAULT NULL',
      'ipResearchType'   => 'VARCHAR(60) NULL DEFAULT NULL',
      'ipDetails'        => 'TEXT NULL',
      'ipAnalyzedAt'     => 'DATETIME NULL DEFAULT NULL',
      'ipFinal'          => 'VARCHAR(255) NULL DEFAULT NULL',
      'ipStatus'         => 'VARCHAR(30) NULL DEFAULT NULL',
      'ipRemarks'        => 'VARCHAR(500) NULL DEFAULT NULL',
      'ipReviewedBy'     => 'INT UNSIGNED NULL DEFAULT NULL',
      'ipReviewedAt'     => 'DATETIME NULL DEFAULT NULL',
    ];
  }

  /** Existing columns of tbl_research (lowercased name => true). */
  function ip_research_columns(mysqli $conn): array {
    $cols = [];
    try {
      if ($res = $conn->query("SHOW COLUMNS FROM `tbl_research`")) {
        while ($row = $res->fetch_assoc()) {
          $name = (string)($row['Field'] ?? '');
          if ($name !== '') $cols[strtolower($name)] = true;
        }
      }
    } catch (Throwable $e) {
      error_log('ip_research_columns: ' . $e->getMessage());
    }
    return $cols;
  }

  /** True when every IP column exists (no changes made). */
  function ip_columns_ready(mysqli $conn): bool {
    $cols = ip_research_columns($conn);
    foreach (array_keys(ip_column_definitions()) as $c) {
      if (!isset($cols[strtolower($c)])) return false;
    }
    return true;
  }

  /**
   * Add any missing IP columns to tbl_research. Safe to call often: it
   * only runs ALTER TABLE when a column is missing, and remembers success
   * for the rest of the request. Must NOT be called inside an open
   * transaction (ALTER TABLE commits implicitly) — all callers run it
   * after their own commit.
   */
  function ip_ensure_schema(mysqli $conn): bool {
    static $ready = null;
    if ($ready === true) return true;
    $cols = ip_research_columns($conn);
    if (!$cols) return $ready = false;
    try {
      foreach (ip_column_definitions() as $name => $def) {
        if (!isset($cols[strtolower($name)])) {
          $conn->query("ALTER TABLE `tbl_research` ADD COLUMN `{$name}` {$def}");
        }
      }
    } catch (Throwable $e) {
      error_log('ip_ensure_schema: ' . $e->getMessage());
      return $ready = false;
    }
    return $ready = ip_columns_ready($conn);
  }

  /**
   * Save a classification result. Leaves the Research Head's decision
   * (ipFinal/ipStatus/ipRemarks) untouched, and keeps researchUpdatedAt
   * as it was (re-analysis is not an edit of the research itself).
   */
  function ip_store(mysqli $conn, int $researchID, array $result): bool {
    if ($researchID <= 0 || !ip_ensure_schema($conn)) return false;
    $summary = mb_substr((string)($result['summary'] ?? 'Copyright'), 0, 255, 'UTF-8');
    $rtype   = mb_substr((string)($result['researchType'] ?? ''), 0, 60, 'UTF-8');
    $json    = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    if ($json === false) $json = '{}';
    $sql = "UPDATE tbl_research
               SET ipRecommendation = ?, ipResearchType = ?, ipDetails = ?, ipAnalyzedAt = NOW(),
                   ipStatus = COALESCE(ipStatus, 'For Review'),
                   researchUpdatedAt = researchUpdatedAt
             WHERE researchID = ?";
    $ok = false;
    if ($st = $conn->prepare($sql)) {
      $st->bind_param('sssi', $summary, $rtype, $json, $researchID);
      $ok = (bool)$st->execute();
      $st->close();
    }
    return $ok;
  }

  /**
   * Classify one research record and save the result. Best-effort:
   * never throws; returns the result or null on failure.
   */
  function ip_classify_and_store(mysqli $conn, int $researchID, string $text, string $title, string $category = '', int $departmentID = 0): ?array {
    try {
      $deptName = ($departmentID > 0 && function_exists('categorizer_department_name'))
        ? categorizer_department_name($conn, $departmentID) : '';
      $source = trim($text) !== '' ? $text : $title;
      $result = ip_classify($source, $title, $category, $deptName);
      return ip_store($conn, $researchID, $result) ? $result : null;
    } catch (Throwable $e) {
      error_log('IP classification skipped for research #' . $researchID . ': ' . $e->getMessage());
      return null;
    }
  }

  /**
   * Classify records that have no IP recommendation yet ($all = false),
   * or every record ($all = true), using the cached abstract text (title
   * as fallback). Returns how many records were analysed.
   */
  function ip_backfill(mysqli $conn, bool $all = false, int $limit = 1000): int {
    if (!ip_ensure_schema($conn)) return 0;
    $cols = ip_research_columns($conn);
    $textCol = isset($cols['abstracttext']) ? 'r.abstractText' : "''";
    $catCol  = isset($cols['autocategory']) ? 'r.autoCategory' : "''";
    $where   = $all ? '1=1' : 'r.ipAnalyzedAt IS NULL';
    $limit   = max(1, $limit);
    $sql = "SELECT r.researchID, r.researchTitle, r.departmentID, {$textCol} AS abstractText, {$catCol} AS autoCategory
              FROM tbl_research r
             WHERE {$where}
             ORDER BY r.researchID ASC
             LIMIT {$limit}";
    $count = 0;
    try {
      $res = $conn->query($sql);
      $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
      foreach ($rows as $row) {
        $r = ip_classify_and_store(
          $conn,
          (int)$row['researchID'],
          (string)($row['abstractText'] ?? ''),
          (string)($row['researchTitle'] ?? ''),
          (string)($row['autoCategory'] ?? ''),
          (int)($row['departmentID'] ?? 0)
        );
        if ($r !== null) $count++;
      }
    } catch (Throwable $e) {
      error_log('ip_backfill: ' . $e->getMessage());
    }
    return $count;
  }

  /** "Utility Model, Copyright" -> ['Utility Model', 'Copyright'] (known types only). */
  function ip_parse_list(?string $list): array {
    $known = array_keys(ip_types());
    $out = [];
    foreach (explode(',', (string)$list) as $p) {
      $p = trim($p);
      if ($p !== '' && in_array($p, $known, true) && !in_array($p, $out, true)) $out[] = $p;
    }
    return $out;
  }

  /** Small HTML badge for an IP type. */
  function ip_badge(string $type, string $extraClass = ''): string {
    $info = ip_types()[$type] ?? null;
    $color = $info['color'] ?? '#6c757d';
    $icon  = $info['icon'] ?? 'fa-tag';
    $t = htmlspecialchars($type, ENT_QUOTES, 'UTF-8');
    return '<span class="badge ip-badge ' . htmlspecialchars($extraClass, ENT_QUOTES, 'UTF-8') . '" style="background:' . $color . ';color:#fff;">'
         . '<i class="fas ' . $icon . ' mr-1"></i>' . $t . '</span>';
  }
}
