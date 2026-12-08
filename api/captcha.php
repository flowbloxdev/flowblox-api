<?php
require_once 'db_connect.php';
require_once 'api_bootstrap.php';

header('Content-Type: application/json');

function generateCaptchaCode($length = 6)
{
    $characters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    $charactersLength = strlen($characters);
    $randomString = '';
    for ($i = 0; $i < $length; $i++) {
        $randomString .= $characters[random_int(0, $charactersLength - 1)];
    }
    return $randomString;
}

$captcha_code = generateCaptchaCode();
$captcha_id = bin2hex(random_bytes(16));  // Generiere eine zufällige CAPTCHA-ID

// CAPTCHA-Bild generieren
$imageWidth = 140;
$imageHeight = 40;

// NOTE:
// If you get "Call to undefined function imagecreatetruecolor()",
// the PHP GD extension is not enabled.
// Enable it in php.ini by uncommenting: 
// extension=gd

$image = imagecreatetruecolor($imageWidth, $imageHeight);
$background_color = imagecolorallocate($image, 255, 255, 255);  // Weiß
imagefilledrectangle($image, 0, 0, $imageWidth, $imageHeight, $background_color);

// Hinzufügen von Rauschen
$text_color = imagecolorallocate($image, 0, 0, 0);  // Schwarz
for ($i = 0; $i < 100; $i++) {
    imagesetpixel($image, rand(0, $imageWidth), rand(0, $imageHeight), $text_color);
}

// Linien hinzufügen
for ($i = 0; $i < 5; $i++) {
    imageline($image, rand(0, $imageWidth), rand(0, $imageHeight), rand(0, $imageWidth), rand(0, $imageHeight), $text_color);
}

$font = __DIR__ . '/captcha_font.ttf';  // Pfad zu einer TTF-Schriftartdatei
$x_position = 10;
for ($i = 0; $i < strlen($captcha_code); $i++) {
    $text_color = imagecolorallocate($image, rand(0, 127), rand(0, 127), rand(0, 127));
    imagettftext($image, 20, rand(-10, 10), $x_position, 30, $text_color, $font, $captcha_code[$i]);
    $x_position += rand(10, 20);  // Verringern des Abstands
}

// Bild in Base64 konvertieren
ob_start();
imagepng($image);
$imagedata = ob_get_clean();
$base64Image = base64_encode($imagedata);

// CAPTCHA in der Datenbank speichern
$stmt = $conn->prepare("INSERT INTO Captchas (captcha_id, captcha_code) VALUES (?, ?)");
$stmt->bind_param('ss', $captcha_id, $captcha_code);
$stmt->execute();
$stmt->close();

// CAPTCHA-ID und Bild als JSON zurückgeben
echo json_encode([
    'captchaId' => $captcha_id,
    'captchaImage' => 'data:image/png;base64,' . $base64Image
]);

$conn->close();
?>
