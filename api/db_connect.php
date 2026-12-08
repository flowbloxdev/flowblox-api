<?php
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
function fb_loadDbConfig() {
    $dbConfigPath = getenv('FLOWBLOX_DB_CONFIG') ?: __DIR__ . '/config/db_config.php';
    if (!file_exists($dbConfigPath)) {
        throw new Exception('Database config missing: api/config/db_config.php');
    }

    $dbConfig = require $dbConfigPath;
    if (!is_array($dbConfig)) {
        throw new Exception('Database config must return an array');
    }

    $servername = $dbConfig['servername'] ?? '';
    $username = $dbConfig['username'] ?? '';
    $password = $dbConfig['password'] ?? '';
    $dbname = $dbConfig['dbname'] ?? '';

    if ($servername === '' || $username === '' || $dbname === '') {
        throw new Exception('Database config is incomplete (required: servername, username, dbname)');
    }

    return [$servername, $username, $password, $dbname, (int) ($dbConfig['port'] ?? 3306)];
}

function fb_execSqlBatch(mysqli $connection, $sqlText) {
    if (!mysqli_multi_query($connection, $sqlText)) {
        throw new Exception('SQL batch failed: ' . $connection->error);
    }

    do {
        if ($result = mysqli_store_result($connection)) {
            mysqli_free_result($result);
        }
    } while (mysqli_more_results($connection) && mysqli_next_result($connection));

    if ($connection->error) {
        throw new Exception('SQL batch processing failed: ' . $connection->error);
    }
}

function fb_findSchemaFile() {
    $candidates = [
        __DIR__ . '/_private/sql/FlowBloxDB.sql',
        __DIR__ . '/_private/sql/FlowBloxDb.sql',
    ];

    foreach ($candidates as $path) {
        if (file_exists($path)) {
            return $path;
        }
    }

    return null;
}

function fb_databaseExists(mysqli $serverConn, $dbname) {
    $dbNameEscaped = $serverConn->real_escape_string($dbname);
    $check = $serverConn->query("SHOW DATABASES LIKE '" . $dbNameEscaped . "'");
    return $check && $check->num_rows > 0;
}

function fb_createDatabaseIfMissing(mysqli $serverConn, $dbname) {
    if (fb_databaseExists($serverConn, $dbname)) {
        return false;
    }

    $createDbSql = "CREATE DATABASE IF NOT EXISTS `" . $serverConn->real_escape_string($dbname) . "`";
    if (!$serverConn->query($createDbSql)) {
        throw new Exception('Failed to create database: ' . $serverConn->error);
    }

    return true;
}

function fb_databaseHasTables(mysqli $conn) {
    $result = $conn->query('SHOW TABLES');
    if (!$result) {
        throw new Exception('Failed to inspect database tables: ' . $conn->error);
    }

    return $result->num_rows > 0;
}

function fb_applyBaseSchema(mysqli $conn) {
    $schemaFile = fb_findSchemaFile();
    if ($schemaFile === null) {
        throw new Exception('Database schema file not found (expected sql/FlowBloxDB.sql or sql/FlowBloxDb.sql)');
    }

    $sql = file_get_contents($schemaFile);
    if ($sql === false || trim($sql) === '') {
        throw new Exception('Database schema file is empty or unreadable');
    }

    fb_execSqlBatch($conn, $sql);
}

