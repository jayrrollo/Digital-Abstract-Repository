<?php
// coor-generate_report_pdf.php - FPDI template page 1 only, all pages same size,
// single signature block at END (never split), names printed BELOW the underline,
// Inventory wraps long text, long author lists supported.
// ("Recent Additions" was removed: it repeated the first 50 rows of the Inventory table.)
// ✅ UPDATED: Removed "Added" date column and replaced with "Adviser" (Inventory + Recent Additions).
// ✅ UPDATED: Renamed "Abstract Inventory" section to "Research Uploads".
// Prepared by = logged-in coordinator (userFirstname + userLastname; NO username fallback)
// Approved by = Research Head in same departmentID (or NULL dept for heads), signatureEligible=1 (excludes backups), active preferred.

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
if (function_exists('date_default_timezone_set')) date_default_timezone_set('Asia/Manila');

/* ---------- Fallback labels (used only if no eligible Research Head is found) ---------- */
const FALLBACK_HEAD_NAME  = 'Department Head';
const FALLBACK_HEAD_TITLE = 'Department Head';

/* ---------- Auth ---------- */
$role     = $_SESSION['role']     ?? '';
$username = $_SESSION['username'] ?? '';
if (!$username || $role !== 'Research Coordinator') { header('Location: login.php'); exit(); }

/* ---------- Small helpers ---------- */
function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function pdfs($s){
  $s = (string)$s;
  $out = @iconv('UTF-8','ISO-8859-1//TRANSLIT',$s);
  if ($out === false) $out = mb_convert_encoding($s, 'ISO-8859-1', 'UTF-8');
  return $out;
}
function table_exists(mysqli $conn, string $table): bool {
  $like = $conn->real_escape_string($table);
  $res = $conn->query("SHOW TABLES LIKE '{$like}'");
  return $res && $res->num_rows > 0;
}
function column_exists(mysqli $conn, string $table, string $column): bool {
  $t = $conn->real_escape_string($table);
  $c = $conn->real_escape_string($column);
  $res = $conn->query("SHOW COLUMNS FROM `{$t}` LIKE '{$c}'");
  return $res && $res->num_rows > 0;
}
function bind_params_ref(mysqli_stmt $stmt, string $types, array &$params): void {
  $refs = [];
  foreach ($params as $k => &$v) { $refs[$k] = &$v; }
  array_unshift($refs, $types);
  call_user_func_array([$stmt, 'bind_param'], $refs);
}
/** EXACTLY use userFirstname + userLastname when present */
function pick_user_name(array $row): string {
  $first = trim((string)($row['userFirstname'] ?? ''));
  $last  = trim((string)($row['userLastname']  ?? ''));
  return trim($first . ' ' . $last);
}
/** fallback scan for other common name columns (never username) */
function first_last_from_row(array $row, string $fallback=''): string {
  $firstKeys = ['firstName','firstname','first_name','givenName','given_name','fname','f_name'];
  $lastKeys  = ['lastName','lastname','last_name','surname','surName','lname','l_name','family_name'];
  $first = ''; foreach ($firstKeys as $k) { if (!empty($row[$k])) { $first = trim((string)$row[$k]); break; } }
  $last  = ''; foreach ($lastKeys  as $k) { if (!empty($row[$k])) { $last  = trim((string)$row[$k]); break; } }
  if ($first !== '' && $last !== '') return trim($first.' '.$last);
  if ($first !== '') return $first;
  if ($last  !== '') return $last;
  foreach (['fullName','full_name','displayName','display_name','name'] as $k) {
    if (!empty($row[$k])) return trim((string)$row[$k]);
  }
  return $fallback;
}

