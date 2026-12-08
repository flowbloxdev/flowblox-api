<?php
require_once __DIR__ . '/_private/phpmailer/src/Exception.php';
require_once __DIR__ . '/_private/phpmailer/src/PHPMailer.php';
require_once __DIR__ . '/_private/phpmailer/src/SMTP.php';
require_once __DIR__ . '/helpers/private_config.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

function sendEmail($email, $subject, $body)
{
    $settings = fb_privateConfig('services')['smtp'] ?? [];
    foreach (['host', 'port', 'encryption', 'username', 'password', 'from_address'] as $key) {
        $override = getenv('FLOWBLOX_SMTP_' . strtoupper($key));
        if ($override !== false) {
            $settings[$key] = $override;
        }
    }
    if (empty($settings['host']) || empty($settings['username']) || empty($settings['password']) || empty($settings['from_address'])) {
        error_log('FlowBlox mail delivery unavailable: private SMTP configuration is incomplete.');
        return false;
    }
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host = $settings['host'];
        $mail->SMTPAuth = true;
        $mail->Username = $settings['username'];
        $mail->Password = $settings['password'];
        $mail->SMTPSecure = $settings['encryption'] ?? PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = (int) ($settings['port'] ?? 587);
        // Keep PHPMailer's verified TLS defaults; never disable certificate checks.
        $mail->setFrom($settings['from_address'], 'FlowBlox Support');
        $mail->addAddress($email);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $body;
        $mail->send();
        return true;
    } catch (Exception $e) {
        error_log('FlowBlox mail delivery failed. Check the private SMTP settings and server TLS trust store.');
        return false;
    }
}
