<?php
/**
 * categorizer.php
 *
 * Keyword-based auto-categorization: assigns a research abstract to one
 * of a predefined set of subject categories, based on which category's
 * seed vocabulary best matches the abstract's text (or its already-
 * extracted RAKE keywords).
 *
 * This is NOT a trained machine-learning classifier — it's a
 * transparent, rule-based matcher: each category has a list of seed
 * words/phrases, and the abstract is scored against each category by
 * how much of that vocabulary appears in it. This is a legitimate,
 * well-documented approach (keyword-based / lexicon-based text
 * categorization) and — importantly for a thesis defense — every
 * decision it makes is explainable: you can always show exactly which
 * seed words matched and why a given category won.
 *
 * SCHOOL-SPECIFIC CATEGORIES
 *   Each school (tbl_departments) has its own category set, defined in
 *   categorizer_school_profiles(). A study is only ever categorized
 *   against the categories of the school it belongs to, so a School of
 *   Education study can only become e.g. "Mathematics Education" or
 *   "Filipino Language & Literature Education", never "IoT & Embedded
 *   Systems", and vice versa. The same school lists drive the adviser
 *   specializations (adviser_engine.php).
 *
 *   Schools are matched by NAME (keywords such as "computer",
 *   "education"), not by departmentID, so the mapping survives a
 *   database restore where IDs change. A school that matches no
 *   profile (for example, a newly added one) falls back to the full
 *   category list, so nothing breaks.
 *
 *   To add or change a category: add its seed words to
 *   categorizer_default_categories(), then list it under the right
 *   school in categorizer_school_profiles(). Afterwards, run
 *   Re-index Research once so existing studies are re-categorized.
 */

