<?php
declare(strict_types=1);

/** Virtual time keeps rolling-window and contention cases fast and deterministic. */
final class RateLimitFixture
{
    public string $directory;
    public float $now = 1000.0;
    public array $waits = [];
    public array $sent = [];
    public array $workers = [];
    private $previousDirectory;

    public function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/flowblox-rate-case-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700, true);
        $this->previousDirectory = getenv('FLOWBLOX_RATE_LIMIT_DIR');
        putenv('FLOWBLOX_RATE_LIMIT_DIR=' . $this->directory);
    }

    public function time(): float
    {
        return $this->now;
    }

    public function wait(float $delay): void
    {
        $this->waits[] = $delay;
        $this->now += $delay;
    }

    public function send(): string
    {
        $this->sent[] = $this->now;
        return 'response';
    }

    public function dispatch(string $key, ?callable $send = null, ?callable $wait = null)
    {
        return fb_virusTotalRateLimitedCall($key, $send ?? [$this, 'send'], [$this, 'time'], $wait ?? [$this, 'wait']);
    }

    public function fillBudget(string $key, float $spacing = 0.0): void
    {
        for ($request = 0; $request < 4; $request++) {
            $this->dispatch($key);
            $this->now += $spacing;
        }
    }

    public function tearDown(): void
    {
        foreach ($this->workers as [$process, $pipes]) {
            foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        putenv($this->previousDirectory === false ? 'FLOWBLOX_RATE_LIMIT_DIR' : 'FLOWBLOX_RATE_LIMIT_DIR=' . $this->previousDirectory);
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file->isDir()) rmdir($file->getPathname());
            else unlink($file->getPathname());
        }
        rmdir($this->directory);
    }
}
