<?php
require_once 'db_connect.php';
require_once 'api_bootstrap.php';
require_once 'session_verification.php';
require_once 'constants/project_visibility.php';
require_once 'helpers/project_search_helper.php';

header('Content-Type: application/json');

$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {

    case 'GET':
        $params = [];

        // Optional paging preserves the array response and the legacy 100-row default.
        foreach (['limit' => [1, 100], 'offset' => [0, PHP_INT_MAX]] as $key => $range) {
            if (isset($_GET[$key])) {
                $value = is_string($_GET[$key]) ? filter_var($_GET[$key], FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => $range[0], 'max_range' => $range[1]]]) : false;
                if ($value === false) {
                    http_response_code(400);
                    echo json_encode(['error' => 'Invalid ' . $key]);
                    exit;
                }
                $params[$key] = $value;
            }
        }

        if (isset($_GET['classification']) && $_GET['classification'] !== '') {
            require_once __DIR__ . '/helpers/project_usage.php';
            $classification = fb_projectClassification($_GET['classification']);
            if ($classification === null) {
                http_response_code(400); echo json_encode(['error' => 'Invalid classification']); exit;
            }
            $params['classification'] = $classification;
        }
        // Optional search (can be empty string -> list all within limit)
        if (isset($_GET['searchForName'])) {
            if (!is_string($_GET['searchForName'])) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid searchForName']);
                exit;
            }
            $params['searchForName'] = $_GET['searchForName'];
        }

        // "My projects" mode
        $mine = isset($_GET['mine']) && ($_GET['mine'] === '1' || strtolower((string)$_GET['mine']) === 'true');
        if ($mine) {
            requireLogin();
            $params['mine'] = true;
        }

        $params['includeTotal'] = true;
        $total = 0;
        $projects = searchProjects($conn, $params, $total);

        if (isset($projects['error'])) {
            http_response_code(404);
            echo json_encode(['error' => $projects['error']]);
        } else {
            $limit = $params['limit'] ?? 100;
            $offset = $params['offset'] ?? 0;
            header('X-Total-Count: ' . $total);
            header('X-Page-Count: ' . (int)ceil($total / $limit));
            header('X-Page-Size: ' . $limit);
            header('X-Offset: ' . $offset);
            header('Access-Control-Expose-Headers: X-Total-Count, X-Page-Count, X-Page-Size, X-Offset');
            echo json_encode($projects);
        }
        break;

    default:
        http_response_code(405);
        echo json_encode(['error' => 'Method Not Allowed']);
        break;
}

$conn->close();
?>