if (!defined('CATEGORIZER')) {
  define('CATEGORIZER', 1);

  /**
   * Master list: category name => seed words/phrases (lowercase). A
   * seed may be a single word ("kiosk") or a short phrase ("machine
   * learning"); both are matched on word boundaries (see
   * categorizer_score_category()).
   *
   * Which school may use which category is decided by
   * categorizer_school_profiles(), not here.
   */
  function categorizer_default_categories(): array {
    return [
      /* ---------------- School of Computer Studies ---------------- */
      'Software & Mobile Development' => [
        'mobile application','mobile app','android','ios','web application',
        'web-based','software development','cross-platform','flutter','kotlin',
        'laravel','javascript','user interface','ui','ux','frontend','backend',
        'database system','information system','management system','portal',
        'application','database','local database','web-based system',
      ],
      'Artificial Intelligence & NLP' => [
        'artificial intelligence','ai-powered','machine learning','deep learning',
        'neural network','natural language processing','nlp','chatbot',
        'retrieval-augmented generation','predictive','recommendation system',
        'computer vision','sentiment analysis','classification model',
        'prediction','transformer','transformer-based','code similarity',
        'plagiarism detection','image recognition',
      ],
      'IoT & Embedded Systems' => [
        'arduino','raspberry pi','internet of things','iot','sensor','rfid',
        'bluetooth','embedded system','microcontroller','automation system',
        'smart irrigation','smart parking','energy monitoring','soil monitoring',
        'water level','ultrasonic','gsm','sms alert','sms alerts','coin-operated',
        'filtration','hardware','smart energy',
      ],
      'Networking & Offline/Kiosk Systems' => [
        'offline','kiosk','lan-based','local area network','local-only',
        'offline-first','without internet','limited connectivity','repository',
        'digital repository','thesis repository','role-based access','network',
        'backup','recovery','server','cloud storage','lan sync',
      ],
      'Cybersecurity' => [
        'cybersecurity','encryption','authentication','vulnerability',
        'penetration testing','data privacy','intrusion','security system',
        'intrusion detection','malware','phishing',
      ],
      'Multimedia, GIS & Extended Reality' => [
        '3d','3d map','augmented reality','ar-assisted','virtual reality','vr',
        'game development','animation','multimedia','gis',
        'geographic information','map application','indoor navigation',
        'navigation','unity','visual markers',
      ],
      'Data Analytics & Decision Support' => [
        'data analytics','analytics','dashboard','data mining','business intelligence',
        'decision support','data visualization','big data','forecasting',
        'performance prediction','records system',
      ],

      /* ------------- School of Business and Management ------------- */
      'Business, Marketing & Entrepreneurship' => [
        'marketing strategies','entrepreneurial','entrepreneurship',
        'small business','consumer behavior','brand loyalty','brand perception',
        'impulse buying','promotional','e-commerce','digital marketing',
        'customer satisfaction','micro and small','sme','msme','pricing strategies',
        'pricing strategy','buying behavior','retail','green marketing',
        'social media marketing','corporate social responsibility','purchasing behavior',
        'customer engagement','succession planning','family-owned',
        'member satisfaction','customer reviews',
      ],
      'Finance & Accounting' => [
        'financial literacy','accounting','budgeting','cash flow','savings',
        'saving behavior','investment','taxation','financial management','cost',
        'revenue','loan','repayment','mobile wallet','cloud-based accounting',
        'bookkeeping','cooperative','cooperatives',
      ],
      'Human Resources & Organizational Behavior' => [
        'employee performance','job satisfaction','work stress','flexible work',
        'workplace','organizational','training program','recruitment',
        'employee engagement','human resource','turnover intention',
        'work-life balance','work-from-home','productivity of employees',
        'employee training','competency preparedness',
      ],
      'Operations & Supply Chain Management' => [
        'inventory management','inventory','stock-out','supply chain','logistics',
        'operations management','point-of-sale','procurement','fast-moving',
        'warehouse','operational efficiency','queueing',
      ],
      'Office Administration & Records Management' => [
        'office administration','office management','records management',
        'filing system','document management','clerical','administrative support',
        'office productivity','secretarial','office procedures','office technology',
        'office practices','administrative assistants',
      ],

      /* --------------------- School of Education ------------------- */
      'Mathematics Education' => [
        'mathematics','math','algebra','geometry','fractions','statistics',
        'problem-solving','problem solving','geogebra','manipulatives',
        'mathematics anxiety','numeracy','trigonometry','calculus','mathematical',
        'transformations','data literacy',
      ],
      'Filipino Language & Literature Education' => [
        'filipino','wika','panitikan','pagtuturo','komiks','sekondarya',
        'pagbasa','pagsulat','spoken word poetry','mag-aaral','kasanayan',
        'vlog reflections','filipino 11',
      ],
      'English Language & Literature Education' => [
        'english','reading comprehension','oral reading fluency','reading skills',
        'critical reading','narrative writing','writing skills','speaking fluency',
        'oral communication','listening','literature circles','young adult novels',
        'reader s theater','readers theater','process drama','interpretive reading',
        'vocabulary','grammar','task-based language teaching','digital storytelling',
        'podcast-based','reading workshops',
      ],
      'Science Education' => [
        'science','general science','earth and space science','scientific inquiry',
        'process skills','inquiry-based experiments','experiments',
        'laboratory activities','biology','chemistry','physics',
        'environmental investigations','conceptual change','digital simulations',
      ],
      'Social Studies Education' => [
        'araling panlipunan','social studies','philippine history','local history',
        'history','civic','civic reasoning','citizenship','political literacy',
        'democratic processes','structured academic controversy','community mapping',
        'service-learning','economics','contemporary issues','kontemporaryong isyung panlipunan',
      ],
      'Education & Instructional Design' => [
        'learning outcomes','instructional','classroom','teaching strategies',
        'student engagement','curriculum','flipped classroom','game-based',
        'mobile learning','differentiated instruction','pedagogical',
        'academic performance','blended learning','assessment','learning modules',
        'educational technology','peer-assisted','project-based learning',
        'cooperative learning','video lessons','learners',
      ],

      /* ----------- School of Hospitality and Tourism Management --------- */
      'Tourism & Destination Management' => [
        'tourism','tour guide','tour guiding','heritage','heritage tour',
        'destination image','tourist','tourists','travel','weekend getaway',
        'community-based tourism','coffee-themed tours','travel intentions',
        'travel motivations','online travel agencies','tourism promotion',
        'ecotourism','destinations',
      ],
      'Hotel, Resort & Lodging Operations' => [
        'hotel','hotels','resort','resorts','bed-and-breakfast','housekeeping',
        'front office','room bookings','lodging','accommodation','boutique hotels',
        'contactless services','budget hotels','lakeside resorts',
      ],
      'Food & Beverage and Culinary Services' => [
        'restaurant','restaurants','food and beverage','catering','food safety',
        'dining','buffet','culinary','menu','kitchen','food service',
        'ordering system','garden restaurants','casual dining',
      ],
      'Hospitality Service Quality & Workforce' => [
        'service quality','servqual','employee retention','training needs',
        'competency-based training','guest satisfaction','guest perception',
        'guest loyalty','sustainability practices','front office staff',
        'service efficiency',
      ],

      /* ------------------ School of Arts and Sciences ------------------- */
      'Psychology & Mental Health' => [
        'psychological','psychology','mental health','wellbeing','well-being',
        'stress','anxiety','depression','behavioral','counseling','self-esteem',
        'coping','resilience','personality','cognitive','emotional intelligence',
        'motivation','academic stress','burnout','loneliness',
      ],
      'Social Work & Community Development' => [
        'social work','community development','social welfare','4ps','pantawid',
        'vulnerable','indigent','solo parents','persons with disability','pwd',
        'senior citizens','elderly','out-of-school youth','livelihood',
        'social services','child welfare','family','street children','barangay',
      ],
      'Health & Wellness' => [
        'health','health outcomes','nutrition','physical activity',
        'health practices','hygiene','sleep','substance use','smoking','vaping',
        'health-seeking behavior','wellness',
      ],
    ];
  }

  /**
   * School profiles: which categories each school may use.
   *
   * 'match' are lowercase words looked for in tbl_departments.departmentName.
   * Profiles are checked IN ORDER and the first match wins, so the
   * Hospitality and Tourism profile comes before Business (both school
   * names contain the word "Management").
   */
  function categorizer_school_profiles(): array {
    return [
      'hospitality_tourism' => [
        'label' => 'School of Hospitality and Tourism Management',
        'match' => ['hospitality', 'tourism'],
        'categories' => [
          'Tourism & Destination Management',
          'Hotel, Resort & Lodging Operations',
          'Food & Beverage and Culinary Services',
          'Hospitality Service Quality & Workforce',
        ],
      ],
      'computer_studies' => [
        'label' => 'School of Computer Studies',
        'match' => ['computer', 'information technology', 'computing'],
        'categories' => [
          'Software & Mobile Development',
          'Artificial Intelligence & NLP',
          'IoT & Embedded Systems',
          'Networking & Offline/Kiosk Systems',
          'Cybersecurity',
          'Multimedia, GIS & Extended Reality',
          'Data Analytics & Decision Support',
        ],
      ],
      'business' => [
        'label' => 'School of Business and Management',
        'match' => ['business', 'accountancy', 'office administration'],
        'categories' => [
          'Business, Marketing & Entrepreneurship',
          'Finance & Accounting',
          'Human Resources & Organizational Behavior',
          'Operations & Supply Chain Management',
          'Office Administration & Records Management',
        ],
      ],
      'education' => [
        'label' => 'School of Education',
        'match' => ['education', 'teacher'],
        'categories' => [
          'Mathematics Education',
          'Filipino Language & Literature Education',
          'English Language & Literature Education',
          'Science Education',
          'Social Studies Education',
          'Education & Instructional Design',
        ],
      ],
      'arts_sciences' => [
        'label' => 'School of Arts and Sciences',
        'match' => ['arts and sciences', 'arts & sciences', 'psychology', 'social work'],
        'categories' => [
          'Psychology & Mental Health',
          'Social Work & Community Development',
          'Health & Wellness',
        ],
      ],
    ];
  }

  /**
   * "General" categories: broad areas that only win when no specific
   * category of the same school matches. Without this rule, generic
   * teaching words ("game-based", "flipped classroom") would outscore
   * the subject itself, so "Game-Based Mobile Learning in Algebra"
   * would land in the general education area instead of
   * Mathematics Education.
   */
  function categorizer_general_categories(): array {
    return ['Education & Instructional Design'];
  }

  /**
   * Key of the school profile a department name belongs to, or null
   * when the name matches no profile.
   */
  function categorizer_school_key(?string $departmentName): ?string {
    $name = mb_strtolower(trim((string)$departmentName), 'UTF-8');
    if ($name === '') return null;
    foreach (categorizer_school_profiles() as $key => $profile) {
      foreach ($profile['match'] as $word) {
        if (mb_strpos($name, $word) !== false) return $key;
      }
    }
    return null;
  }

  /**
   * Category => seeds map a department may use. Unknown or empty
   * department names get the full master list (safe fallback).
   */
  function categorizer_categories_for_department(?string $departmentName): array {
    $all = categorizer_default_categories();
    $key = categorizer_school_key($departmentName);
    if ($key === null) return $all;
    $out = [];
    foreach (categorizer_school_profiles()[$key]['categories'] as $cat) {
      if (isset($all[$cat])) $out[$cat] = $all[$cat];
    }
    return $out ?: $all;
  }

  /** Category NAMES a department may use (same fallback rule). */
  function categorizer_category_names_for_department(?string $departmentName): array {
    return array_keys(categorizer_categories_for_department($departmentName));
  }

  /** Department name for an ID (cached per request). '' when not found. */
  function categorizer_department_name(mysqli $conn, int $departmentID): string {
    static $cache = [];
    if ($departmentID <= 0) return '';
    if (array_key_exists($departmentID, $cache)) return $cache[$departmentID];
    $name = '';
    if ($st = $conn->prepare("SELECT departmentName FROM tbl_departments WHERE departmentID = ? LIMIT 1")) {
      $st->bind_param('i', $departmentID);
      $st->execute();
      $row = $st->get_result()->fetch_assoc();
      $name = (string)($row['departmentName'] ?? '');
      $st->close();
    }
    return $cache[$departmentID] = $name;
  }

  /**
   * Categorize text using ONLY the categories of the given department.
   * This is what upload, edit and re-index use.
   */
  function categorize_for_department(mysqli $conn, string $text, int $departmentID, float $minScore = 1.0): array {
    $deptName = categorizer_department_name($conn, $departmentID);
    return categorize_text($text, categorizer_categories_for_department($deptName), $minScore);
  }

  /**
   * Tokenize text the same forgiving way categorization needs: lowercase,
   * collapse whitespace, strip most punctuation but keep hyphens (many
   * seed phrases use them, e.g. "lan-based").
   */
  function categorizer_normalize(string $text): string {
    $text = mb_strtolower($text);
    $text = preg_replace('/[^\p{L}\p{N}\s\-]/u', ' ', $text);
    $text = preg_replace('/\s+/', ' ', $text);
    return trim($text);
  }

  /**
   * Score one category's seed list against normalized text. Each seed
   * phrase that appears adds a point, weighted slightly higher for
   * longer (more specific) phrases so a precise multi-word match counts
   * for more than a generic single word.
   *
   * Uses word-boundary regex matching, not plain substring search.
   * Plain substring matching is unsafe here: a short seed like "ui" or
   * "ux" would otherwise match inside completely unrelated words (e.g.
   * "ui" is a literal substring of "guiding" and "building"). Word
   * boundaries (\b) require the seed to start/end at an actual word
   * edge, so "ui" matches standalone "UI" but not the "ui" inside
   * "guiding".
   */
  function categorizer_score_category(string $normalizedText, array $seeds): float {
    $score = 0.0;
    foreach ($seeds as $seed) {
      $seed = categorizer_normalize($seed);
      if ($seed === '') continue;
      $pattern = '/\b' . str_replace('\\-', '-', preg_quote($seed, '/')) . '\b/u';
      if (preg_match($pattern, $normalizedText)) {
        $wordCount = substr_count($seed, ' ') + 1;
        $score += 1.0 + (($wordCount - 1) * 0.5); // bonus for multi-word specificity
      }
    }
    return $score;
  }

  /**
   * Categorize a block of text against a category list.
   *
   * @param string $text
   * @param array|null $categories  Category map to use; pass null for the full
   *                                 master list. For a specific school use
   *                                 categorizer_categories_for_department() or
   *                                 categorize_for_department().
   * @param float $minScore          Minimum score to accept a category;
   *                                 below this, returns 'Uncategorized'.
   * @return array{
   *   category: string,
   *   score: float,
   *   all_scores: array<string,float>   // every category's raw score, for transparency/debugging
   * }
   */
  function categorize_text(string $text, ?array $categories = null, float $minScore = 1.0): array {
    $categories = $categories ?? categorizer_default_categories();
    $normalized = categorizer_normalize($text);

    $scores = [];
    foreach ($categories as $name => $seeds) {
      $scores[$name] = categorizer_score_category($normalized, $seeds);
    }

    arsort($scores);
    $topCategory = array_key_first($scores);
    $topScore = $scores[$topCategory] ?? 0.0;

    // A specific category beats a "general" one (see
    // categorizer_general_categories()) whenever it matches at all.
    $general = array_flip(categorizer_general_categories());
    if ($topCategory !== null && isset($general[$topCategory])) {
      foreach ($scores as $name => $sc) {
        if (!isset($general[$name]) && $sc >= $minScore && $sc > 0) {
          $topCategory = $name;
          $topScore = $sc;
          break;
        }
      }
    }

    if ($topScore < $minScore) {
      return ['category' => 'Uncategorized', 'score' => 0.0, 'all_scores' => $scores];
    }

    return ['category' => $topCategory, 'score' => $topScore, 'all_scores' => $scores];
  }

  /**
   * Same as categorize_text(), but takes a list of already-extracted
   * keyword phrases (e.g. from extract_keyword_tags() in
   * keyword_extractor.php) instead of raw text — convenient when you've
   * already run keyword extraction and don't want to re-scan the full
   * abstract text separately.
   */
  function categorize_from_keywords(array $keywords, ?array $categories = null, float $minScore = 1.0): array {
    return categorize_text(implode('. ', $keywords), $categories, $minScore);
  }
}
