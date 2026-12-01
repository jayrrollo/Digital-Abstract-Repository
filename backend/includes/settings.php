<?php
// includes/settings.php
// Centralized settings registry with per-request caching.
// All directory paths should be relative to the frontend/ folder (web root) and include trailing slash.

if (!defined('SETTINGS_HELPER')) {
  define('SETTINGS_HELPER', 1);

  // Defaults used when tbl_settings doesn't have an entry yet
  function settings_defaults(): array {
    return [
      'abstracts_dir'    => 'uploads/abstracts/',
      'manuscripts_dir'  => 'uploads/manuscripts/',
      'profile_pics_dir' => 'uploads/profile_pics/',
      'backup_dir'       => 'db_backup_and_restore/',
      'templates_dir'    => 'templates/',
      'max_pdf_bytes'    => '52428800',
      // Research Director signatory line shown on generated PDF reports.
      // Cosmetic only — not a login account. Leave director_name blank
      // to omit the signature line entirely.
      'director_name'    => '',
      'director_title'   => 'Research Director',
    ];
  }

  function load_all_settings(mysqli $conn): array {
    static $cache = null;
    if ($cache !== null) return $cache;

    $cache = settings_defaults();
    $tableCheck = $conn->query("SHOW TABLES LIKE 'tbl_settings'");
    if (!$tableCheck || $tableCheck->num_rows === 0) return $cache;

    $rs = $conn->query("SELECT setting_key, setting_value FROM tbl_settings");
    if ($rs) {
      while ($row = $rs->fetch_assoc()) {
        $cache[$row['setting_key']] = $row['setting_value'];
      }
    }
    return $cache;
  }

  function get_setting(mysqli $conn, string $key, string $default = ''): string {
    $all = load_all_settings($conn);
    return $all[$key] ?? $default;
  }

  function get_abs_path(mysqli $conn, string $key, string $default = ''): string {
    $rel = get_setting($conn, $key, $default);
    if ($rel === '') return '';
    $root = dirname(__DIR__, 2) . '/frontend';
    return rtrim($root, '/\\') . '/' . ltrim($rel, '/\\');
  }

  function ensure_settings_table(mysqli $conn): void {
    $conn->query("
      CREATE TABLE IF NOT EXISTS tbl_settings (
        setting_id    INT AUTO_INCREMENT PRIMARY KEY,
        setting_key   VARCHAR(100) NOT NULL UNIQUE,
        setting_value TEXT,
        updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
  }

  function seed_default_settings(mysqli $conn): void {
    ensure_settings_table($conn);
    foreach (settings_defaults() as $key => $value) {
      $conn->query("INSERT IGNORE INTO tbl_settings (setting_key, setting_value) VALUES ('{$key}', '" . $conn->real_escape_string($value) . "')");
    }
  }

  function update_setting(mysqli $conn, string $key, string $value): bool {
    $key = $conn->real_escape_string($key);
    $value = $conn->real_escape_string($value);
    return $conn->query("INSERT INTO tbl_settings (setting_key, setting_value) VALUES ('{$key}', '{$value}') ON DUPLICATE KEY UPDATE setting_value = '{$value}'");
  }
}
