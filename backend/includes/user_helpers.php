<?php
// includes/user_helpers.php

if (!function_exists('resolve_display_name')) {
  function resolve_display_name(mysqli $conn, string $username): string {
    static $present = null;
    if ($present === null) {
      $present = [];
      $res = $conn->query("
        SELECT COLUMN_NAME
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'tbl_users'
      ");
      if ($res) {
        while ($r = $res->fetch_assoc()) {
          $present[strtolower($r['COLUMN_NAME'])] = $r['COLUMN_NAME'];
        }
        $res->close();
      }
    }

    $firstCandidates = ['firstname','first_name','fname','userfirstname','user_firstname','givenname','given_name','first'];
    $lastCandidates  = ['lastname','last_name','lname','userlastname','user_lastname','surname','familyname','family_name','last'];
    $fullCandidates  = ['fullname','full_name','displayname','display_name','name','userfullname','user_fullname'];

    $firstCol = $lastCol = $fullCol = null;
    foreach ($firstCandidates as $c) { if (isset($present[$c])) { $firstCol = $present[$c]; break; } }
    foreach ($lastCandidates  as $c) { if (isset($present[$c])) { $lastCol  = $present[$c]; break; } }
    foreach ($fullCandidates  as $c) { if (isset($present[$c])) { $fullCol  = $present[$c]; break; } }

    $selectCols = ['userName'];
    if ($firstCol) $selectCols[] = "`$firstCol`";
    if ($lastCol)  $selectCols[] = "`$lastCol`";
    if ($fullCol)  $selectCols[] = "`$fullCol`";
    $select = implode(',', $selectCols);

    $stmt = $conn->prepare("SELECT $select FROM tbl_users WHERE userName = ? LIMIT 1");
    if (!$stmt) return $username;

    $stmt->bind_param('s', $username);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: [];
    $stmt->close();

    $first = ($firstCol && isset($row[$firstCol])) ? trim((string)$row[$firstCol]) : '';
    $last  = ($lastCol  && isset($row[$lastCol]))  ? trim((string)$row[$lastCol])  : '';
    $full  = ($fullCol  && isset($row[$fullCol]))  ? trim((string)$row[$fullCol])  : '';

    if ($first !== '' || $last !== '') return trim($first . ' ' . $last);
    if ($full !== '') return $full;

    return $row['userName'] ?? $username;
  }
}

if (!function_exists('resolve_department_name')) {
  function resolve_department_name(mysqli $conn, int $department_id): string {
    if ($department_id <= 0) return 'Department';

    $department_name = 'Department';
    $d = $conn->prepare("SELECT departmentName FROM tbl_departments WHERE departmentID = ? LIMIT 1");
    if ($d) {
      $d->bind_param('i', $department_id);
      $d->execute();
      if ($dr = $d->get_result()) {
        if ($row = $dr->fetch_assoc()) $department_name = (string)($row['departmentName'] ?? 'Department');
      }
      $d->close();
    }
    return $department_name;
  }
}
