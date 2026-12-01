<?php
// db_connect.php

// Load variables from .env file
$env = parse_ini_file(__DIR__ . '/.env');

$servername = $env['DB_HOST'];
$db_port = $env['DB_PORT'];
$db_username = $env['DB_USERNAME'];
$db_password = $env['DB_PASSWORD'];
$db_name = $env['DB_NAME'];

$conn = new mysqli($servername, $db_username, $db_password, $db_name, $db_port);
if ($conn->connect_error) {
    error_log("DB connection failed: " . $conn->connect_error);
    die("A database connection error occurred. Please contact the administrator.");
}

// Keep PHP and MySQL on the same clock (Asia/Manila) for every request,
// so NOW()/date() timestamps written by any page are directly comparable.
date_default_timezone_set('Asia/Manila');
$conn->query("SET time_zone = '+08:00'");

// Ensure verificationToken column exists for student signup
$colCheck = $conn->query("SHOW COLUMNS FROM tbl_users LIKE 'verificationToken'");
if ($colCheck && $colCheck->num_rows === 0) {
    $conn->query("ALTER TABLE tbl_users ADD COLUMN verificationToken VARCHAR(255) NULL");
}

// Ensure verificationExpires column exists for time-limited verification
$verExpCheck = $conn->query("SHOW COLUMNS FROM tbl_users LIKE 'verificationExpires'");
if ($verExpCheck && $verExpCheck->num_rows === 0) {
    $conn->query("ALTER TABLE tbl_users ADD COLUMN verificationExpires DATETIME NULL");
}

// Ensure verificationResendCount column exists for rate-limiting resends
$verResendCheck = $conn->query("SHOW COLUMNS FROM tbl_users LIKE 'verificationResendCount'");
if ($verResendCheck && $verResendCheck->num_rows === 0) {
    $conn->query("ALTER TABLE tbl_users ADD COLUMN verificationResendCount INT NOT NULL DEFAULT 0");
}

// Ensure verificationLastSentAt column exists
$verLastSentCheck = $conn->query("SHOW COLUMNS FROM tbl_users LIKE 'verificationLastSentAt'");
if ($verLastSentCheck && $verLastSentCheck->num_rows === 0) {
    $conn->query("ALTER TABLE tbl_users ADD COLUMN verificationLastSentAt DATETIME NULL");
}

// Ensure passwordResetToken column exists for forgot-password flow
$resetColCheck = $conn->query("SHOW COLUMNS FROM tbl_users LIKE 'passwordResetToken'");
if ($resetColCheck && $resetColCheck->num_rows === 0) {
    $conn->query("ALTER TABLE tbl_users ADD COLUMN passwordResetToken VARCHAR(255) NULL");
}

// Ensure passwordResetExpires column exists for forgot-password flow
$expiresColCheck = $conn->query("SHOW COLUMNS FROM tbl_users LIKE 'passwordResetExpires'");
if ($expiresColCheck && $expiresColCheck->num_rows === 0) {
    $conn->query("ALTER TABLE tbl_users ADD COLUMN passwordResetExpires DATETIME NULL");
}

// Data Privacy Act of 2012 (RA 10173): proof-of-consent columns.
// Records when a user consented, to which Privacy Notice version, from which
// IP address, and how (self sign-up or attested by the Research Head).
$privacyCols = [
    'privacyConsentAt'      => "DATETIME NULL",
    'privacyConsentVersion' => "VARCHAR(20) NULL",
    'privacyConsentIP'      => "VARCHAR(45) NULL",
    'privacyConsentMethod'  => "VARCHAR(40) NULL",
];
$existingPrivacyCols = [];
if ($pc = $conn->query("SHOW COLUMNS FROM tbl_users LIKE 'privacyConsent%'")) {
    while ($pcRow = $pc->fetch_assoc()) { $existingPrivacyCols[$pcRow['Field']] = true; }
    $pc->free();
    foreach ($privacyCols as $pcName => $pcDef) {
        if (!isset($existingPrivacyCols[$pcName])) {
            $conn->query("ALTER TABLE tbl_users ADD COLUMN `{$pcName}` {$pcDef}");
        }
    }
}
unset($privacyCols, $existingPrivacyCols, $pc, $pcRow, $pcName, $pcDef);

// Ensure tbl_changenotifications table exists for real-time reactivity
$conn->query("
  CREATE TABLE IF NOT EXISTS tbl_changenotifications (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    entity_type VARCHAR(30) NOT NULL,
    entity_id INT DEFAULT NULL,
    action VARCHAR(30) NOT NULL,
    actor_id INT DEFAULT NULL,
    department_id INT DEFAULT NULL,
    metadata TEXT DEFAULT NULL,
    created_at TIMESTAMP(3) DEFAULT CURRENT_TIMESTAMP(3),
    INDEX idx_created (created_at),
    INDEX idx_entity (entity_type, entity_id),
    INDEX idx_dept (department_id, created_at)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Ensure researchUpdatedAt column exists for last-modified tracking
$updatedAtCheck = $conn->query("SHOW COLUMNS FROM tbl_research LIKE 'researchUpdatedAt'");
if ($updatedAtCheck && $updatedAtCheck->num_rows === 0) {
    $conn->query("ALTER TABLE tbl_research ADD COLUMN researchUpdatedAt TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP");
}

// Ensure tbl_settings table exists and seed defaults
$settingsTableCheck = $conn->query("SHOW TABLES LIKE 'tbl_settings'");
if ($settingsTableCheck && $settingsTableCheck->num_rows === 0) {
    $conn->query("CREATE TABLE IF NOT EXISTS tbl_settings (
        setting_id    INT AUTO_INCREMENT PRIMARY KEY,
        setting_key   VARCHAR(100) NOT NULL UNIQUE,
        setting_value TEXT,
        updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $defaults = [
        'abstracts_dir'    => 'uploads/abstracts/',
        'manuscripts_dir'  => 'uploads/manuscripts/',
        'profile_pics_dir' => 'uploads/profile_pics/',
        'backup_dir'       => 'db_backup_and_restore/',
        'templates_dir'    => 'templates/',
        'max_pdf_bytes'    => '52428800',
    ];
    foreach ($defaults as $key => $value) {
        $escaped = $conn->real_escape_string($value);
        $conn->query("INSERT IGNORE INTO tbl_settings (setting_key, setting_value) VALUES ('{$key}', '{$escaped}')");
    }
}
?>
