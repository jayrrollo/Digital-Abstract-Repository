<?php
require_once __DIR__ . '/../backend/includes/app_bootstrap.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

$token = $_GET['token'] ?? '';

if ($token === '') {
    $_SESSION['flash'] = ['type' => 'danger', 'msg' => 'No verification token provided.'];
    header('Location: login.php');
    exit;
}

$stmt = $conn->prepare("SELECT userID, userStatus, verificationExpires FROM tbl_users WHERE verificationToken = ? LIMIT 1");
$stmt->bind_param('s', $token);
$stmt->execute();
$res = $stmt->get_result();
$user = $res->fetch_assoc();
$stmt->close();

if (!$user) {
    $_SESSION['flash'] = ['type' => 'danger', 'msg' => 'Invalid or expired verification link. Your account may already be activated.'];
    header('Location: login.php');
    exit;
}

if (strcasecmp($user['userStatus'], 'Active') === 0) {
    $_SESSION['flash'] = ['type' => 'info', 'msg' => 'Your account is already verified. Please sign in.'];
    header('Location: login.php');
    exit;
}

// Check if verification link has expired
if ($user['verificationExpires'] !== null && strtotime($user['verificationExpires']) < time()) {
    $_SESSION['flash'] = [
        'type' => 'warning',
        'msg' => 'Your verification link has expired. Please request a new verification email.'
    ];
    header('Location: resend-verification.php');
    exit;
}

$update = $conn->prepare("UPDATE tbl_users SET userStatus = 'Active', verificationToken = NULL, verificationExpires = NULL, verificationResendCount = 0, verificationLastSentAt = NULL WHERE userID = ?");
$update->bind_param('i', $user['userID']);

if ($update->execute()) {
    require_once __DIR__ . '/../backend/includes/change_notifier.php';
    if (function_exists('record_change')) {
        record_change($conn, 'user', (int)$user['userID'], 'VERIFY', (int)$user['userID'], null, 'Email verified, account activated');
    }
    $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Email verified successfully! Your account is now active. Please sign in.'];
} else {
    $_SESSION['flash'] = ['type' => 'danger', 'msg' => 'An error occurred while verifying your email. Please try again.'];
}
$update->close();

header('Location: login.php');
exit;
