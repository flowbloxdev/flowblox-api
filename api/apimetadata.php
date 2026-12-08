<?php
require_once 'db_connect.php';
require_once 'api_bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

try {
    $metadata = [
        'ApiName' => 'FlowBlox Web API',
        'Version' => '1.0',
        'Capabilities' => [
            'CanLogin' => true,
            'CanRegister' => true,
            'CanRequestPasswordReset' => true
        ]
    ];

    echo json_encode($metadata);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'error' => 'Internal server error'
    ]);
}
?>