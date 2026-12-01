<?php
/**
 * similarity_engine.php
 *
 * Pure-PHP TF-IDF vectorization and cosine similarity. No external
 * libraries, no network calls. Shared by:
 *   - Related-studies recommendation (student_dashboard.php)
 *   - Text-similarity / plagiarism-style check (coordinator tool)
 *   - Upgraded ("semantic-ish") search ranking (search_abstracts.php)
 *
 * TF-IDF (Term Frequency - Inverse Document Frequency) and cosine
 * similarity are standard, citable information-retrieval techniques:
 *   - TF-IDF scores each word in a document by how often it appears in
 *     THAT document, discounted by how common it is across ALL documents
 *     (so "the" scores near zero everywhere, but "kiosk" scores high in
 *     documents that are actually about kiosks).
 *   - Cosine similarity measures how similar two documents' TF-IDF score
 *     vectors are, as the cosine of the angle between them (1.0 =
 *     identical topic distribution, 0.0 = no shared vocabulary).
 *
 * This operates entirely on arrays of plain text passed in by the
 * caller — it has no mysqli dependency, so it can be unit-tested with
 * plain arrays. The caller is responsible for fetching documents from
 * the database and handing them to these functions as ['id' => text].
 */

if (!defined('SIMILARITY_ENGINE')) {
  define('SIMILARITY_ENGINE', 1);

  /**
   * Basic English stopwords for TF-IDF tokenization. Intentionally a
   * different (simpler) list than RAKE's — TF-IDF wants individual
   * words, not phrase boundaries, so this just needs to exclude words
   * with no discriminative value.
   */
  function tfidf_stopwords(): array {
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
      'yourselves','also','using','used','use','study','paper','result','results',
    ];
    $list = array_fill_keys($words, true);
    return $list;
  }

  /**
   * Tokenize text into a list of normalized words: lowercase, stripped
   * of punctuation, stopwords removed, numbers removed, words under 2
   * characters removed.
   */
  function tfidf_tokenize(string $text): array {
    $text = mb_strtolower($text);
    $text = preg_replace('/[^\p{L}\p{N}\s\-]/u', ' ', $text);
    $words = preg_split('/\s+/u', trim($text));
    $stop = tfidf_stopwords();
    $out = [];
    foreach ($words as $w) {
      $w = trim($w, '-');
      if ($w === '' || mb_strlen($w) < 2) continue;
      if (isset($stop[$w])) continue;
      if (is_numeric($w)) continue;
      $out[] = $w;
    }
    return $out;
  }

  /**
   * Build a TF-IDF model from a corpus of documents.
   *
   * @param array $documents  ['docID' => 'raw text', ...]
   * @return array{
   *   vectors: array<string, array<string,float>>,  // docID => [word => tfidf score]
   *   vocabulary: array<string,int>                  // word => document frequency
   * }
   */
  function tfidf_build_corpus(array $documents): array {
    $docTokens = [];       // docID => [word, word, ...]
    $docFreq   = [];       // word => number of documents containing it
    $N = count($documents);

    foreach ($documents as $docID => $text) {
      $tokens = tfidf_tokenize((string)$text);
      $docTokens[$docID] = $tokens;
      $seen = array_unique($tokens);
      foreach ($seen as $w) {
        $docFreq[$w] = ($docFreq[$w] ?? 0) + 1;
      }
    }

    $vectors = [];
    foreach ($docTokens as $docID => $tokens) {
      if (empty($tokens)) { $vectors[$docID] = []; continue; }

      $termFreq = array_count_values($tokens);
      $totalTerms = count($tokens);

      $vec = [];
      foreach ($termFreq as $word => $count) {
        $tf  = $count / $totalTerms;
        // +1 smoothing avoids division by zero / log(1) = 0 collapsing
        // a word that appears in every document to exactly zero weight.
        $idf = log(($N + 1) / ($docFreq[$word] + 1)) + 1;
        $vec[$word] = $tf * $idf;
      }
      $vectors[$docID] = $vec;
    }

    return ['vectors' => $vectors, 'vocabulary' => $docFreq];
  }

  /**
   * Cosine similarity between two TF-IDF vectors (sparse arrays of
   * word => score). Returns a value in [0, 1] for these non-negative
   * vectors (1 = identical direction/topic distribution, 0 = no
   * shared vocabulary).
   */
  function cosine_similarity(array $vecA, array $vecB): float {
    if (empty($vecA) || empty($vecB)) return 0.0;

    // Iterate the smaller vector for efficiency.
    if (count($vecA) > count($vecB)) { [$vecA, $vecB] = [$vecB, $vecA]; }

    $dot = 0.0;
    foreach ($vecA as $word => $score) {
      if (isset($vecB[$word])) {
        $dot += $score * $vecB[$word];
      }
    }

    $magA = sqrt(array_sum(array_map(fn($v) => $v * $v, $vecA)));
    $magB = sqrt(array_sum(array_map(fn($v) => $v * $v, $vecB)));

    if ($magA == 0.0 || $magB == 0.0) return 0.0;

    $sim = $dot / ($magA * $magB);
    // Clamp for float rounding noise (should never exceed 1.0 for
    // non-negative TF-IDF vectors, but guard anyway).
    return max(0.0, min(1.0, $sim));
  }

  /**
   * Convenience: given one document's raw text and a corpus of other
   * documents (['docID' => text]), return the corpus IDs ranked by
   * similarity to the target text, highest first.
   *
   * @return array<int, array{id: mixed, score: float}>
   */
  function find_most_similar(string $targetText, array $corpusDocuments, int $topN = 10, float $minScore = 0.0): array {
    $all = $corpusDocuments;
    $all['__target__'] = $targetText;

    $model = tfidf_build_corpus($all);
    $targetVec = $model['vectors']['__target__'] ?? [];

    $scores = [];
    foreach ($corpusDocuments as $docID => $text) {
      $vec = $model['vectors'][$docID] ?? [];
      $score = cosine_similarity($targetVec, $vec);
      if ($score >= $minScore) {
        $scores[] = ['id' => $docID, 'score' => round($score, 4)];
      }
    }

    usort($scores, fn($a, $b) => $b['score'] <=> $a['score']);
    return array_slice($scores, 0, $topN);
  }

  /**
   * Compare ALL documents in a corpus pairwise and return pairs whose
   * similarity meets or exceeds $minScore, highest first. Used by the
   * similarity/plagiarism-style check, which looks at the whole
   * collection rather than one document against the rest.
   *
   * @return array<int, array{a: mixed, b: mixed, score: float}>
   */
  function find_similar_pairs(array $documents, float $minScore = 0.3): array {
    $model = tfidf_build_corpus($documents);
    $ids = array_keys($documents);
    $n = count($ids);

    $pairs = [];
    for ($i = 0; $i < $n; $i++) {
      for ($j = $i + 1; $j < $n; $j++) {
        $idA = $ids[$i];
        $idB = $ids[$j];
        $vecA = $model['vectors'][$idA] ?? [];
        $vecB = $model['vectors'][$idB] ?? [];
        $score = cosine_similarity($vecA, $vecB);
        if ($score >= $minScore) {
          $pairs[] = ['a' => $idA, 'b' => $idB, 'score' => round($score, 4)];
        }
      }
    }

    usort($pairs, fn($x, $y) => $y['score'] <=> $x['score']);
    return $pairs;
  }
}
