<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$path = getenv('FLOWBLOX_SECURITY_CONFIG') ?: __DIR__ . '/../config/security_config.php';
if (is_file($path)) {
    fwrite(STDERR, "A security configuration already exists. Use --rotate to replace its key.\n");
    if (!in_array('--rotate', $argv, true)) {
        exit(1);
    }
}
$key = bin2hex(random_bytes(32));
$config = is_file($path) ? require $path : [];
if (!is_array($config)) {
    throw new RuntimeException('Security configuration must return an array');
}
$config['admin_key_sha256'] = hash('sha256', $key);
$temp = tempnam(dirname($path), 'config-');
if ($temp === false || file_put_contents($temp, "<?php\nreturn " . var_export($config, true) . ";\n", LOCK_EX) === false) {
    throw new RuntimeException('Cannot write private security configuration');
}
chmod($temp, 0600);
if (!rename($temp, $path)) {
    unlink($temp);
    throw new RuntimeException('Cannot replace private security configuration');
}
fwrite(STDOUT, "Admin key (shown once; save privately):\n" . $key . "\n");
fwrite(STDOUT, "Only its SHA-256 hash was stored in the private configuration.\n");
