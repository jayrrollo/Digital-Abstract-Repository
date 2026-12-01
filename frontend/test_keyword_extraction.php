<?php
require_once __DIR__ . '/../backend/includes/keyword_extractor.php';

$sample = "This study presents a LAN-based digital thesis repository kiosk with "
        . "role-based access and offline PDF viewing for academic research. The "
        . "system addresses limited internet connectivity in campus environments "
        . "by allowing students to browse, search, and view thesis abstracts and "
        . "manuscripts entirely over a local area network, without requiring an "
        . "active internet connection. Research coordinators can upload abstracts "
        . "and manuscripts, tag them by department and program, and generate "
        . "usage reports showing the most viewed abstracts over time.";

$text = trim($_POST['text'] ?? $sample);
$topN = max(1, min(20, (int)($_POST['topn'] ?? 10)));
$keywords = extract_keywords($text, $topN);

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<title>Keyword Extraction Test</title>
<style>
  body { font-family: Segoe UI, Arial, sans-serif; max-width: 760px; margin: 40px auto; padding: 0 16px; color:#222; }
  h2 { margin-bottom: 4px; }
  textarea { width: 100%; height: 160px; font-family: inherit; font-size: 14px; padding: 10px; box-sizing: border-box; }
  input[type=number] { width: 60px; padding: 4px; }
  button { padding: 8px 18px; background:#7a0c0c; color:#fff; border:none; border-radius:4px; cursor:pointer; font-size:14px; }
  button:hover { background:#5c0909; }
  .tag { display:inline-block; background:#f1e9e2; border:1px solid #d8c7b8; color:#5c3d1f; padding:5px 12px; border-radius:16px; margin:4px 6px 4px 0; font-size:13.5px; }
  .score { color:#999; font-size:11.5px; }
  table { width:100%; border-collapse: collapse; margin-top: 10px; }
  td, th { text-align:left; padding:6px 10px; border-bottom:1px solid #eee; font-size:14px; }
  .muted { color:#777; font-size:13px; }
</style>
</head>
<body>

<h2>Keyword Extraction Test</h2>
<p class="muted">Paste any abstract text below and see which keyword phrases RAKE pulls out. No PDFs needed for this test — once this is tuned the way you want, the next step is extracting text from your actual abstract PDFs to feed in automatically.</p>

<form method="POST">
  <textarea name="text"><?= h($text) ?></textarea>
  <div style="margin-top:8px;">
    Number of keywords: <input type="number" name="topn" value="<?= h($topN) ?>">
    <button type="submit" style="margin-left:10px;">Extract Keywords</button>
  </div>
</form>

<h3 style="margin-top:28px;">As tags (title-cased, ready for tbl_researchtags)</h3>
<div>
<?php if (empty($keywords)): ?>
  <p class="muted">No keywords extracted — try longer text.</p>
<?php else: foreach ($keywords as $kw): ?>
  <span class="tag"><?= h(mb_convert_case($kw['phrase'], MB_CASE_TITLE, 'UTF-8')) ?></span>
<?php endforeach; endif; ?>
</div>

<h3 style="margin-top:28px;">Raw scores</h3>
<table>
<tr><th>Phrase</th><th>Score</th></tr>
<?php foreach ($keywords as $kw): ?>
<tr><td><?= h($kw['phrase']) ?></td><td><?= h($kw['score']) ?></td></tr>
<?php endforeach; ?>
</table>

</body>
</html>
