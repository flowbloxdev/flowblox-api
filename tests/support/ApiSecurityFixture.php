<?php
declare(strict_types=1);
require_once __DIR__ . '/DatabaseFixture.php';

final class ApiSecurityFixture extends DatabaseFixture
{
    public $process = null;
    public string $baseUrl = '';
    public string $adminKey;
    public string $ownerToken;
    public string $otherToken;
    public string $privateGuid;
    public string $publicGuid;
    public string $dedicatedGuid;
    public string $foreignGuid;
    public string $oldRateFile;
    public string $projectArchive;

    public function setUp(): void
    {
        parent::setUp();
        $this->adminKey = bin2hex(random_bytes(32));
        $this->ownerToken = str_repeat('a', 64);
        $this->otherToken = str_repeat('b', 64);
        file_put_contents($this->testRoot . '/security.php', '<?php return ' . var_export([
            'admin_key_sha256' => hash('sha256', $this->adminKey),
        ], true) . ';');
        $this->db->query("INSERT INTO FbUsers (UserID, UserName, EMail, Password, Status, CreatedAt, UpdatedAt) VALUES
            (1,'owner','owner@example.invalid','fixture','Confirmed',NOW(),NOW()),
            (2,'other','other@example.invalid','fixture','Confirmed',NOW(),NOW()),
            (3,'old-unconfirmed','old@example.invalid','fixture','Created',DATE_SUB(NOW(),INTERVAL 35 DAY),NOW()),
            (4,'recent-unconfirmed','recent@example.invalid','fixture','Created',DATE_SUB(NOW(),INTERVAL 10 DAY),NOW()),
            (5,'old-confirmed','confirmed@example.invalid','fixture','Confirmed',DATE_SUB(NOW(),INTERVAL 60 DAY),NOW())");
        $this->db->query("INSERT INTO Sessions (session_id,user_id,expires_at) VALUES
            ('$this->ownerToken',1,DATE_ADD(NOW(),INTERVAL 1 DAY)),
            ('$this->otherToken',2,DATE_ADD(NOW(),INTERVAL 1 DAY)),
            ('expired-old',2,DATE_SUB(NOW(),INTERVAL 8 DAY)),
            ('expired-recent',2,DATE_SUB(NOW(),INTERVAL 2 DAY))");
        $this->db->query("INSERT INTO Captchas (captcha_id,captcha_code,created_at) VALUES
            ('old','abc',DATE_SUB(NOW(),INTERVAL 9 DAY)),
            ('recent','abc',DATE_SUB(NOW(),INTERVAL 6 DAY)),
            ('active','abc',NOW())");
        $this->privateGuid = str_repeat('1', 32);
        $this->publicGuid = str_repeat('2', 32);
        $this->dedicatedGuid = str_repeat('3', 32);
        $this->foreignGuid = str_repeat('4', 32);
        $this->db->query("INSERT INTO FbProject (ProjectID,Guid,Name,Description,Visibility,Content,CreatedBy,CreatedAt,UpdatedAt) VALUES
            (1,'$this->privateGuid','private','fixture',0,'private',1,NOW(),NOW()),
            (2,'$this->publicGuid','public','fixture',1,'public',1,NOW(),NOW()),
            (3,'$this->dedicatedGuid','dedicated','fixture',2,'dedicated',1,NOW(),NOW()),
            (4,'$this->foreignGuid','foreign','fixture',0,'foreign',2,NOW(),NOW()),
            (5,'" . str_repeat('5', 32) . "','old','fixture',0,'old',3,NOW(),NOW())");
        $this->db->query("INSERT INTO FbProjectVersion (ProjectID,VersionNumber,Comment,Content,CreatedBy,CreatedAt)
            SELECT ProjectID,1,'fixture comment',Content,CreatedBy,NOW() FROM FbProject");
        $this->db->query("INSERT INTO Extension (ExtensionID,Guid,Name,Description,CreatedBy,CreatedAt,UpdatedAt) VALUES
            (1,'" . str_repeat('6',32) . "','owned extension','fixture',1,NOW(),NOW()),
            (2,'" . str_repeat('7',32) . "','foreign extension','fixture',2,NOW(),NOW())");
        $this->db->query("INSERT INTO ExtensionVersion (VersionID,ExtensionID,Version,RuntimeVersion,Changes,Content,CreatedAt,Released) VALUES
            (1,1,'1','1','fixture','fixture',NOW(),1),(2,2,'1','1','fixture','fixture',NOW(),1)");
        $this->db->query("INSERT INTO ExtensionVersionDependency (ExtensionVersionID,DependentExtensionID,DependentVersion)
            VALUES (1,2,'1'),(2,1,'1'),(2,2,'1')");
        mkdir($this->testRoot . '/rate');
        $this->oldRateFile = $this->testRoot . '/rate/' . str_repeat('c',64) . '.json';
        file_put_contents($this->oldRateFile, '{}');
        touch($this->oldRateFile, time() - 9 * 86400);
        file_put_contents($this->testRoot . '/rate/do-not-delete.txt', 'fixture');
        // One existing current-content definition supplies duplicate, self, unknown and real references.
        $usageProject = [
            'ProjectSpaceGuid' => str_repeat('4', 32),
            'Notice' => 'ProjectSpaceGuid: ' . str_repeat('4', 32),
            'FlowBlocks' => ['$values' => [
                ['$type' => 'FlowBlox.Core.Models.FlowBlocks.SequenceFlow.ExecuteProjectFlowBlock, FlowBlox.Core', 'ProjectSpaceGuid' => $this->publicGuid],
                ['$type' => 'ExecuteProjectFlowBlock', 'ProjectSpaceGuid' => $this->publicGuid],
                ['$type' => 'ExecuteProjectFlowBlock', 'ProjectSpaceGuid' => $this->privateGuid],
                ['$type' => 'ExecuteProjectFlowBlock', 'ProjectSpaceGuid' => str_repeat('9', 32)],
                ['$type' => 'ExecuteProjectFlowBlock', 'ProjectSpaceGuid' => '$User::Dynamic'],
            ]],
        ];
        $zipFile = $this->testRoot . '/usage.zip';
        $zip = new ZipArchive(); $zip->open($zipFile, ZipArchive::CREATE);
        $zip->addFromString('project_file.json', json_encode($usageProject)); $zip->close();
        $this->projectArchive = file_get_contents($zipFile);
        $update = $this->db->prepare('UPDATE FbProject SET Content = ? WHERE ProjectID = 1');
        $update->bind_param('s', $this->projectArchive); $update->execute();

        require_once $this->root . '/api/helpers/project_usage.php';
        $this->db->begin_transaction();
        fb_syncProjectUsage($this->db, 1, [$this->publicGuid]);
        fb_syncProjectUsage($this->db, 3, [$this->publicGuid]);
        $this->db->commit();
        $this->db->query("UPDATE FbProject SET Classification='Function' WHERE ProjectID=2");
        $this->startTestServer(false);
    }

    public function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        parent::tearDown();
    }

    public function request(string $path, string $method = 'GET', ?string $key = null, ?array $body = null): array
    {
        $headers = ['Content-Type: application/json'];
        if ($key !== null) {
            $headers[] = 'Authorization: Bearer ' . $key;
        }
        $context = stream_context_create(['http' => ['method' => $method,
            'header' => implode("\r\n", $headers), 'ignore_errors' => true,
            'timeout' => 10, 'content' => $body === null ? '' : json_encode($body)]]);
        $raw = file_get_contents($this->baseUrl . '/' . $path, false, $context);
        preg_match('/\s(\d{3})\s/', $http_response_header[0] ?? '', $match);
        return ['status' => (int) ($match[1] ?? 0), 'body' => json_decode((string) $raw, true), 'raw' => $raw];
    }

    public function startTestServer(bool $automatic, bool $allowLocalHttp = true, ?string $router = null): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->baseUrl = 'http://' . $address;
        $env = getenv();
        $env['FLOWBLOX_DB_CONFIG'] = $this->testRoot . '/db.php';
        $env['FLOWBLOX_SECURITY_CONFIG'] = $this->testRoot . '/security.php';
        $env['FLOWBLOX_RATE_LIMIT_DIR'] = $this->testRoot . '/rate';
        $env['FLOWBLOX_VIRUSTOTAL_API_KEY'] = ''; // Never contact a live provider in this suite.
        $env['FLOWBLOX_AUTO_MAINTENANCE'] = $automatic ? '1' : '0';
        $env['FLOWBLOX_ALLOW_HTTP_ADMIN'] = $allowLocalHttp ? '1' : '0';
        unset($env['FLOWBLOX_ADMIN_KEY_SHA256']);
        $command = [PHP_BINARY, '-S', $address, '-t', $this->root];
        if ($router !== null) $command[] = $router;
        $this->process = proc_open($command,
            [0 => ['pipe', 'r'], 1 => ['file', $this->testRoot . '/server.log', 'a'],
             2 => ['file', $this->testRoot . '/server.log', 'a']], $pipes, $this->root, $env);
        if (!is_resource($this->process)) {
            throw new RuntimeException('Could not start isolated API test server');
        }
        fclose($pipes[0]);
        for ($attempt = 0; $attempt < 40; $attempt++) {
            $ready = @file_get_contents($this->baseUrl . '/api/apimetadata.php');
            if ($ready !== false) {
                return;
            }
            usleep(100000);
        }
        throw new RuntimeException('Isolated API server not ready');
    }
}