/* ---------- Map user schema (always use departmentID) ---------- */
function map_user_cols(mysqli $conn): array {
  $T = 'tbl_users';

  $U_UN   = column_exists($conn,$T,'userName')      ? 'userName'      : (column_exists($conn,$T,'username') ? 'username' : 'userName');
  $U_ID   = column_exists($conn,$T,'userID')        ? 'userID'        : (column_exists($conn,$T,'id') ? 'id' : 'userID');
  $U_FN   = column_exists($conn,$T,'userFirstname') ? 'userFirstname' : (column_exists($conn,$T,'firstname') ? 'firstname' : 'userFirstname');
  $U_LN   = column_exists($conn,$T,'userLastname')  ? 'userLastname'  : (column_exists($conn,$T,'lastname')  ? 'lastname'  : 'userLastname');
  $U_ROLE = column_exists($conn,$T,'userRole')      ? 'userRole'      : (column_exists($conn,$T,'role') ? 'role' : 'userRole');

  $U_DEPT = 'departmentID';

  if (column_exists($conn,$T,'userStatus')) {
    $activeCond = "LOWER(TRIM(`userStatus`))='active'";
  } elseif (column_exists($conn,$T,'user_Status')) {
    $activeCond = "`user_Status`=1";
  } else {
    $activeCond = "1=1";
  }

  $hasSig = column_exists($conn,$T,'signatureEligible');
  $sigCond = $hasSig ? "`signatureEligible`=1" : "1=1";

  return compact('T','U_UN','U_ID','U_FN','U_LN','U_ROLE','U_DEPT','activeCond','sigCond','hasSig');
}

