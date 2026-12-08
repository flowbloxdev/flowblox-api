<?php
declare(strict_types=1);

/** Each case owns one temporary configuration and one random loopback-only database. */
class DatabaseFixture
{
    public string $root;
    public int $port;
    public string $schema = '';
    public string $testRoot = '';
    public ?mysqli $server = null;
    public ?mysqli $db = null;
    private array $environment = [];

    public function __construct()
    {
        $this->root = dirname(__DIR__, 2);
        $this->port = (int)(getenv('FLOWBLOX_TEST_MYSQL_PORT') ?: 33079);
    }

    public function setUp(): void
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $this->schema = 'flowblox_case_test_' . bin2hex(random_bytes(6));
        $this->testRoot = sys_get_temp_dir() . '/' . $this->schema;
        mkdir($this->testRoot, 0700, true);
        $this->server = new mysqli('127.0.0.1', 'root', '', null, $this->port);
        $this->server->query('CREATE DATABASE `' . $this->schema . '` CHARACTER SET utf8mb4');
        $config = [
            'servername' => '127.0.0.1',
            'username' => 'root',
            'password' => '',
            'dbname' => $this->schema,
            'port' => $this->port,
        ];
        file_put_contents($this->testRoot . '/db.php', '<?php return ' . var_export($config, true) . ';');
        $this->setEnvironment('FLOWBLOX_DB_CONFIG', $this->testRoot . '/db.php');
        $this->setEnvironment('FLOWBLOX_RATE_LIMIT_DIR', $this->testRoot . '/rate');
        $this->setEnvironment('FLOWBLOX_API_JOB_LOG_DIR', $this->testRoot . '/api-logs');

        if (!function_exists('fb_bootstrapDatabase')) {
            require $this->root . '/api/db_connect.php';
            $this->db = $conn;
        } else {
            $this->db = fb_bootstrapDatabase('127.0.0.1', 'root', '', $this->schema, $this->port);
        }
        require_once $this->root . '/api/helpers/maintenance.php';
    }

    protected function setEnvironment(string $key, string $value): void
    {
        $this->environment[$key] = getenv($key);
        putenv($key . '=' . $value);
    }

    public function scalar(string $sql): int
    {
        return (int)$this->db->query($sql)->fetch_row()[0];
    }

    public function tearDown(): void
    {
        if ($this->db !== null) $this->db->close();
        if ($this->server !== null) {
            if (preg_match('/^flowblox_case_test_[a-f0-9]{12}$/D', $this->schema)) {
                $this->server->query('DROP DATABASE IF EXISTS `' . $this->schema . '`');
            }
            $this->server->close();
        }
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        if ($this->testRoot !== '' && is_dir($this->testRoot)) {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->testRoot, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($entries as $entry) {
                if ($entry->isDir()) rmdir($entry->getPathname());
                else unlink($entry->getPathname());
            }
            rmdir($this->testRoot);
        }
    }
}
