<?php
// includes/db_helpers.php

if (!function_exists('fetch_count')) {
  function fetch_count(mysqli $conn, string $sql, string $types = '', array $params = []) : int {
    $stmt = $conn->prepare($sql);
    if (!$stmt) return 0;

    if ($types !== '' && !empty($params)) {
      $stmt->bind_param($types, ...$params);
    }

    $stmt->execute();
    $stmt->bind_result($count);
    $stmt->fetch();
    $stmt->close();

    return (int)$count;
  }
}