/* ---------- Select the Research Head for "Approved by" ---------- */
function find_primary_head_row(mysqli $conn, array $M, int $deptId): ?array {
  $preferOrder = "ORDER BY (CASE WHEN `{$M['U_DEPT']}`=? THEN 0 ELSE 1 END), `{$M['U_ID']}` ASC";

  $sql1 = "SELECT * FROM `{$M['T']}`
           WHERE (`{$M['U_DEPT']}`=? OR `{$M['U_DEPT']}` IS NULL)
             AND `{$M['U_ROLE']}`='Research Head'
             AND {$M['activeCond']}
             AND {$M['sigCond']}
           {$preferOrder}
           LIMIT 1";
  if ($st = $conn->prepare($sql1)) {
    $st->bind_param('ii', $deptId, $deptId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if ($row) return $row;
  }

  $sql2 = "SELECT * FROM `{$M['T']}`
           WHERE (`{$M['U_DEPT']}`=? OR `{$M['U_DEPT']}` IS NULL)
             AND `{$M['U_ROLE']}` LIKE '%Head%'
             AND {$M['activeCond']}
             AND {$M['sigCond']}
           {$preferOrder}
           LIMIT 1";
  if ($st = $conn->prepare($sql2)) {
    $st->bind_param('ii', $deptId, $deptId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if ($row) return $row;
  }

  $sql3 = "SELECT * FROM `{$M['T']}`
           WHERE (`{$M['U_DEPT']}`=? OR `{$M['U_DEPT']}` IS NULL)
             AND `{$M['U_ROLE']}`='Research Head'
             AND {$M['sigCond']}
           {$preferOrder}
           LIMIT 1";
  if ($st = $conn->prepare($sql3)) {
    $st->bind_param('ii', $deptId, $deptId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if ($row) return $row;
  }

  $sql4 = "SELECT * FROM `{$M['T']}`
           WHERE (`{$M['U_DEPT']}`=? OR `{$M['U_DEPT']}` IS NULL)
             AND `{$M['U_ROLE']}` LIKE '%Head%'
             AND {$M['sigCond']}
           {$preferOrder}
           LIMIT 1";
  if ($st = $conn->prepare($sql4)) {
    $st->bind_param('ii', $deptId, $deptId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if ($row) return $row;
  }

  return null;
}

/* ---------- Libraries (no Composer) ---------- */
$fpdf = __DIR__ . '/../backend/libs/fpdf186/fpdf.php';
$fpdi = __DIR__ . '/../backend/libs/FPDI-2.6.4/src/autoload.php';
if (!is_file($fpdf)) die("FPDF not found at {$fpdf}");
if (!is_file($fpdi)) die("FPDI autoload not found at {$fpdi}");
require_once $fpdf;
require_once $fpdi;

use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException;
use setasign\Fpdi\PdfReader\PdfReaderException;

/* ---------- Load current user ---------- */
$M = map_user_cols($conn);

$coordRow = [];
$sqlMe = "SELECT *,
                 `{$M['U_FN']}`   AS userFirstname,
                 `{$M['U_LN']}`   AS userLastname
          FROM `{$M['T']}`
          WHERE `{$M['U_UN']}`=? LIMIT 1";
$u = $conn->prepare($sqlMe);
$u->bind_param('s', $username);
$u->execute();
$coordRow = $u->get_result()->fetch_assoc() ?: [];
$u->close();

$coordDeptId = (int)($coordRow['departmentID'] ?? 0);
if (!$coordDeptId) { die('Missing department context.'); }

/* ---------- Prepared / Approved names ---------- */
$preparedBy = pick_user_name($coordRow);
if ($preparedBy === '') { $preparedBy = first_last_from_row($coordRow, ''); }
$preparedTitle  = 'Research Coordinator';

$headRow = find_primary_head_row($conn, $M, $coordDeptId);
if ($headRow) {
  if (!isset($headRow['userFirstname'])) $headRow['userFirstname'] = $headRow[$M['U_FN']] ?? '';
  if (!isset($headRow['userLastname']))  $headRow['userLastname']  = $headRow[$M['U_LN']] ?? '';
  $approvedBy = pick_user_name($headRow);
  if ($approvedBy === '') $approvedBy = first_last_from_row($headRow, '');
  $approvedTitle = 'Research Head';
} else {
  $approvedBy    = FALLBACK_HEAD_NAME;
  $approvedTitle = FALLBACK_HEAD_TITLE;
}

if (isset($_GET['prepared_by']))    $preparedBy    = trim((string)$_GET['prepared_by']);
if (isset($_GET['prepared_title'])) $preparedTitle = trim((string)$_GET['prepared_title']);
if (isset($_GET['approved_by']))    $approvedBy    = trim((string)$_GET['approved_by']);
if (isset($_GET['approved_title'])) $approvedTitle = trim((string)$_GET['approved_title']);

/* ---------- Filters ---------- */
$nowYear      = (int)date('Y');
$cutoffYear   = $nowYear - 5;
$defaultFrom  = sprintf('%d-01-01', $nowYear - 4);
$defaultTo    = sprintf('%d-12-31', $nowYear);

$dateFrom     = $_GET['date_from'] ?? $defaultFrom;
$dateTo       = $_GET['date_to']   ?? $defaultTo;
$fltProgram   = (int)($_GET['program_id'] ?? 0);
$snapView     = $_GET['snap_view'] ?? 'compact';
$yearGrouping = $_GET['year_grouping'] ?? 'individual';
$vsLimit      = (int)($_GET['vs_limit'] ?? 15);

if (!in_array($snapView, ['compact','detailed'], true)) $snapView='compact';
if (!in_array($yearGrouping, ['individual','ranges','all_archived'], true)) $yearGrouping='individual';
if (!in_array($vsLimit, [15,30,45], true)) $vsLimit = 15;

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) $dateFrom = $defaultFrom;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo))   $dateTo   = $defaultTo;
if ($dateTo < $dateFrom) { $tmp=$dateFrom; $dateFrom=$dateTo; $dateTo=$tmp; }

$yearFrom = (int)date('Y', strtotime($dateFrom));
$yearTo   = (int)date('Y', strtotime($dateTo));

/* ---------- WHERE ---------- */
$where  = ["r.`departmentID` = ?"];
$types  = "i";
$params = [$coordDeptId];
if ($fltProgram) { $where[] = "r.`programID` = ?"; $types.="i"; $params[] = $fltProgram; }
$whereSql = implode(' AND ', $where);

/* ---------- DATA ---------- */
/* A) Abstract Views */
$hasViews = table_exists($conn, 'tbl_abstractViews');
$topViews = [];
if ($hasViews) {
  $sql = "
    SELECT r.researchTitle, r.view_count AS views
    FROM tbl_research r
    WHERE r.departmentID = ?
      ".($fltProgram ? "AND r.programID = ? " : "")."
      AND r.researchYear BETWEEN ? AND ?
      AND r.view_count > 0
    ORDER BY r.view_count DESC, r.researchTitle ASC
    LIMIT ?";
  $t = 'i' . ($fltProgram?'i':'') . 'iii';
  $bind = [$coordDeptId];
  if ($fltProgram) $bind[] = $fltProgram;
  $bind[] = $yearFrom;
  $bind[] = $yearTo;
  $bind[] = $vsLimit;
  $stmt=$conn->prepare($sql);
  bind_params_ref($stmt, $t, $bind);
  $stmt->execute();
  $topViews = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
  $stmt->close();
}

/* B) Snapshot */
$snapCompact   = [];
$snapDetailed  = [];
$snapDetailedRaw = [];

if ($snapView === 'compact') {
  $sql = "
    SELECT
      p.programName,
      SUM(CASE WHEN r.researchStatus='Publish'   THEN 1 ELSE 0 END) AS published,
      SUM(CASE WHEN r.researchStatus='Unpublish' THEN 1 ELSE 0 END) AS unpublished,
      COUNT(*) AS total
    FROM tbl_research r
    JOIN tbl_programs p ON p.programID = r.programID
    WHERE $whereSql
      AND r.researchYear BETWEEN ? AND ?
    GROUP BY p.programName
    ORDER BY total DESC, p.programName ASC";
  $t = $types . 'ii';
  $bind = array_merge($params, [$yearFrom, $yearTo]);
  $st = $conn->prepare($sql);
  bind_params_ref($st, $t, $bind);
  $st->execute();
  $snapCompact = $st->get_result()->fetch_all(MYSQLI_ASSOC);
  $st->close();

} else {
  $sql = "
    SELECT p.programName, r.researchYear, r.researchStatus, COUNT(*) AS total
    FROM tbl_research r
    JOIN tbl_programs p ON p.programID = r.programID
    WHERE $whereSql
      AND r.researchYear BETWEEN ? AND ?
    GROUP BY p.programName, r.researchYear, r.researchStatus
    ORDER BY p.programName, r.researchYear DESC";
  $t = $types . 'ii';
  $bind = array_merge($params, [$yearFrom, $yearTo]);
  $st = $conn->prepare($sql);
  bind_params_ref($st, $t, $bind);
  $st->execute();
  $snapDetailedRaw = $st->get_result()->fetch_all(MYSQLI_ASSOC);
  $st->close();

  $rows = [];
  foreach ($snapDetailedRaw as $r) {
    $pname = $r['programName'];
    $yr    = (int)$r['researchYear'];
    $stat  = (strcasecmp($r['researchStatus'],'Publish')===0) ? 'Published' : 'Unpublished';

    if ($yearGrouping === 'all_archived') {
      $yearKey = ($yr <= $cutoffYear) ? "Archived (≤ {$cutoffYear})" : (string)$yr;
    } elseif ($yearGrouping === 'ranges') {
      $rangeStart = floor($yr / 3) * 3;
      $rangeEnd   = $rangeStart + 2;
      $yearKey = "{$rangeStart}-{$rangeEnd}";
      if ($rangeEnd <= $cutoffYear) $yearKey = "Archived {$yearKey}";
    } else {
      $yearKey = ($yr <= $cutoffYear) ? "Archived {$yr}" : (string)$yr;
    }

    $k = $pname.'|'.$yearKey;
    if (!isset($rows[$k])) {
      $rows[$k] = [
        'program'    => $pname,
        'yearLabel'  => $yearKey,
        'Published'  => 0,
        'Unpublished'=> 0,
        'sortYear'   => $yr
      ];
    }
    $rows[$k][$stat] += (int)$r['total'];
  }

  $snapDetailed = array_values($rows);
  usort($snapDetailed, function($a,$b){
    $c = strcasecmp($a['program'],$b['program']);
    if ($c !== 0) return $c;
    return $b['sortYear'] <=> $a['sortYear'];
  });
}

/* C) Inventory */
$conn->query("SET SESSION group_concat_max_len = 8192");
$sql = "
  SELECT r.researchTitle,
         GROUP_CONCAT(DISTINCT a.researchAuthorName ORDER BY a.researchAuthorID SEPARATOR ', ') AS authors,
         p.programName, r.researchYear, r.adviserName, r.researchStatus, r.researchCreatedAt
  FROM tbl_research r
  JOIN tbl_programs p            ON p.programID = r.programID
  LEFT JOIN tbl_researchAuthor a ON a.researchID = r.researchID
  WHERE $whereSql
    AND r.researchCreatedAt BETWEEN ? AND ?
  GROUP BY r.researchID, r.researchTitle, p.programName, r.researchYear, r.adviserName, r.researchStatus, r.researchCreatedAt
  ORDER BY r.researchCreatedAt DESC, r.researchTitle ASC
  LIMIT 500";
$t = $types . 'ss';
$bind = array_merge($params, [$dateFrom.' 00:00:00', $dateTo.' 23:59:59']);
$st=$conn->prepare($sql);
bind_params_ref($st, $t, $bind);
$st->execute();
$inventory=$st->get_result()->fetch_all(MYSQLI_ASSOC);
$st->close();

/* ---------- Labels ---------- */
$deptName = '(Your Department)';
$dn = $conn->prepare("SELECT departmentName FROM tbl_departments WHERE departmentID=?");
$dn->bind_param('i', $coordDeptId);
$dn->execute();
if ($r=$dn->get_result()->fetch_assoc()) $deptName=$r['departmentName'] ?? $deptName;
$dn->close();

/* ---------- PDF class ---------- */
class ReportPDF extends Fpdi {
  public $tplId = null;

  public $contentTopYFirst = 36;   // content starts right below the letterhead
  public $contentTopYNext  = 16;

  public $left = 12;
  public $right = 12;

  public $maskTemplateSigArea = true;
  public $maskSigHeight = 60;

  public $pgOri = 'P';
  public $pgW   = 210;
  public $pgH   = 297;

  public function setDefaultPageFormat(string $ori, float $w, float $h) : void {
    $this->pgOri = $ori; $this->pgW = $w; $this->pgH = $h;
    $this->DefOrientation = $ori;
    $this->DefPageSize    = [$w, $h];
  }

  private function topY(): float {
    return ($this->PageNo() === 1) ? $this->contentTopYFirst : $this->contentTopYNext;
  }

  function Header() {
    if ($this->PageNo() === 1 && $this->tplId) {
      $this->useTemplate($this->tplId);
      if ($this->maskTemplateSigArea) {
        $x = $this->left;
        $w = $this->GetPageWidth() - $this->left - $this->right;
        $h = $this->maskSigHeight;
        $y = $this->GetPageHeight() - max(15, $this->bMargin) - $h;
        if ($y < $this->contentTopYFirst) $y = $this->contentTopYFirst;
        $this->SetFillColor(255,255,255);
        $this->Rect($x, $y, $w, $h, 'F');
      }
    }
    $this->SetY($this->topY());
  }

  function Footer() {
    $this->SetY(-12);
    $this->SetFont('Arial','',8);
    $this->SetTextColor(90,90,90);
    $this->Cell(0,6,pdfs('Page '.$this->PageNo()),0,0,'R');
  }

  function maybeBreak($neededHeight=10){
    if ($this->GetY() + $neededHeight > ($this->GetPageHeight() - $this->bMargin)) {
      parent::AddPage($this->pgOri, [$this->pgW, $this->pgH]);
      $this->SetY($this->topY());
    }
  }

  function sectionTitle($txt){
    // keep the title together with the table header and first row
    $this->maybeBreak(26);
    $this->SetFont('Arial','B',12);
    $this->SetTextColor(20,20,20);
    $this->SetX($this->left);
    $this->Cell(0,7,pdfs($txt),0,1,'L');
    $this->SetDrawColor(180,180,180);
    $this->Line($this->left, $this->GetY(), $this->GetPageWidth()-$this->right, $this->GetY());
    $this->Ln(3);
  }

  function tableHeader(array $labels, array $widths){
    $this->SetFont('Arial','B',9);
    $this->SetFillColor(240,243,248);
    $this->SetDrawColor(210,210,210);
    $this->SetTextColor(40,40,40);
    $this->maybeBreak(8);
    $this->SetX($this->left);
    foreach ($labels as $i=>$l) {
      $w = $widths[$i] ?? 20;
      $this->Cell($w,6.5,pdfs($l),1,0,'L',true);
    }
    $this->Ln();
  }

  function nbLines($w,$txt){
    $cw = &$this->CurrentFont['cw'];
    $wmax = ($w-2*$this->cMargin)*1000/$this->FontSize;
    $s = str_replace("\r",'', pdfs((string)$txt));
    $nb = strlen($s); $sep=-1; $i=0; $j=0; $l=0; $nl=1;
    while ($i<$nb){
      $c=$s[$i];
      if($c=="\n"){ $i++; $sep=-1; $j=$i; $l=0; $nl++; continue; }
      if($c==' ') $sep=$i;
      $l += $cw[$c] ?? 600;
      if ($l>$wmax){ if($sep==-1){ if($i==$j) $i++; } else $i=$sep+1; $sep=-1; $j=$i; $l=0; $nl++; }
      else $i++;
    }
    return $nl;
  }
  function rowWrap(array $vals, array $w, array $align=[]){
    $lineH = 4.8;
    $nb=0; foreach($vals as $i=>$v) $nb=max($nb,$this->nbLines($w[$i],$v));
    $rowH = $lineH*$nb;
    $this->maybeBreak($rowH+1);
    $this->SetX($this->left);
    $this->SetFont('Arial','',9);
    $this->SetDrawColor(220,220,220);
    foreach($vals as $i=>$v){
      $a=$align[$i]??'L'; $ww=$w[$i];
      $x=$this->GetX(); $y=$this->GetY();
      $this->Rect($x,$y,$ww,$rowH);
      $this->MultiCell($ww,$lineH,pdfs((string)$v),0,$a);
      $this->SetXY($x+$ww,$y);
    }
    $this->Ln($rowH);
  }

  function drawSignatureBlockBelowLine($preparedBy, $preparedTitle, $approvedBy, $approvedTitle, $directorBy = '', $directorTitle = '') {
    $headingH = 6;
    $gapHeadToLine = 6;
    $linePad = 10;
    $lineToNameGap = 3;
    $nameH = 5;
    $titleGap = 1;
    $titleH = 5;

    // Optional third, centered row for the Research Director — a
    // cosmetic settings-only signatory (not a login account). Only
    // drawn when a director name has actually been configured.
    $hasDirector = trim((string)$directorBy) !== '';
    $dirRowGap   = 8; // space between the two-column row and this one

    $bottomMargin = max(15, $this->bMargin);

    $usableW = $this->GetPageWidth() - $this->left - $this->right;
    $colW    = $usableW / 2.0;
    $sigW    = $colW - $linePad;

    $blockH = $headingH + $gapHeadToLine + $lineToNameGap + $nameH + $titleGap + $titleH + 1.0;
    if ($hasDirector) {
      $blockH += $dirRowGap + $headingH + $gapHeadToLine + $lineToNameGap + $nameH + $titleGap + $titleH;
    }
    $pageH  = $this->GetPageHeight();

    $currentY       = $this->GetY();
    $minGapAboveSig = 12;
    $maxTopY        = $pageH - $bottomMargin - $blockH;

    if ($currentY + $minGapAboveSig <= $maxTopY) {
      $startY = $currentY + $minGapAboveSig;
    } else {
      parent::AddPage($this->pgOri, [$this->pgW, $this->pgH]);
      $pageH        = $this->GetPageHeight();
      $bottomMargin = max(15, $this->bMargin);
      $maxTopY      = $pageH - $bottomMargin - $blockH;
      $startY       = min($this->topY(), $maxTopY);
    }

    $xL = $this->left;
    $xR = $this->left + $colW;

    $this->SetY($startY);
    $this->SetX($this->left);
    $this->SetFont('Arial','B',9);
    $this->Cell($colW, $headingH, pdfs('Prepared by:'), 0, 0, 'L');
    $this->Cell($colW, $headingH, pdfs('Approved by:'), 0, 1, 'L');

    $this->SetDrawColor(120,120,120);
    $yLine = $startY + $headingH + $gapHeadToLine;
    $this->Line($xL, $yLine, $xL + $sigW, $yLine);
    $this->Line($xR, $yLine, $xR + $sigW, $yLine);

    $this->SetFont('Arial','',9);
    $yName = $yLine + $lineToNameGap;
    $this->SetXY($xL, $yName);
    $this->Cell($colW, $nameH, pdfs($preparedBy ?: '________________'), 0, 0, 'L');
    $this->SetXY($xR, $yName);
    $this->Cell($colW, $nameH, pdfs($approvedBy ?: '________________'), 0, 1, 'L');

    $yTitle = $yName + $nameH + $titleGap;
    $this->SetFont('Arial','I',8);
    $this->SetXY($xL, $yTitle);
    $this->Cell($colW, $titleH, pdfs($preparedTitle), 0, 0, 'L');
    $this->SetXY($xR, $yTitle);
    $this->Cell($colW, $titleH, pdfs($approvedTitle), 0, 1, 'L');

    // Third, centered signature line for the Research Director.
    if ($hasDirector) {
      $dirColW = $colW; // same width as one column, centered on the page
      $xD = $this->left + ($usableW - $dirColW) / 2.0;
      $dirSigW = $dirColW - $linePad;

      $yHead2 = $yTitle + $titleH + $dirRowGap;
      $this->SetFont('Arial','B',9);
      $this->SetXY($xD, $yHead2);
      $this->Cell($dirColW, $headingH, pdfs('Noted by:'), 0, 1, 'C');

      $yLine2 = $yHead2 + $headingH + $gapHeadToLine;
      $this->SetDrawColor(120,120,120);
      $this->Line($xD + ($dirColW - $dirSigW) / 2.0, $yLine2, $xD + ($dirColW - $dirSigW) / 2.0 + $dirSigW, $yLine2);

      $yName2 = $yLine2 + $lineToNameGap;
      $this->SetFont('Arial','',9);
      $this->SetXY($xD, $yName2);
      $this->Cell($dirColW, $nameH, pdfs($directorBy ?: '________________'), 0, 1, 'C');

      $yTitle2 = $yName2 + $nameH + $titleGap;
      $this->SetFont('Arial','I',8);
      $this->SetXY($xD, $yTitle2);
      $this->Cell($dirColW, $titleH, pdfs($directorTitle ?: 'Research Director'), 0, 1, 'C');
    }
  }
}

/* ---------- Template ---------- */
if (is_file(__DIR__ . '/../backend/includes/settings.php')) { require_once __DIR__ . '/../backend/includes/settings.php'; }
$templatesDir = (function_exists('get_setting') && isset($conn)) ? rtrim(get_setting($conn, 'templates_dir', 'templates/'), '/') . '/' : 'templates/';
$templatePath = __DIR__ . '/../backend/' . $templatesDir . 'DIGITAL-REPOSITORY-REPORT-TEMP.pdf';
if (!is_file($templatePath)) { die("Template PDF not found:\n- {$templatePath}"); }

$pdf = new ReportPDF('P','mm','A4');
$pdf->SetMargins(12, 12, 12);
$pdf->SetAutoPageBreak(true, 15);

$tplSize = ['width'=>210, 'height'=>297, 'orientation'=>'P'];
try {
  $pdf->setSourceFile($templatePath);
  $tplId = $pdf->importPage(1);
  $sz    = $pdf->getTemplateSize($tplId);
  $tplSize = ['width'=>$sz['width'], 'height'=>$sz['height'], 'orientation'=>$sz['orientation']];
  $pdf->tplId = $tplId;
  $pdf->setDefaultPageFormat($tplSize['orientation'], $tplSize['width'], $tplSize['height']);
} catch (CrossReferenceException|PdfReaderException $e) {
  die("Failed to read template: ".$e->getMessage());
} catch (Throwable $e) {
  die("Failed to load template: ".$e->getMessage());
}

$pdf->AddPage($tplSize['orientation'], [$tplSize['width'], $tplSize['height']]);

$pdf->SetTitle('Generate Reports');
$pdf->SetAuthor('CCT Repository');
$pdf->SetFont('Arial','',8);
$pdf->SetTextColor(110,110,110);
$pdf->SetX($pdf->left);
$pdf->Cell(0,4,pdfs('Generated: '.date('Y-m-d H:i')),0,1,'L');
$pdf->Ln(1);

/* ---------- Sections ---------- */
// Section order: Research Uploads (latest first) -> Abstract View Statistics -> Repository Overview
// Inventory (UPDATED: Adviser instead of Added)
$pdf->sectionTitle('Research Uploads (latest first)');
// Title, Authors, Program, Year, Adviser, Status  (= 191, full width)
$invW = [56, 42, 34, 11, 28, 20];
$pdf->tableHeader(['Title','Authors','Program','Year','Adviser','Status'], $invW);
if ($inventory) {
  foreach ($inventory as $r) {
    $status = (strcasecmp($r['researchStatus'],'Publish')===0) ? 'Published' : 'Unpublished';
    $pdf->rowWrap(
      [
        $r['researchTitle'],
        $r['authors'] ?? '',
        $r['programName'],
        (int)$r['researchYear'],
        $r['adviserName'] ?? '',
        $status
      ],
      $invW,
      ['L','L','L','C','L','C']
    );
  }
} else {
  $pdf->SetFont('Arial','I',9);
  $pdf->Cell(0,6,pdfs('No abstracts found.'),0,1,'L');
}
$pdf->Ln(4);

// Abstract Views
$pdf->sectionTitle('Abstract View Statistics');
$viewsW = [160, 31]; // = 191
$pdf->tableHeader(['Title','Views'], $viewsW);
if ($hasViews && $topViews) {
  foreach ($topViews as $r) {
    $pdf->rowWrap([$r['researchTitle'], (int)$r['views']], $viewsW, ['L','C']);
  }
} else {
  $pdf->SetFont('Arial','I',9);
  $pdf->Cell(0,6,pdfs('No abstract views for the selected period or table missing.'),0,1,'L');
}
$pdf->Ln(4);


// Snapshot
if ($snapView === 'compact') {
  // ✅ ONLY CHANGE IS THIS TITLE:
  $pdf->sectionTitle('Repository Overview - Program Summary (Compact)');
  $snapW = [107, 28, 28, 28]; // = 191
  $pdf->tableHeader(['Program','Published','Unpublished','Total'], $snapW);
  if ($snapCompact) {
    foreach ($snapCompact as $r) {
      $pdf->rowWrap(
        [$r['programName'], (int)$r['published'], (int)$r['unpublished'], (int)$r['total']],
        $snapW,
        ['L','C','C','C']
      );
    }
  } else {
    $pdf->SetFont('Arial','I',9);
    $pdf->Cell(0,6,pdfs('No snapshot data available.'),0,1,'L');
  }
} else {
  $pdf->sectionTitle('Repository Overview - Program × Year (Detailed)');
  $snapDetW = [91, 40, 20, 20, 20]; // = 191
  $pdf->tableHeader(['Program','Year / Period','Published','Unpublished','Total'], $snapDetW);
  if ($snapDetailed) {
    foreach ($snapDetailed as $r) {
      $tot = (int)$r['Published'] + (int)$r['Unpublished'];
      $pdf->rowWrap(
        [$r['program'], $r['yearLabel'], (int)$r['Published'], (int)$r['Unpublished'], $tot],
        $snapDetW,
        ['L','C','C','C','C']
      );
    }
  } else {
    $pdf->SetFont('Arial','I',9);
    $pdf->Cell(0,6,pdfs('No snapshot data available.'),0,1,'L');
  }
}
$pdf->Ln(4);


// Research Director signatory (cosmetic only, configured under System
// Settings — not a login account). Blank name omits the third line.
$directorBy    = (function_exists('get_setting') && isset($conn)) ? get_setting($conn, 'director_name', '') : '';
$directorTitle = (function_exists('get_setting') && isset($conn)) ? get_setting($conn, 'director_title', 'Research Director') : 'Research Director';

$pdf->drawSignatureBlockBelowLine($preparedBy, $preparedTitle, $approvedBy, $approvedTitle, $directorBy, $directorTitle);

if (ob_get_length()) ob_end_clean();
header('Content-Type: application/pdf');
$filename = 'generate_reports_'.date('Ymd_His').'.pdf';
$pdf->Output('I',$filename);
exit;
