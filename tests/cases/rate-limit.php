<?php
declare(strict_types=1);

function testFourRequestsAreAllowed(RateLimitFixture $fixture): void
{
    $fixture->fillBudget('window-key', 5.0);

    TestRunner::assertSame([1000.0, 1005.0, 1010.0, 1015.0], $fixture->sent, 'First four requests dispatch immediately');
    TestRunner::assertSame([], $fixture->waits, 'Available budget adds no wait');
}

function testFifthRequestWaitsForRemainingWindow(RateLimitFixture $fixture): void
{
    $fixture->fillBudget('window-key', 5.0);
    $result = $fixture->dispatch('window-key');

    TestRunner::assertSame('response', $result, 'Transport result is preserved');
    TestRunner::assertTrue(abs($fixture->waits[0] - 40.01) < 0.001, 'Wait only for the oldest unexpired request');
    TestRunner::assertSame(5, count($fixture->sent), 'Fifth request dispatches after waiting');
}

function testNextRequestUsesNextExpiringSlot(RateLimitFixture $fixture): void
{
    $fixture->fillBudget('window-key', 5.0);
    $fixture->dispatch('window-key');
    $fixture->dispatch('window-key');

    TestRunner::assertTrue(abs($fixture->waits[1] - 5.0) < 0.001, 'Next request waits for the second original slot');
}

function testFailedRequestsConsumeBudget(RateLimitFixture $fixture): void
{
    for ($request = 0; $request < 4; $request++) {
        TestRunner::assertThrows(RuntimeException::class, static function () use ($fixture): void {
            $fixture->dispatch('failed-key', static function (): void {
                throw new RuntimeException('Synthetic transport failure');
            });
        });
    }
    $fixture->dispatch('failed-key');

    TestRunner::assertSame(1, count($fixture->waits), 'Failed attempts still exhaust the budget');
}

function testApiKeysHaveIndependentBudgets(RateLimitFixture $fixture): void
{
    $fixture->fillBudget('first-key');
    $fixture->dispatch('second-key');

    TestRunner::assertSame([], $fixture->waits, 'Another API key has a separate budget');
}

function testWaitingRequestsRecheckCompetingWorkers(RateLimitFixture $fixture): void
{
    $fixture->fillBudget('race-key');
    $wakeups = 0;
    $fixture->dispatch('race-key', null, static function (float $delay) use ($fixture, &$wakeups): void {
        $fixture->now += $delay;
        $wakeups++;
        if ($wakeups === 1) $fixture->fillBudget('race-key');
    });

    TestRunner::assertSame(2, $wakeups, 'A waiting caller must recheck after a competitor takes the freed budget');
}

function testEightProcessesShareFourSlots(RateLimitFixture $fixture): void
{
    for ($worker = 0; $worker < 8; $worker++) {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/workers/virus-total-worker.php', $fixture->directory],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) throw new RuntimeException('Cannot start test worker');
        fclose($pipes[0]);
        $fixture->workers[] = [$process, $pipes];
    }
    $results = [];
    foreach ($fixture->workers as [$process, $pipes]) {
        $results[] = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        TestRunner::assertSame(0, proc_close($process), 'Worker completes');
        TestRunner::assertSame('', $errors, 'Worker has no errors');
    }

    TestRunner::assertSame(4, count(array_keys($results, 'sent', true)), 'Only four independent processes can dispatch');
    TestRunner::assertSame(4, count(array_keys($results, 'wait', true)), 'The remaining processes must wait');
}

function testCorruptRateStateBlocksDispatch(RateLimitFixture $fixture, string $state): void
{
    $directory = $fixture->directory . '/virustotal';
    mkdir($directory);
    file_put_contents($directory . '/' . hash('sha256', 'corrupt-key') . '.json', $state);

    TestRunner::assertThrows(RuntimeException::class, static function () use ($fixture): void {
        $fixture->dispatch('corrupt-key');
    });
    TestRunner::assertSame([], $fixture->sent, 'Corrupt storage must block the transport');
}

function testUnavailableRateStorageBlocksDispatch(RateLimitFixture $fixture): void
{
    $blocked = $fixture->directory . '/not-a-directory';
    file_put_contents($blocked, 'fixture');
    putenv('FLOWBLOX_RATE_LIMIT_DIR=' . $blocked);

    TestRunner::assertThrows(RuntimeException::class, static function () use ($fixture): void {
        $fixture->dispatch('blocked-key');
    });
    TestRunner::assertSame([], $fixture->sent, 'Unavailable storage must block the transport');
}
