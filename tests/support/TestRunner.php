<?php
declare(strict_types=1);

/** Small dependency-free runner; every case has a name and a separately reported result. */
final class TestRunner
{
    private static int $assertions = 0;
    private int $passed = 0;
    private int $failed = 0;
    private string $filter = '';

    public function __construct()
    {
        foreach ($_SERVER['argv'] ?? [] as $argument) {
            if (str_starts_with($argument, '--filter=')) {
                $this->filter = substr($argument, strlen('--filter='));
            }
        }
    }

    public static function assertTrue(bool $condition, string $message): void
    {
        self::$assertions++;
        if (!$condition) throw new RuntimeException($message);
    }

    public static function assertSame($expected, $actual, string $message): void
    {
        self::assertTrue($expected === $actual, $message);
    }

    public static function assertThrows(string $exceptionClass, callable $action): Throwable
    {
        try {
            $action();
        } catch (Throwable $error) {
            self::assertTrue($error instanceof $exceptionClass, 'Unexpected exception: ' . get_class($error));
            return $error;
        }
        self::assertTrue(false, 'Expected exception: ' . $exceptionClass);
        throw new LogicException('Unreachable');
    }

    public function run(string $name, callable $case): void
    {
        $normalizedName = preg_replace('/[^a-z0-9]/', '', strtolower($name));
        $normalizedFilter = preg_replace('/[^a-z0-9]/', '', strtolower($this->filter));
        if ($normalizedFilter !== '' && !str_contains($normalizedName, $normalizedFilter)) return;
        $before = self::$assertions;
        try {
            $case();
            $this->passed++;
            echo '[PASS] ' . $name . ' (' . (self::$assertions - $before) . " assertions)\n";
        } catch (Throwable $error) {
            $this->failed++;
            fwrite(STDERR, '[FAIL] ' . $name . ': ' . $error->getMessage() . "\n");
        }
    }

    public function finish(): void
    {
        echo "$this->passed passed, $this->failed failed, " . self::$assertions . " assertions.\n";
        exit($this->failed > 0 || $this->passed === 0 ? 1 : 0);
    }
}