function fb_applyPendingMigrations(mysqli $conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS FbSchemaMigration (
        MigrationID INT NOT NULL AUTO_INCREMENT,
        MigrationName VARCHAR(255) NOT NULL UNIQUE,
        AppliedAt DATETIME NOT NULL,
        PRIMARY KEY (MigrationID)
    )");

    $migrationDir = realpath(__DIR__ . '/_private/sql/migrations');
    if ($migrationDir === false || !is_dir($migrationDir)) {
        return;
    }

    $migrationFiles = array_merge(glob($migrationDir . DIRECTORY_SEPARATOR . '*.sql'), glob($migrationDir . DIRECTORY_SEPARATOR . '*.php'));
    if (!$migrationFiles) {
        return;
    }

    natsort($migrationFiles);

    foreach ($migrationFiles as $migrationFile) {
        $migrationName = basename($migrationFile);

        $stmt = $conn->prepare('SELECT 1 FROM FbSchemaMigration WHERE MigrationName = ? LIMIT 1');
        $stmt->bind_param('s', $migrationName);
        $stmt->execute();
        $alreadyApplied = $stmt->get_result()->fetch_assoc();

        if ($alreadyApplied) {
            continue;
        }

        $isApplicationMigration = pathinfo($migrationFile, PATHINFO_EXTENSION) === 'php';
        $sql = file_get_contents($migrationFile);
        if ($sql === false || trim((string) preg_replace('/^\s*--.*$/m', '', $sql)) === '') {
            continue;
        }

        $conn->begin_transaction();
        try {
            if ($isApplicationMigration) {
                $migrate = require $migrationFile;
                if (!is_callable($migrate)) throw new RuntimeException('Application migration must return a callable');
                $migrate($conn);
            } else {
                fb_execSqlBatch($conn, $sql);
            }

            $appliedAt = date('Y-m-d H:i:s');
            $insert = $conn->prepare('INSERT INTO FbSchemaMigration (MigrationName, AppliedAt) VALUES (?, ?)');
            $insert->bind_param('ss', $migrationName, $appliedAt);
            if (!$insert->execute()) {
                throw new Exception('Failed to register migration ' . $migrationName);
            }

            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }
    }
}

function fb_runPendingMigrations(mysqli $conn) {
    $name = 'flowblox_schema_' . sha1((string) $conn->query('SELECT DATABASE()')->fetch_row()[0]);
    $statement = $conn->prepare('SELECT GET_LOCK(?, 10)');
    $statement->bind_param('s', $name);
    $statement->execute();
    if ((int) $statement->get_result()->fetch_row()[0] !== 1) {
        throw new RuntimeException('Database schema maintenance is busy');
    }
    try {
        if (!fb_databaseHasTables($conn)) {
            fb_applyBaseSchema($conn);
        }
        fb_applyPendingMigrations($conn);
    } finally {
        $release = $conn->prepare('SELECT RELEASE_LOCK(?)');
        $release->bind_param('s', $name);
        $release->execute();
    }
}

function fb_bootstrapDatabase($servername, $username, $password, $dbname, $port = 3306) {
    $serverConn = new mysqli($servername, $username, $password, null, $port);
    if ($serverConn->connect_error) {
        throw new Exception('Database server connection failed: ' . $serverConn->connect_error);
    }

    fb_createDatabaseIfMissing($serverConn, $dbname);
    $serverConn->close();

    $conn = new mysqli($servername, $username, $password, $dbname, $port);
    if ($conn->connect_error) {
        throw new Exception('Database connection failed: ' . $conn->connect_error);
    }

    $conn->set_charset('utf8mb4');
    fb_runPendingMigrations($conn);
    return $conn;
}

try {
    [$servername, $username, $password, $dbname, $port] = fb_loadDbConfig();

    $conn = fb_bootstrapDatabase($servername, $username, $password, $dbname, $port);
} catch (Exception $e) {
    http_response_code(500);
    header('Content-Type: application/json');
    error_log('FlowBlox database bootstrap failed. Check the private connection configuration.');
    echo json_encode(['error' => 'Database unavailable']);
    exit;
}
// Administrative requests authenticate before opening the database and run their
// requested operation explicitly; ordinary API calls share the 24-hour gate.
if (PHP_SAPI !== 'cli' && !(defined('FLOWBLOX_SKIP_AUTO_MAINTENANCE') && FLOWBLOX_SKIP_AUTO_MAINTENANCE) && strpos(str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? ''), '/admin/') === false) {
    require_once __DIR__ . '/helpers/maintenance.php';
    fb_maybeRunDailyMaintenance($conn);
}
?>
