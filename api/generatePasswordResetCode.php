<?php
require_once 'db_connect.php';
require_once 'api_bootstrap.php';
require_once 'mailer.php';

header('Content-Type: application/json');

function generateResetCode() {
    return str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

// Nur POST-Methode zulassen
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method Not Allowed']);
    exit;
}

$data = fb_readJsonBody();

if (!$data) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON']);
    exit;
}

$emailOrUsername = $data['EmailOrUsername'] ?? '';
$captchaId = $data['CaptchaId'] ?? '';
$captchaCode = $data['CaptchaCode'] ?? '';

if (empty($emailOrUsername) || empty($captchaId) || empty($captchaCode)) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing required fields']);
    exit;
}

// Überprüfen des Captcha-Codes
$stmt = $conn->prepare("SELECT captcha_code FROM Captchas WHERE captcha_id = ? AND created_at > NOW() - INTERVAL 5 MINUTE");
$stmt->bind_param('s', $captchaId);
$stmt->execute();
$captcha = $stmt->get_result()->fetch_assoc();

if (!$captcha || $captcha['captcha_code'] !== $captchaCode) {
    http_response_code(400);
    echo json_encode(['error' => "Invalid or expired CAPTCHA"]);
    exit;
}

// Überprüfen, ob Benutzer mit E-Mail oder Benutzername existiert
$stmt = $conn->prepare("SELECT UserID, EMail FROM FbUsers WHERE UserName = ? OR EMail = ?");
$stmt->bind_param('ss', $emailOrUsername, $emailOrUsername);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();

if (!$user) {
    http_response_code(404);
    echo json_encode(['error' => 'User not found']);
    exit;
}

// A successful CAPTCHA can authorize only one reset request.
$consume = $conn->prepare('DELETE FROM Captchas WHERE captcha_id=? AND captcha_code=?');
$consume->bind_param('ss', $captchaId, $captchaCode);
$consume->execute();
if ($consume->affected_rows !== 1) {
    http_response_code(400);
    exit(json_encode(['error' => 'Invalid or expired CAPTCHA']));
}
$resetCode = generateResetCode();
$resetCodeHash = hash('sha256', $resetCode);
$stmt = $conn->prepare("UPDATE FbUsers SET PasswordResetCode = ?, PasswordResetExpiresAt=DATE_ADD(NOW(), INTERVAL 15 MINUTE), PasswordResetAttempts=0 WHERE UserID = ?");
$stmt->bind_param('si', $resetCodeHash, $user['UserID']);
$stmt->execute();

// E-Mail senden
$emailBody = "
	<!DOCTYPE html>
	<html>
	<head>
		<meta charset='UTF-8'>
		<title>Password reset</title>
	</head>
	<body style='margin:0; padding:0; font-family: Segoe UI, Arial, sans-serif; background-color:#f5f7fa;'>
		<table width='100%' cellpadding='0' cellspacing='0'>
			<tr>
				<td align='center' style='padding:30px 10px;'>
					<table width='600' cellpadding='0' cellspacing='0'
						   style='background:#ffffff; border-radius:6px; box-shadow:0 2px 6px rgba(0,0,0,0.05);'>

						<!-- Header -->
						<tr>
							<td style='padding:24px; border-bottom:1px solid #e5e7eb;'>
								<h1 style='margin:0; font-size:22px; color:#1f2937;'>FlowBlox</h1>
							</td>
						</tr>

						<!-- Content -->
						<tr>
							<td style='padding:24px; color:#374151; font-size:14px; line-height:1.6;'>
								<p style='margin-top:0;'>Hello,</p>

								<p>
									You have requested to reset your password for your FlowBlox account.
								</p>

								<p>
									Please use the following password reset code:
								</p>

								<p style='font-size:20px; font-weight:600; letter-spacing:1px;
										  background:#f3f4f6; padding:12px; text-align:center;
										  border-radius:4px; color:#111827;'>
									$resetCode
								</p>

								<p>
									Enter this code in the password reset dialog to continue.
								</p>

								<p>
									If you did not request a password reset, you can safely ignore this email.
								</p>

								<p style='margin-bottom:0;'>
									Kind regards,<br>
									<strong>The FlowBlox Team</strong>
								</p>
							</td>
						</tr>

						<!-- Footer -->
						<tr>
							<td style='padding:16px; background:#f9fafb; color:#9ca3af;
									   font-size:12px; text-align:center;'>
								© " . date('Y') . " FlowBlox. All rights reserved.
							</td>
						</tr>

					</table>
				</td>
			</tr>
		</table>
	</body>
	</html>";

if (sendEmail($user['EMail'], 'Password Reset Code', $emailBody)) {
    echo json_encode(['message' => 'Password reset code sent']);
    http_response_code(200);
} else {
    echo json_encode(['error' => 'Failed to send email']);
    http_response_code(500);
}

$stmt->close();
?>
