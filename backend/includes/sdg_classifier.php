<?php
/**
 * sdg_classifier.php
 *
 * Keyword-based SDG (UN Sustainable Development Goals) tagging: scores an
 * abstract's text against each of the 17 official SDGs' seed vocabulary
 * and returns every SDG that clears a minimum score.
 *
 * Same approach as includes/categorizer.php (lexicon/keyword matching,
 * not a trained classifier) — fully explainable, which matters for a
 * thesis defense: you can always show exactly which seed words matched.
 *
 * Difference from categorizer.php: a single abstract can legitimately
 * relate to more than one SDG (e.g. a smart-irrigation IoT system can
 * touch both SDG 6 - Clean Water and SDG 9 - Industry & Innovation), so
 * this returns a ranked LIST of matches, not a single winner.
 */

if (!defined('SDG_CLASSIFIER')) {
  define('SDG_CLASSIFIER', 1);

  /**
   * sdg number => [name, official UN color hex, seed words/phrases (lowercase)].
   * Seed phrases are matched as whole-word/phrase matches (word-boundary
   * regex), same safeguard as categorizer.php, so short seeds like "sme"
   * or "ai" don't match inside unrelated words.
   *
   * Keyword sets are tuned toward the kinds of research actually seen in
   * this repository (IT, business, education, tourism, etc.) — add to
   * these lists as more thesis topics come through.
   */
  function sdg_default_goals(): array {
    static $merged = null;
    if ($merged !== null) return $merged;
    $goals = [
      1 => [
        'name'  => 'No Poverty',
        'color' => '#E5243B',
        'icon'  => 'fa-hand-holding-heart',
        'seeds' => [
          'poverty','poverty alleviation','livelihood','income inequality',
          'low-income','marginalized','underprivileged','financial inclusion',
          'social safety net','informal settlers','urban poor',
        ],
      ],
      2 => [
        'name'  => 'Zero Hunger',
        'color' => '#DDA63A',
        'icon'  => 'fa-seedling',
        'seeds' => [
          'food security','hunger','malnutrition','agriculture','farming',
          'crop yield','food production','sustainable farming','fisheries',
          'nutrition program','aquaculture','food insecurity',
        ],
      ],
      3 => [
        'name'  => 'Good Health and Well-being',
        'color' => '#4C9F38',
        'icon'  => 'fa-heartbeat',
        'seeds' => [
          'health outcomes','mental health','public health','healthcare system',
          'telemedicine','disease prevention','maternal health','wellbeing',
          'well-being','nutrition','vaccination','patient monitoring',
          'health information system','epidemiology',
        ],
      ],
      4 => [
        'name'  => 'Quality Education',
        'color' => '#C5192D',
        'icon'  => 'fa-graduation-cap',
        'seeds' => [
          'learning outcomes','instructional','classroom','teaching strategies',
          'student engagement','curriculum','flipped classroom','game-based',
          'mobile learning','differentiated instruction','literacy','reading skills',
          'pedagogical','academic performance','e-learning','distance learning',
          'learning management system','educational technology','teacher training',
        ],
      ],
      5 => [
        'name'  => 'Gender Equality',
        'color' => '#FF3A21',
        'icon'  => 'fa-venus-mars',
        'seeds' => [
          'gender equality','gender gap','women empowerment','gender-based',
          'gender bias','gender disparity','female representation',
          'gender-responsive','violence against women',
        ],
      ],
      6 => [
        'name'  => 'Clean Water and Sanitation',
        'color' => '#26BDE2',
        'icon'  => 'fa-tint',
        'seeds' => [
          'water quality','sanitation','wastewater','water treatment',
          'clean water','water supply','water management','water conservation',
          'drinking water','sewage','water monitoring','soil monitoring',
          'irrigation',
        ],
      ],
      7 => [
        'name'  => 'Affordable and Clean Energy',
        'color' => '#FCC30B',
        'icon'  => 'fa-solar-panel',
        'seeds' => [
          'renewable energy','solar power','solar energy','energy efficiency',
          'energy monitoring','energy consumption','power management',
          'clean energy','energy conservation','photovoltaic',
        ],
      ],
      8 => [
        'name'  => 'Decent Work and Economic Growth',
        'color' => '#A21942',
        'icon'  => 'fa-briefcase',
        'seeds' => [
          'employee performance','job satisfaction','employment','economic growth',
          'entrepreneurship','small business','sme','micro and small','livelihood program',
          'workplace','labor','productivity','job creation','work stress',
          'employee engagement','human resource',
        ],
      ],
      9 => [
        'name'  => 'Industry, Innovation and Infrastructure',
        'color' => '#FD6925',
        'icon'  => 'fa-industry',
        'seeds' => [
          'internet of things','iot','automation','digital infrastructure',
          'industrial technology','innovation','arduino','raspberry pi',
          'embedded system','microcontroller','smart system','artificial intelligence',
          'machine learning','software development','mobile application','web application',
          'information system','database system','network infrastructure','robotics',
          'chatbot','virtual assistant','conversational ai','natural language processing',
          'nlp','deep learning','neural network','computer vision',
          'augmented reality','virtual reality','mixed reality','extended reality',
          'ar application','ar-based','vr-based','qr code','rfid','sensor',
          'wireless sensor','gps tracking','barcode',
        ],
      ],
      10 => [
        'name'  => 'Reduced Inequalities',
        'color' => '#DD1367',
        'icon'  => 'fa-balance-scale',
        'seeds' => [
          'inequality','social inclusion','marginalized groups','accessibility',
          'persons with disabilities','inclusive design','equal access',
          'digital divide','underserved',
        ],
      ],
      11 => [
        'name'  => 'Sustainable Cities and Communities',
        'color' => '#FD9D24',
        'icon'  => 'fa-city',
        'seeds' => [
          'urban planning','smart city','smart parking','traffic management',
          'public transportation','community-based tourism','heritage site',
          'disaster risk','waste management','local governance','barangay',
          'community development','tourism',
        ],
      ],
      12 => [
        'name'  => 'Responsible Consumption and Production',
        'color' => '#BF8B2E',
        'icon'  => 'fa-recycle',
        'seeds' => [
          'waste management','recycling','sustainable production','resource efficiency',
          'consumer behavior','sustainable consumption','supply chain',
          'circular economy','e-waste','solid waste',
        ],
      ],
      13 => [
        'name'  => 'Climate Action',
        'color' => '#3F7E44',
        'icon'  => 'fa-cloud-sun',
        'seeds' => [
          'climate change','carbon emission','climate adaptation','climate mitigation',
          'greenhouse gas','disaster preparedness','flood monitoring',
          'environmental sustainability','climate resilience','weather monitoring',
        ],
      ],
      14 => [
        'name'  => 'Life Below Water',
        'color' => '#0A97D9',
        'icon'  => 'fa-fish',
        'seeds' => [
          'marine','coastal','aquaculture','fisheries','coral reef',
          'marine ecosystem','ocean','water pollution','aquatic',
        ],
      ],
      15 => [
        'name'  => 'Life on Land',
        'color' => '#56C02B',
        'icon'  => 'fa-tree',
        'seeds' => [
          'biodiversity','forest','reforestation','deforestation','ecosystem',
          'wildlife','soil erosion','land degradation','agroforestry',
          'environmental conservation',
        ],
      ],
      16 => [
        'name'  => 'Peace, Justice and Strong Institutions',
        'color' => '#00689D',
        'icon'  => 'fa-gavel',
        'seeds' => [
          'governance','transparency','corruption','public administration',
          'justice system','policy implementation','institutional',
          'role-based access','data privacy','accountability','rule of law',
        ],
      ],
      17 => [
        'name'  => 'Partnerships for the Goals',
        'color' => '#19486A',
        'icon'  => 'fa-handshake',
        'seeds' => [
          'public-private partnership','stakeholder collaboration','capacity building',
          'knowledge sharing','community partnership','collaborative research',
          'multi-sectoral',
        ],
      ],
    ];
    // add the broader CCT vocabulary from sdg_extra_seeds()
    foreach (sdg_extra_seeds() as $n => $extra) {
      if (isset($goals[$n])) $goals[$n]['seeds'] = array_values(array_unique(array_merge($goals[$n]['seeds'], $extra)));
    }
    return $merged = $goals;
  }

  /**
   * Broader vocabulary per SDG, based on the kinds of studies done at CCT
   * (IT systems for schools, clinics, barangays and businesses; education;
   * hospitality and tourism; business; psychology and social work).
   */
  function sdg_extra_seeds(): array {
    return [
      1  => ['4ps','pantawid','indigent','social welfare','social services','solo parents','cash assistance'],
      2  => ['crops','farmers','urban gardening','food supply'],
      3  => ['health','healthcare','clinic','clinic services','medical','medical records','health records',
             'hospital','patient','patients','nurse','first aid','medication','medicine','illness','disease',
             'symptoms','emergency medical','health services','wellness','stress management','counseling',
             'psychological','anxiety','depression','physical activity','sleep quality','food safety'],
      4  => ['education','educational','learning','learners','teaching','instruction','lesson','lessons',
             'learning materials','learning tool','academic','senior high school','high school',
             'thesis','research archiving','research repository','research abstracts','archiving system',
             'library','tutorial','quiz','quizzes','anatomy','dissection','science education','mathematics',
             'reading comprehension','teachers','enrollment','registrar','student services'],
      5  => ['women','gender'],
      6  => ['rainwater','spring water','water filtration','filtration','turbidity','water level'],
      7  => ['electricity','power consumption'],
      8  => ['employees','employee retention','business','msme','msmes','income','revenue','marketing',
             'customer satisfaction','service quality','hospitality','hotel','hotels','resort','restaurant',
             'tourism','tourist','tour guiding','sustainable tourism','e-commerce','financial literacy'],
      9  => ['web-based','web-based system','android','android application','android-based','kiosk',
             'digitalization','digital transformation','online system','automated','cloud','3d',
             'mobile app','system development'],
      10 => ['pwd','senior citizens','elderly','indigenous','out-of-school youth'],
      11 => ['emergency','emergency alert','alert notification','emergency response','disaster',
             'disaster risk reduction','evacuation','calamity','typhoon','earthquake','fire','flood','rescue',
             'public safety','crime','early warning','hazard','resilience','lgu','local government','municipal',
             'heritage','navigation','routes','transportation','commuters'],
      12 => ['food waste','sustainability practices','inventory management','paperless'],
      13 => ['typhoon','flood','rainfall','weather','early warning','heat index'],
      15 => ['animal welfare','plants','trees','eco-trail'],
      16 => ['records management','archiving','digital archive','document management','access to information',
             'peace and order','public safety','crime','cybersecurity','intrusion detection','authentication'],
      17 => ['partnership','linkages','collaboration'],
    ];
  }

  /**
   * Same normalization categorizer.php uses — lowercase, strip punctuation
   * (keep hyphens), collapse whitespace.
   */
  function sdg_normalize(string $text): string {
    $text = mb_strtolower($text);
    $text = preg_replace('/[^\p{L}\p{N}\s\-]/u', ' ', $text);
    $text = preg_replace('/\s+/', ' ', $text);
    return trim($text);
  }

  /**
   * Score one SDG's seed list against normalized text. Word-boundary
   * regex matching (not plain substring search) for the same reason as
   * categorizer.php: short seeds must match whole words, not fragments
   * of unrelated words.
   */
  function sdg_score_goal(string $normalizedText, array $seeds): float {
    $score = 0.0;
    foreach ($seeds as $seed) {
      $seed = sdg_normalize($seed);
      if ($seed === '') continue;
      $pattern = '/\b' . str_replace('\\-', '-', preg_quote($seed, '/')) . '\b/u';
      if (preg_match($pattern, $normalizedText)) {
        $wordCount = substr_count($seed, ' ') + 1;
        $score += 1.0 + (($wordCount - 1) * 0.5);
      }
    }
    return $score;
  }

  /**
   * Classify a block of text against all 17 SDGs.
   *
   * @param string $text
   * @param float  $minScore   Minimum score for an SDG to be included.
   * @param int    $maxResults Cap on how many SDGs to return (ranked by score).
   * @return array<int, array{sdg: int, name: string, color: string, score: float}>
   *         Ordered highest score first. Empty array = no confident SDG match.
   */
  function classify_sdgs(string $text, float $minScore = 1.0, int $maxResults = 3): array {
    $goals = sdg_default_goals();
    $normalized = sdg_normalize($text);

    $scored = [];
    foreach ($goals as $num => $goal) {
      $score = sdg_score_goal($normalized, $goal['seeds']);
      if ($score >= $minScore) {
        $scored[] = [
          'sdg'   => $num,
          'name'  => $goal['name'],
          'color' => $goal['color'],
          'score' => $score,
        ];
      }
    }

    usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);

    return array_slice($scored, 0, max(0, $maxResults));
  }

  /**
   * Remove the institution's own name ("School of Computer Studies",
   * "City College of Tagaytay") before matching: it appears in almost
   * every abstract's respondent list and says nothing about which goal
   * the study serves.
   */
  function sdg_strip_institution(string $text): string {
    return preg_replace('/\b(school of [\p{L} ]+?(studies|management|education|sciences)|city college of tagaytay|cct)\b/iu', ' ', $text);
  }

  /**
   * Title context: WHO or WHERE the study is for tells which goal it
   * serves ("... for Tagaytay City National High School" -> Quality
   * Education, "... for City College of Tagaytay - Clinic" -> Good Health,
   * "... for Tagaytay City" emergency alerts -> Sustainable Cities).
   * Returns [sdg number => bonus].
   */
  function sdg_title_context(string $title): array {
    $t = mb_strtolower($title, 'UTF-8');
    $rules = [
      3  => '/\b(clinic|hospital|health|medical|patients?|nurs(e|ing)|infirmary)\b/u',
      4  => '/\b(high school|senior high|elementary|students?|learners?|pupils?|teachers?|classroom|library|education|research archiv\w*|thesis)\b/u',
      11 => '/\b(barangay|municipality|residents|emergency|disaster|lgu|for [\p{L} ]*city\b(?! (college|national|high|university|school|of)))/u',
      8  => '/\b(business(es)?|msmes?|store|shop|restaurants?|hotels?|resorts?|employees|tourists?)\b/u',
      2  => '/\b(farmers?|farms?|agricultur\w*)\b/u',
    ];
    $out = [];
    foreach ($rules as $sdg => $re) if (preg_match($re, $t)) $out[$sdg] = 1.0;
    return $out;
  }

  /** Research category (categorizer.php) -> the SDG it most directly serves. Used only when nothing else matched. */
  function sdg_category_fallback(): array {
    return [
      'Software & Mobile Development' => 9, 'Artificial Intelligence & NLP' => 9, 'IoT & Embedded Systems' => 9,
      'Networking & Offline/Kiosk Systems' => 9, 'Cybersecurity' => 16, 'Multimedia, GIS & Extended Reality' => 9,
      'Data Analytics & Decision Support' => 9,
      'Business, Marketing & Entrepreneurship' => 8, 'Finance & Accounting' => 8,
      'Human Resources & Organizational Behavior' => 8, 'Operations & Supply Chain Management' => 12,
      'Office Administration & Records Management' => 8,
      'Mathematics Education' => 4, 'Filipino Language & Literature Education' => 4,
      'English Language & Literature Education' => 4, 'Science Education' => 4,
      'Social Studies Education' => 4, 'Education & Instructional Design' => 4,
      'Tourism & Destination Management' => 8, 'Hotel, Resort & Lodging Operations' => 8,
      'Food & Beverage and Culinary Services' => 8, 'Hospitality Service Quality & Workforce' => 8,
      'Psychology & Mental Health' => 3, 'Social Work & Community Development' => 1, 'Health & Wellness' => 3,
      'Tourism & Hospitality' => 8, 'Health & Psychology' => 3,   // older category names
    ];
  }

  /**
   * SDG tagging for one research record (used by upload, edit and re-index):
   *   1. keyword match on the abstract and title (institution name removed),
   *   2. plus a bonus from who/where the title says the study is for,
   *   3. if still nothing matched: the SDG of the study's research
   *      category, so no study is left without an SDG.
   * Each result carries 'basis' => 'keywords' | 'title context' | 'category'.
   */
  function classify_sdgs_for_research(string $text, string $title = '', string $category = '',
                                      float $minScore = 1.0, int $maxResults = 3): array {
    $goals = sdg_default_goals();
    $norm  = sdg_normalize(sdg_strip_institution($text . ' . ' . $title));
    $ctx   = sdg_title_context(sdg_strip_institution($title) . ' ' . $title);
    $scored = [];
    foreach ($goals as $num => $goal) {
      $kw    = sdg_score_goal($norm, $goal['seeds']);
      $score = $kw + ($ctx[$num] ?? 0.0);
      if ($score >= $minScore) {
        $scored[] = ['sdg' => $num, 'name' => $goal['name'], 'color' => $goal['color'],
                     'score' => $score, 'basis' => $kw >= $minScore ? 'keywords' : 'title context'];
      }
    }
    usort($scored, fn($a, $b) => [$b['score'], $a['sdg']] <=> [$a['score'], $b['sdg']]);
    $scored = array_slice($scored, 0, max(0, $maxResults));

    if (!$scored) {
      $fb = sdg_category_fallback()[$category] ?? 9;   // an unmatched CCT study is most often an IT system
      $scored[] = ['sdg' => $fb, 'name' => $goals[$fb]['name'], 'color' => $goals[$fb]['color'],
                   'score' => 0.5, 'basis' => 'category'];
    }
    return $scored;
  }

  /**
   * Look up one SDG's display info (name/color) by number, without
   * re-running classification. Useful for rendering badges from
   * tbl_researchSDG rows (which only store the number + cached score).
   */
  function sdg_goal_info(int $sdgNumber): ?array {
    $goals = sdg_default_goals();
    return $goals[$sdgNumber] ?? null;
  }

  /**
   * Shared HTML for a row of SDG "icon badges" — the real, official UN SDG
   * square pictogram for each tagged goal (img/sdg/sdg-{N}.png, the
   * official artwork), with the full goal name as the hover tooltip.
   *
   * Used identically by both search_abstracts.php (faculty/staff) and
   * student_dashboard.php (students) so SDG display looks the same
   * everywhere in the system. Both files live at the project root, so the
   * image path below ("img/sdg/...") is root-relative and works from
   * either page without adjustment.
   *
   * @param string $sdgNumbersCsv Comma-separated SDG numbers, e.g. "4,9".
   *                              Pass the raw GROUP_CONCAT(sdgNumber) value.
   */
  function sdg_icon_badges_html(string $sdgNumbersCsv): string {
    $sdgNumbersCsv = trim($sdgNumbersCsv);
    if ($sdgNumbersCsv === '') return '';

    $nums = array_filter(array_map('intval', explode(',', $sdgNumbersCsv)));
    if (empty($nums)) return '';

    $html = '<div class="sdg-icon-row">';
    foreach ($nums as $sdgNum) {
      $info = sdg_goal_info($sdgNum);
      if (!$info) continue;
      $name = htmlspecialchars($info['name'], ENT_QUOTES);
      $html .= '<span class="sdg-icon-badge" '
             . 'title="SDG ' . $sdgNum . ': ' . $name . '">'
             . '<img src="img/sdg/sdg-' . $sdgNum . '.png" '
             . 'alt="SDG ' . $sdgNum . ': ' . $name . '" '
             . 'class="sdg-icon-badge__img" loading="lazy">'
             . '</span>';
    }
    $html .= '</div>';
    return $html;
  }
}
