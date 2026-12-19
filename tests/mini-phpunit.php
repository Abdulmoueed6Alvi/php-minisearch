<?php

// A tiny stand-in for PHPUnit, for running the test classes where PHPUnit is not
// installed:  php tests/mini-phpunit.php
// It implements only the assertions these tests use. CI runs the real PHPUnit.

declare(strict_types=1);

namespace PHPUnit\Framework {
    class AssertionFailedError extends \Exception
    {
    }

    class SkippedTest extends \Exception
    {
    }

    abstract class TestCase
    {
        private ?string $expectedException = null;

        protected function setUp(): void
        {
        }

        public function expectException(string $class): void
        {
            $this->expectedException = $class;
        }

        public function runTest(string $method): void
        {
            $this->expectedException = null;
            $this->setUp();
            try {
                $this->{$method}();
            } catch (AssertionFailedError|SkippedTest $e) {
                throw $e;
            } catch (\Throwable $e) {
                if ($this->expectedException !== null && $e instanceof $this->expectedException) {
                    return;
                }
                throw $e;
            }
            if ($this->expectedException !== null) {
                throw new AssertionFailedError("expected exception {$this->expectedException}");
            }
        }

        public static function fail(string $message = ''): never
        {
            throw new AssertionFailedError($message);
        }

        public static function markTestSkipped(string $message = ''): never
        {
            throw new SkippedTest($message);
        }

        public static function assertSame(mixed $expected, mixed $actual, string $message = ''): void
        {
            if ($expected !== $actual) {
                self::fail("Failed asserting that two values are identical.\nexpected: " . var_export($expected, true)
                    . "\nactual:   " . var_export($actual, true) . ($message !== '' ? "\n$message" : ''));
            }
        }

        public static function assertNull(mixed $actual): void
        {
            self::assertSame(null, $actual);
        }

        public static function assertTrue(mixed $actual, string $message = ''): void
        {
            self::assertSame(true, $actual, $message);
        }

        public static function assertFalse(mixed $actual, string $message = ''): void
        {
            self::assertSame(false, $actual, $message);
        }

        public static function assertCount(int $expected, \Countable|array $actual): void
        {
            self::assertSame($expected, \count($actual));
        }

        public static function assertGreaterThan(int|float $expected, int|float $actual): void
        {
            if (!($actual > $expected)) {
                self::fail("Failed asserting that $actual is greater than $expected");
            }
        }

        public static function assertNotSame(mixed $expected, mixed $actual): void
        {
            if ($expected === $actual) {
                self::fail('Failed asserting that two values are not identical: ' . var_export($actual, true));
            }
        }

        public static function assertEqualsWithDelta(int|float $expected, int|float $actual, float $delta, string $message = ''): void
        {
            if (abs($expected - $actual) > $delta) {
                self::fail("Failed asserting that $actual matches expected $expected." . ($message !== '' ? "\n$message" : ''));
            }
        }

        public static function assertInstanceOf(string $class, mixed $actual): void
        {
            if (!$actual instanceof $class) {
                self::fail("Failed asserting that value is an instance of $class");
            }
        }

        public static function assertLessThanOrEqual(int|float $expected, int|float $actual): void
        {
            if (!($actual <= $expected)) {
                self::fail("Failed asserting that $actual is less than or equal to $expected");
            }
        }
    }
}

namespace {
    require __DIR__ . '/../vendor/autoload.php';

    $failures = 0;
    $passed = 0;
    $skipped = 0;
    foreach (glob(__DIR__ . '/*Test.php') as $file) {
        require_once $file;
        $class = 'MiniSearch\\Tests\\' . basename($file, '.php');
        foreach (get_class_methods($class) as $method) {
            if (!str_starts_with($method, 'test')) {
                continue;
            }
            $start = microtime(true);
            try {
                (new $class())->runTest($method);
                $passed++;
                printf("  ok    %s::%s (%.2fs)\n", basename($file, '.php'), $method, microtime(true) - $start);
            } catch (PHPUnit\Framework\SkippedTest $e) {
                $skipped++;
                printf("  skip  %s::%s: %s\n", basename($file, '.php'), $method, $e->getMessage());
            } catch (\Throwable $e) {
                $failures++;
                printf("  FAIL  %s::%s\n%s\n", basename($file, '.php'), $method, $e->getMessage());
                if (!$e instanceof PHPUnit\Framework\AssertionFailedError) {
                    echo $e->getTraceAsString(), "\n";
                }
            }
        }
    }
    printf("\n%d passed, %d skipped, %d failed\n", $passed, $skipped, $failures);
    exit($failures > 0 ? 1 : 0);
}
