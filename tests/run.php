<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$suites = ['instance-config.php', 'project-notice.php', 'upload-validation.php', 'virus-total-rate-limit.php'];
if (in_array('--database', $argv, true)) {
    if (getenv('FLOWBLOX_RUN_DB_TESTS') !== '1') {
        fwrite(STDERR, "Set FLOWBLOX_RUN_DB_TESTS=1 and FLOWBLOX_TEST_MYSQL_PORT for an isolated loopback database first.\n");
        exit(1);
    }
    $suites[] = 'api-security.php';
    $suites[] = 'project-revisions.php';
    $suites[] = 'subflow-dependencies.php';
}
$failed = 0;
foreach ($suites as $suite) {
    echo "\nRunning $suite\n";
    $process = proc_open([PHP_BINARY, __DIR__ . '/' . $suite], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
    if (!is_resource($process) || proc_close($process) !== 0) $failed++;
}
exit($failed > 0 ? 1 : 0);
