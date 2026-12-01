<?php
/**
 * includes/privacy.php
 *
 * Data Privacy Act of 2012 (Republic Act No. 10173) helpers.
 *
 * - Holds the current Privacy Notice version (bump it whenever the notice
 *   text in privacy_notice_content.php changes materially).
 * - Reads the Data Protection Officer (DPO) contact details from .env so
 *   they can be changed without touching code:
 *       DPO_NAME   = "Juan Dela Cruz"
 *       DPO_EMAIL  = "dpo@citycollegeoftagaytay.edu.ph"
 *       DPO_OFFICE = "Office of the Data Protection Officer, City College of Tagaytay"
 * - Records proof of consent (who, when, which notice version, from which
 *   IP address, and how) on tbl_users, as required by Sec. 3(b) and
 *   Sec. 12(a) of RA 10173 and the accountability principle (Sec. 21).
 */

if (!defined('PRIVACY_NOTICE_VERSION')) {
    define('PRIVACY_NOTICE_VERSION', '1.0');
    define('PRIVACY_NOTICE_EFFECTIVE', 'November 19, 2026');
}

if (!defined('PRIVACY_CONSENT_SELF')) {
    define('PRIVACY_CONSENT_SELF',  'Self sign-up');
    define('PRIVACY_CONSENT_ADMIN', 'Attested by Research Head');
}

/** DPO contact details (from .env, with safe fallbacks). */
function privacy_dpo_contact(): array
{
    static $dpo = null;
    if ($dpo !== null) return $dpo;

    $env = @parse_ini_file(dirname(__DIR__) . '/.env') ?: [];
    $dpo = [
        'name'   => trim($env['DPO_NAME']   ?? '') ?: 'Data Protection Officer',
        'email'  => trim($env['DPO_EMAIL']  ?? '') ?: 'dpo@citycollegeoftagaytay.edu.ph',
        'office' => trim($env['DPO_OFFICE'] ?? '') ?: 'City College of Tagaytay, Tagaytay City, Cavite',
    ];
    return $dpo;
}

/** Best-effort client IP (REMOTE_ADDR only; proxy headers are spoofable). */
function privacy_client_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : 'unknown';
}

/**
 * Store proof of consent for a user. Returns true on success.
 * $method is PRIVACY_CONSENT_SELF or PRIVACY_CONSENT_ADMIN.
 */
function privacy_record_consent(mysqli $conn, int $userId, string $method): bool
{
    if ($userId <= 0) return false;

    $version = PRIVACY_NOTICE_VERSION;
    $ip      = privacy_client_ip();

    $stmt = $conn->prepare("
        UPDATE tbl_users
           SET privacyConsentAt      = NOW(),
               privacyConsentVersion = ?,
               privacyConsentIP      = ?,
               privacyConsentMethod  = ?
         WHERE userID = ?
    ");
    if (!$stmt) {
        error_log('privacy_record_consent prepare failed: ' . $conn->error);
        return false;
    }
    $stmt->bind_param('sssi', $version, $ip, $method, $userId);
    $ok = $stmt->execute();
    if (!$ok) error_log('privacy_record_consent failed: ' . $stmt->error);
    $stmt->close();
    return $ok;
}
