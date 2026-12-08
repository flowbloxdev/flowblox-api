<?php
declare(strict_types=1);

function fb_privateConfig(string $name): array
{
    static $configs = [];
    if (!in_array($name, ['services', 'security'], true)) {
        throw new InvalidArgumentException('Unknown private configuration');
    }
    if (!array_key_exists($name, $configs)) {
        $override = getenv('FLOWBLOX_' . strtoupper($name) . '_CONFIG');
        $path = $override !== false && $override !== '' ? $override : __DIR__ . '/../config/' . $name . '_config.php';
        $value = is_file($path) ? require $path : [];
        if (!is_array($value)) {
            throw new RuntimeException('Private configuration must return an array');
        }
        $configs[$name] = $value;
    }
    return $configs[$name];
}

function fb_secretSetting(string $environmentName, string $configKey): string
{
    $value = getenv($environmentName);
    if ($value !== false) {
        return trim($value);
    }
    $config = fb_privateConfig('services');
    return is_string($config[$configKey] ?? null) ? trim($config[$configKey]) : '';
}
