<?php
// api/confirmRegistration.php

require_once 'db_connect.php';
require_once 'api_bootstrap.php';

$regCode = $_GET['reg'] ?? $_GET['regCode'] ?? '';
$doiCode = $_GET['doi'] ?? ($_GET['doiCode'] ?? '');

$regCode = trim($regCode);
$doiCode = trim($doiCode);

function renderHtml(string $title, string $headline, string $message): void
{
    header('Content-Type: text/html; charset=UTF-8');

    $titleEsc = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $headlineEsc = htmlspecialchars($headline, ENT_QUOTES, 'UTF-8');
    $messageEsc = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));

    echo "<!DOCTYPE html>
		<html>
		<head>
		  <meta charset='UTF-8'>
		  <meta name='viewport' content='width=device-width, initial-scale=1.0'>
		  <title>{$titleEsc}</title>
		</head>
		<body style='margin:0; padding:0; font-family: Segoe UI, Arial, sans-serif; background-color:#f5f7fa;'>
		  <div style='max-width:600px; margin:30px auto; background:#fff; border-radius:6px; box-shadow:0 2px 6px rgba(0,0,0,0.05);'>
			<div style='padding:24px; border-bottom:1px solid #e5e7eb;'>
			  <h1 style='margin:0; font-size:22px; color:#1f2937;'>FlowBlox</h1>
			</div>
			<div style='padding:24px; color:#374151; font-size:14px; line-height:1.6;'>
			  <h2 style='margin:0 0 12px 0; font-size:18px; color:#1f2937;'>{$headlineEsc}</h2>
			  <p style='margin:0;'>{$messageEsc}</p>
			</div>
			<div style='padding:16px; background:#f9fafb; color:#9ca3af; font-size:12px; text-align:center;'>
			  © " . date('Y') . " FlowBlox
			</div>
		  </div>
		</body>
		</html>";
}

/* ------------------------------------------------------------
   Validation: parameters
------------------------------------------------------------ */

if ($regCode === '' || $doiCode === '') {
    renderHtml(
        'FlowBlox – Confirmation failed',
        'Confirmation failed',
        "The confirmation link is incomplete.\nPlease request a new confirmation email and try again."
    );
    exit;
}

/* ------------------------------------------------------------
   1) Fetch user by RegistrationCode
------------------------------------------------------------ */

$stmt = $conn->prepare("
    SELECT UserID, Status, DoubleOptInGUID
    FROM FbUsers
    WHERE RegistrationCode = ?
    LIMIT 1
");
$stmt->bind_param('s', $regCode);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    renderHtml(
        'FlowBlox – Confirmation failed',
        'Confirmation failed',
        "This confirmation link is invalid.\nPlease request a new confirmation email and try again."
    );
    exit;
}

/* ------------------------------------------------------------
   2) Check DOI code
------------------------------------------------------------ */

if (!hash_equals((string)$user['DoubleOptInGUID'], (string)$doiCode)) {
    renderHtml(
        'FlowBlox – Confirmation failed',
        'Confirmation failed',
        "This confirmation link is invalid or has expired.\nPlease request a new confirmation email and try again."
    );
    exit;
}

$status = (string)($user['Status'] ?? '');

/* ------------------------------------------------------------
   3) Status handling
------------------------------------------------------------ */

if (strcasecmp($status, 'Confirmed') === 0) {
    renderHtml(
        'FlowBlox – Already confirmed',
        'Account already confirmed',
        "Your account has already been confirmed.\nYou can close this page."
    );
    exit;
}

if (strcasecmp($status, 'Created') !== 0) {
    renderHtml(
        'FlowBlox – Confirmation failed',
        'Confirmation failed',
        "Your account cannot be confirmed in its current state.\nPlease contact support if the problem persists."
    );
    exit;
}

/* ------------------------------------------------------------
   4) Update status to Confirmed
------------------------------------------------------------ */

$update = $conn->prepare("
    UPDATE FbUsers
    SET Status = 'Confirmed',
        UpdatedAt = NOW()
    WHERE UserID = ? AND Status = 'Created'
");
$update->bind_param('i', $user['UserID']);
$update->execute();
$affected = $update->affected_rows;
$update->close();

if ($affected > 0) {
    renderHtml(
        'FlowBlox – Registration confirmed',
        'Registration confirmed',
        "Thank you!\nYour account has been successfully confirmed.\nYou can now return to FlowBlox and sign in."
    );
    exit;
}

/* ------------------------------------------------------------
   Fallback: already processed (race condition)
------------------------------------------------------------ */

renderHtml(
    'FlowBlox – Already confirmed',
    'Account already confirmed',
    "Your account has already been confirmed.\nYou can close this page."
);
