<?php
/**
 * similarity_checker.php
 *
 * Pure-PHP, dependency-free intra-repository duplicate/similarity checker.
 *
 * This is deliberately NOT an internet-based plagiarism checker (that would
 * need a paid third-party service — Turnitin, iThenticate, Copyscape — plus
 * real internet access, which is a separate decision from this feature).
 * What this does instead: compare a research's abstract text against every
 * OTHER research already in this repository, using TF-IDF vectors and
 * cosine similarity, to catch content that's suspiciously close to — or a
 * resubmission/duplicate of — something already archived here. Entirely
 * offline, no API keys, no cost.
 *
 * How it works, in short:
 *   1. Tokenize each document's text (lowercase, strip punctuation, drop
 *      common stopwords and very short/numeric tokens).
 *   2. Build a TF-IDF vector per document across the whole corpus (terms
 *      that appear in most documents — "research", "study", "university",
 *      etc. — get weighted down automatically, since IDF naturally
 *      de-emphasizes words common across many documents; terms distinctive
 *      to a particular topic get weighted up).
 *   3. Compare two documents via cosine similarity between their vectors —
 *      a score from 0 (nothing in common) to 1 (identical word usage).
 *
 * Cosine similarity on word usage isn't the same as true plagiarism
 * detection (it won't catch paraphrasing, and two unrelated abstracts that
 * both happen to use a lot of the same domain vocabulary can still score
 * moderately high) — but it's a solid, explainable first pass for "does
 * this look suspiciously like something already in our own archive,"
 * which is exactly the internal-duplicate use case this was built for.
 */

