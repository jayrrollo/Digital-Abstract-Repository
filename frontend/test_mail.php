<?php
require_once __DIR__ . '/../backend/libs/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/../backend/libs/PHPMailer/SMTP.php';
require_once __DIR__ . '/../backend/libs/PHPMailer/Exception.php';

$env = parse_ini_file(__DIR__ . '/../backend/.env');

$mail = new PHPMailer\PHPMailer\PHPMailer(true);

try {
    $mail->SMTPDebug = 2; // Detailed debug output
    $mail->isSMTP();
    $mail->Host       = $env['SMTP_HOST'];
    $mail->SMTPAuth   = true;
    $mail->Username   = $env['SMTP_USER'];
    $mail->Password   = $env['SMTP_PASS'];
    $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port       = $env['SMTP_PORT'];

    $mail->setFrom($env['SMTP_FROM_EMAIL'], $env['SMTP_FROM_NAME']);
    $mail->addAddress('test@citycollegeoftagaytay.edu.ph', 'Test User');

    $mail->isHTML(true);
    $mail->Subject = 'Test Email';
    $mail->Body    = 'This is a test email.';

    $mail->send();
    echo "Message has been sent successfully\n";
} catch (Exception $e) {
    echo "Message could not be sent. Mailer Error: {$mail->ErrorInfo}\n";
}
?>
