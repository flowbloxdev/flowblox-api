<?php

require_once 'db_connect.php';
require_once 'mailer.php';
require_once __DIR__ . '/helpers/instance_config.php';
require_once 'api_bootstrap.php';

header('Content-Type: application/json');

function generateGUID() {
	$data = openssl_random_pseudo_bytes(16);
	$data[6] = chr(ord($data[6]) & 0x0f | 0x40); // Setze die Version auf 0100
	$data[8] = chr(ord($data[8]) & 0x3f | 0x80); // Setze Bits 6-7 auf 10
	return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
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

// Eingabevalidierung
$firstName = $data['FirstName'] ?? '';
$lastName = $data['LastName'] ?? '';
$userName = $data['UserName'] ?? '';
$email = $data['EMail'] ?? '';
$password = $data['Password'] ?? '';

if (empty($email) || empty($password)) {
	http_response_code(400);
	echo json_encode(['error' => 'Missing required fields']);
	exit;
}

// Überprüfen des Captcha-Codes
$captchaId = $data['CaptchaId'] ?? '';
$captchaCode = $data['CaptchaCode'] ?? '';

$stmt = $conn->prepare("SELECT captcha_code FROM Captchas WHERE captcha_id = ? AND created_at > NOW() - INTERVAL 5 MINUTE");
$stmt->bind_param('s', $captchaId);
$stmt->execute();
$captcha = $stmt->get_result()->fetch_assoc();

if (!$captcha || $captcha['captcha_code'] !== $captchaCode) {
	http_response_code(400);
	echo json_encode(['error' => "Invalid or expired CAPTCHA", 'errorCode' => 'InvalidCaptcha']);
	exit;
}

// If username is empty, auto-generate one: "FbUser" + random 9-digit number.
// Retry a few times to avoid collisions.
if (!isset($userName) || trim($userName) === '') {

	$maxAttempts = 10;
	$userName = null;

	$stmtCheck = $conn->prepare("SELECT UserID FROM FbUsers WHERE UserName = ?");

	for ($i = 0; $i < $maxAttempts; $i++) {
		$candidate = "FbUser" . str_pad((string)random_int(0, 999999999), 9, "0", STR_PAD_LEFT);
		$stmtCheck->bind_param('s', $candidate);
		$stmtCheck->execute();
		$exists = $stmtCheck->get_result()->fetch_assoc();
		if (!$exists) {
			$userName = $candidate;
			break;
		}
	}

	$stmtCheck->close();

	if ($userName === null) {
		http_response_code(500);
		echo json_encode([
			'error' => 'Failed to generate a unique username',
			'errorCode' => 'UsernameGenerationFailed'
		]);
		exit;
	}
}

// Überprüfen, ob Benutzername oder E-Mail bereits existieren
$stmt = $conn->prepare("SELECT UserID FROM FbUsers WHERE UserName = ?");
$stmt->bind_param('s', $userName);
$stmt->execute();
if ($stmt->get_result()->fetch_assoc()) {
	http_response_code(409);
	echo json_encode(['error' => 'Username already exists', 'errorCode' => 'UsernameAlreadyExists']);
	exit;
}

// Überprüfen, ob Benutzername oder E-Mail bereits existieren
$stmt = $conn->prepare("SELECT UserID FROM FbUsers WHERE EMail = ?");
$stmt->bind_param('s', $email);
$stmt->execute();
if ($stmt->get_result()->fetch_assoc()) {
	http_response_code(409);
	echo json_encode(['error' => 'Email already exists', 'errorCode' => 'EMailAlreadyExists']);
	exit;
}

// Passwort hashen und Benutzer registrieren
$hashedPassword = password_hash($password, PASSWORD_DEFAULT);
$registrationCode = generateGUID();
$doubleOptInGUID = generateGUID();
try {
    $confirmLink = fb_confirmationUrl($doubleOptInGUID, $registrationCode);
} catch (RuntimeException $error) {
    http_response_code(503);
    echo json_encode(['error' => 'Registration is temporarily unavailable.']);
    exit;
}
// Consume a valid CAPTCHA once, including across simultaneous registration requests.
$consume = $conn->prepare('DELETE FROM Captchas WHERE captcha_id=? AND captcha_code=?');
$consume->bind_param('ss', $captchaId, $captchaCode);
$consume->execute();
if ($consume->affected_rows !== 1) {
    http_response_code(400);
    exit(json_encode(['error' => 'Invalid or expired CAPTCHA', 'errorCode' => 'InvalidCaptcha']));
}
$stmt = $conn->prepare("INSERT INTO FbUsers (FirstName, LastName, UserName, EMail, Password, RegistrationCode, DoubleOptInGUID, CreatedAt, UpdatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
$stmt->bind_param('sssssss', $firstName, $lastName, $userName, $email, $hashedPassword, $registrationCode, $doubleOptInGUID);
if ($stmt->execute()) {
	// E-Mail zur Bestätigung der Registrierung senden


	$emailBody = "
		<!DOCTYPE html>
		<html>
		<head>
			<meta charset='UTF-8'>
			<title>Confirm your registration</title>
		</head>
		<body style='margin:0; padding:0; font-family: Segoe UI, Arial, sans-serif; background-color:#f5f7fa;'>
			<table width='100%' cellpadding='0' cellspacing='0'>
				<tr>
					<td align='center' style='padding:30px 10px;'>
						<table width='600' cellpadding='0' cellspacing='0' style='background:#ffffff; border-radius:6px; box-shadow:0 2px 6px rgba(0,0,0,0.05);'>
							
							<!-- Header -->
							<tr>
								<td style='padding:24px; border-bottom:1px solid #e5e7eb;'>
									<h1 style='margin:0; font-size:22px; color:#1f2937;'>FlowBlox</h1>
								</td>
							</tr>

							<!-- Content -->
							<tr>
								<td style='padding:24px; color:#374151; font-size:14px; line-height:1.6;'>
									<p style='margin-top:0;'>Welcome to the FlowBlox community,</p>

									<p>
										You are just one step away from completing your registration.
										Thank you for signing up with FlowBlox.
									</p>

									<p>
										To activate your account, please confirm your registration by clicking the button below:
									</p>

									<p style='text-align:center; margin:30px 0;'>
										<a href='$confirmLink'
										   style='background-color:#2563eb; color:#ffffff; text-decoration:none;
												  padding:12px 24px; border-radius:4px; font-weight:600; display:inline-block;'>
											Confirm registration
										</a>
									</p>

									<p>
										If the button does not work, you can also copy and paste the following link into your browser:
									</p>

									<p style='word-break:break-all; font-size:12px; color:#6b7280;'>
										$confirmLink
									</p>

									<p>
										If you did not register for a FlowBlox account, you can safely ignore this email.
									</p>

									<p style='margin-bottom:0;'>
										Kind regards,<br>
										<strong>The FlowBlox Team</strong>
									</p>
								</td>
							</tr>

							<!-- Footer -->
							<tr>
								<td style='padding:16px; background:#f9fafb; color:#9ca3af; font-size:12px; text-align:center;'>
									© " . date('Y') . " FlowBlox. All rights reserved.
								</td>
							</tr>

						</table>
					</td>
				</tr>
			</table>
		</body>
		</html>";
	
	if (sendEmail($email, 'Confirm your registration', $emailBody)) {
		echo json_encode(['message' => 'Registration successful, please check your email to confirm.']);
		http_response_code(201);
	} else {
		echo json_encode(['error' => 'Registration successful, but failed to send confirmation email.']);
		http_response_code(500);
	}
} else {
	http_response_code(500);
	echo json_encode(['error' => 'Failed to register user']);
}
$stmt->close();
?>