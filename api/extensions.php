<?php
require_once 'db_connect.php';
require_once 'api_bootstrap.php';
require_once 'helpers/extension_search_helper.php';

header('Content-Type: application/json');

// Create the array $params only with set values
$params = [];

if (!empty($_GET['searchForUsername'])) {
    $params['searchForUsername'] = $_GET['searchForUsername'];
} elseif (isset($_GET['searchForName'])) { // Check if 'searchForName' is set (can be empty)
    $params['searchForName'] = $_GET['searchForName'];
}

$extensions = searchExtensions($conn, $params);

if (isset($extensions['error'])) {
    http_response_code(404);
    echo json_encode(['error' => $extensions['error']]);
} else {
    echo json_encode($extensions);
}

$conn->close();
?>