if (!defined('SIMILARITY_CHECKER')) {
  define('SIMILARITY_CHECKER', 1);

  /**
   * Common English stopwords, plus a handful of words so generic to
   * academic abstracts (research, study, university, student, etc.) that
   * they'd otherwise swamp every comparison and make unrelated abstracts
   * look artificially similar just for being academic writing.
   */
  function similarity_stopwords(): array {
    static $stop = null;
    if ($stop === null) {
      $stop = array_flip([
        'the','a','an','and','or','but','if','then','else','when','at','by','for','with','about','against',
        'between','into','through','during','before','after','above','below','to','from','up','down','in',
        'out','on','off','over','under','again','further','once','here','there','all','any','both','each',
        'few','more','most','other','some','such','no','nor','not','only','own','same','so','than','too',
        'very','can','will','just','should','now','of','is','are','was','were','be','been','being','have',
        'has','had','having','do','does','did','doing','would','could','might','must','shall','this','that',
        'these','those','it','its','as','also','which','what','who','whom','how','why','where','while',
        'study','studies','research','researcher','researchers','paper','abstract','abstracts','university',
        'college','school','student','students','using','used','use','uses','based','system','systems',
        'results','result','data','analysis','method','methods','conducted','purpose','aims','aim','aimed',
        'developed','development','proposed','findings','conclusion','conclusions','respondents','among',
        'city','tagaytay',
      ]);
    }
    return $stop;
  }

  /**
   * Split raw text into lowercase word tokens, dropping punctuation,
   * stopwords, bare numbers, and anything shorter than 3 characters.
   */
  function similarity_tokenize(string $text): array {
    $text = mb_strtolower($text, 'UTF-8');
    $text = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text);
    $parts = preg_split('/\s+/u', trim($text));
    $stop = similarity_stopwords();
    $tokens = [];
    foreach ($parts as $p) {
      if ($p === '' || mb_strlen($p, 'UTF-8') < 3) continue;
      if (isset($stop[$p])) continue;
      if (ctype_digit($p)) continue;
      $tokens[] = $p;
    }
    return $tokens;
  }

  /** Raw term-frequency counts for one document's tokens. */
  function similarity_term_freq(array $tokens): array {
    $tf = [];
    foreach ($tokens as $t) {
      $tf[$t] = ($tf[$t] ?? 0) + 1;
    }
    return $tf;
  }

  /**
   * Build a TF-IDF vector for every document in a corpus.
   *
   * @param array $corpus [documentID => rawText]
   * @return array [documentID => [term => tfidfWeight]]
   */
  function similarity_build_tfidf_corpus(array $corpus): array {
    $docTf = [];
    foreach ($corpus as $id => $text) {
      $docTf[$id] = similarity_term_freq(similarity_tokenize((string) $text));
    }

    $N = count($docTf);
    $df = [];
    foreach ($docTf as $tf) {
      foreach (array_keys($tf) as $term) {
        $df[$term] = ($df[$term] ?? 0) + 1;
      }
    }

    // Smoothed IDF (sklearn-style): log((1+N)/(1+df)) + 1 — never zero or
    // negative, and a term in every document still gets some weight
    // rather than vanishing entirely.
    $idf = [];
    foreach ($df as $term => $count) {
      $idf[$term] = log((1 + $N) / (1 + $count)) + 1;
    }

    $vectors = [];
    foreach ($docTf as $id => $tf) {
      $vec = [];
      foreach ($tf as $term => $count) {
        $vec[$term] = $count * ($idf[$term] ?? 0);
      }
      $vectors[$id] = $vec;
    }
    return $vectors;
  }

  /** Euclidean norm of a sparse term=>weight vector. */
  function similarity_vector_norm(array $vec): float {
    $sum = 0.0;
    foreach ($vec as $w) {
      $sum += $w * $w;
    }
    return sqrt($sum);
  }

  /**
   * Cosine similarity between two sparse TF-IDF vectors. Pass precomputed
   * norms when comparing one vector against many (avoids recomputing the
   * same norm repeatedly).
   */
  function similarity_cosine(array $vecA, array $vecB, ?float $normA = null, ?float $normB = null): float {
    $normA = $normA ?? similarity_vector_norm($vecA);
    $normB = $normB ?? similarity_vector_norm($vecB);
    if ($normA <= 0.0 || $normB <= 0.0) return 0.0;

    // Iterate the smaller vector for the dot product — cheaper when one
    // document is much shorter than the other.
    if (count($vecA) > count($vecB)) {
      $tmp = $vecA; $vecA = $vecB; $vecB = $tmp;
    }
    $dot = 0.0;
    foreach ($vecA as $term => $w) {
      if (isset($vecB[$term])) {
        $dot += $w * $vecB[$term];
      }
    }
    return $dot / ($normA * $normB);
  }

  /**
   * Compare one research record's text against every other record in the
   * corpus, returning similarity scores sorted highest first.
   *
   * @param array $corpus   [researchID => abstractText] for every record
   *                        to compare against (should include $targetID).
   * @param int   $targetID The record to check against the rest.
   * @return array [ ['id' => researchID, 'score' => float 0..1], ... ]
   *               excluding the target itself, sorted descending by score.
   */
  function find_similar_research(array $corpus, int $targetID): array {
    if (!isset($corpus[$targetID])) return [];

    $vectors = similarity_build_tfidf_corpus($corpus);
    $norms = [];
    foreach ($vectors as $id => $vec) {
      $norms[$id] = similarity_vector_norm($vec);
    }

    $targetVec = $vectors[$targetID];
    $targetNorm = $norms[$targetID];

    $out = [];
    foreach ($vectors as $id => $vec) {
      if ($id === $targetID) continue;
      $out[] = ['id' => $id, 'score' => similarity_cosine($targetVec, $vec, $targetNorm, $norms[$id])];
    }
    usort($out, fn($a, $b) => $b['score'] <=> $a['score']);
    return $out;
  }

  /**
   * Scan an entire corpus for any pair of records scoring at or above
   * $threshold — a system-wide "possible duplicates" report.
   *
   * @param array $corpus    [researchID => abstractText]
   * @param float $threshold Minimum cosine similarity (0..1) to report.
   * @return array [ ['id_a'=>, 'id_b'=>, 'score'=>], ... ] sorted
   *               descending by score.
   */
  function find_all_similar_pairs(array $corpus, float $threshold = 0.35): array {
    $vectors = similarity_build_tfidf_corpus($corpus);
    $ids = array_keys($vectors);
    $norms = [];
    foreach ($vectors as $id => $vec) {
      $norms[$id] = similarity_vector_norm($vec);
    }

    $pairs = [];
    $n = count($ids);
    for ($i = 0; $i < $n; $i++) {
      for ($j = $i + 1; $j < $n; $j++) {
        $a = $ids[$i];
        $b = $ids[$j];
        $score = similarity_cosine($vectors[$a], $vectors[$b], $norms[$a], $norms[$b]);
        if ($score >= $threshold) {
          $pairs[] = ['id_a' => $a, 'id_b' => $b, 'score' => $score];
        }
      }
    }
    usort($pairs, fn($x, $y) => $y['score'] <=> $x['score']);
    return $pairs;
  }
}
