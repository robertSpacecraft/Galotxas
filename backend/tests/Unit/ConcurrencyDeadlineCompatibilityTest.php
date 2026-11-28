<?php

namespace Tests\Unit;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Each probe runs in its own PHP process; no clock shadows exist in PHPUnit. */
class ConcurrencyDeadlineCompatibilityTest extends TestCase
{
    private const DRIVER = <<<'H2_DRIVER'
namespace H2Probe {
    final class Clock
    {
        public static self $current;
        public int $ns = 1_000_000_000;
        public float $wall = 1000.0;
        public int $monoReads = 0;
        public int $wallReads = 0;
        public array $sleeps = [];
        public array $observations = [];
        public int $predicates = 0;
        public bool $advanced = false;
        public ?int $initialNs = null;
        public int $initialJump = 0;
        public ?int $firstSleepNs = null;
        public int $sleepJump = 0;
        public ?int $readyAt = null;
        public bool $diagnosticFailure = false;
        public string $marker;

        public function advanceInitial(): void
        {
            if (! $this->advanced && $this->initialNs !== null) {
                $this->ns += $this->initialNs;
                $this->wall += $this->initialNs / 1_000_000_000 + $this->initialJump;
                $this->advanced = true;
            }
        }

        public function monotonic(): int
        {
            if (++$this->monoReads > 1) {
                $this->advanceInitial();
            }
            return $this->ns;
        }

        public function wallTime(): float
        {
            if (++$this->wallReads > 1) {
                $this->advanceInitial();
            }
            return $this->wall;
        }

        public function sleep(int $us): void
        {
            if (count($this->sleeps) >= 10000) {
                throw new \LogicException('Probe script did not terminate.');
            }
            $first = $this->sleeps === [];
            $step = $first && $this->firstSleepNs !== null ? $this->firstSleepNs : $us * 1000;
            $this->sleeps[] = $us;
            $this->ns += $step;
            $this->wall += $step / 1_000_000_000 + ($first ? $this->sleepJump : 0);
            if ($this->readyAt !== null && $this->elapsed() >= $this->readyAt) {
                file_put_contents($this->marker, '1');
            }
        }

        public function elapsed(): int
        {
            return $this->ns - 1_000_000_000;
        }

        public function ready(): bool
        {
            return $this->readyAt !== null && $this->elapsed() >= $this->readyAt;
        }

        public static function write($stream, string $bytes): int|false
        {
            if (self::$current->diagnosticFailure && str_contains($bytes, 'H2-WAIT ')) {
                throw new \RuntimeException('Controlled diagnostic write failure');
            }
            return \fwrite($stream, $bytes);
        }
    }

    final class DatabaseDouble
    {
        public function selectOne(string $sql): object
        {
            if ($sql !== 'SELECT CONNECTION_ID() AS id') {
                throw new \LogicException('Unexpected probe query: '.$sql);
            }
            return (object) ['id' => 11];
        }

        public function select(string $sql): array
        {
            if ($sql !== 'SHOW FULL PROCESSLIST') {
                throw new \LogicException('Unexpected probe query: '.$sql);
            }
            $fromPredicate = in_array('hasStatement', array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);
            if ($fromPredicate) {
                Clock::$current->observations[] = Clock::$current->elapsed();
            }
            return Clock::$current->ready() ? [(object) ['Id' => 22, 'Info' => 'SELECT fixture FOR UPDATE']] : [];
        }
    }

    /** Extract the actual complete assignment, preserving every source byte. */
    function assignment(string $source, string $variable): string
    {
        $tokens = token_get_all($source, TOKEN_PARSE);
        $offset = 0;
        $start = null;
        $opened = false;
        $depth = 0;
        foreach ($tokens as $i => $token) {
            $bytes = is_array($token) ? $token[1] : $token;
            if ($start === null && is_array($token) && $token[0] === T_VARIABLE && $bytes === $variable) {
                $j = $i + 1;
                while (isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                    $j++;
                }
                if (($tokens[$j] ?? null) === '=') {
                    $start = $offset;
                }
            }
            if ($start !== null) {
                if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $opened = true;
                    $depth++;
                } elseif ($token === '}') {
                    $depth--;
                } elseif ($token === ';' && $opened && $depth === 0) {
                    return substr($source, $start, $offset + 1 - $start);
                }
            }
            $offset += strlen($bytes);
        }
        throw new \LogicException('No complete closure assignment: '.$variable);
    }

    function microtime(bool $float = false): float { return Clock::$current->wallTime(); }
    function hrtime(bool $number = false): int { return Clock::$current->monotonic(); }
    function usleep(int $us): void { Clock::$current->sleep($us); }
    function fwrite($stream, string $bytes): int|false { return Clock::write($stream, $bytes); }
}

namespace Tests\Feature {
    function microtime(bool $float = false): float { return \H2Probe\Clock::$current->wallTime(); }
    function hrtime(bool $number = false): int { return \H2Probe\Clock::$current->monotonic(); }
    function usleep(int $us): void { \H2Probe\Clock::$current->sleep($us); }
    function fwrite($stream, string $bytes): int|false { return \H2Probe\Clock::write($stream, $bytes); }
}

namespace Tests\Support {
    function microtime(bool $float = false): float { return \H2Probe\Clock::$current->wallTime(); }
    function hrtime(bool $number = false): int { return \H2Probe\Clock::$current->monotonic(); }
}

namespace H2Probe {
    $input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
    require $input['backend'].'/vendor/autoload.php';
    $source = file_get_contents($input['source']);
    if (hash('sha256', $source) !== $input['sha256']) {
        throw new \LogicException('Source seal mismatch before evaluation.');
    }
    $target = $input['target'];
    $scenario = $input['scenario'];
    $budget = $target === 'revision' ? 10 : ($target === 'blocked' ? 15 : 20);
    $interval = $target === 'revision' ? 150000 : ($target === 'blocked' ? 50000 : 10000);
    $clock = Clock::$current = new Clock;
    $directory = sys_get_temp_dir().'/h21-probe-'.bin2hex(random_bytes(10));
    mkdir($directory, 0700);
    $clock->marker = $directory.'/release';
    if ($scenario === 'forward') {
        $clock->firstSleepNs = ($budget - 1) * 1_000_000_000;
        $clock->sleepJump = 12;
        $clock->readyAt = $clock->firstSleepNs + $interval * 1000;
    } elseif ($scenario === 'backward') {
        $clock->sleepJump = -12;
    } elseif ($scenario === 'success') {
        $clock->readyAt = $interval * 2000;
    } elseif ($scenario === 'immediate') {
        $clock->readyAt = 0;
        file_put_contents($clock->marker, '1');
    } elseif (str_starts_with($scenario, 'boundary_')) {
        $offset = ['boundary_minus' => -1, 'boundary_exact' => 0, 'boundary_plus' => 1][$scenario];
        $clock->initialNs = $budget * 1_000_000_000 + $offset;
        if ($target === 'revision') {
            $clock->initialNs = null;
            $clock->firstSleepNs = $budget * 1_000_000_000 + $offset;
            $clock->readyAt = $budget * 1_000_000_000 - 1;
        } else {
            $clock->readyAt = 0;
        }
    } elseif ($scenario === 'double_after') {
        $clock->initialNs = 14_900_000_000;
        $clock->readyAt = 0;
    } elseif ($scenario === 'early_forward') {
        $clock->initialNs = 4_000_000_000;
        $clock->initialJump = 12;
        $clock->readyAt = 0;
    } elseif ($scenario === 'do_first') {
        $clock->sleepJump = 12;
        $clock->readyAt = $interval * 1000;
    } elseif ($scenario === 'two_waits') {
        $clock->readyAt = 19_000_000_000;
        $clock->firstSleepNs = 19_000_000_000;
    } elseif ($scenario === 'diagnostic_failure') {
        $clock->diagnosticFailure = true;
    }
    $seal = ['source_sha256' => hash('sha256', $source), 'fragment_sha256' => null];
    $signalBytes = null;
    if ($target === 'worker') {
        $fragment = assignment($source, '$wait');
        $signal = assignment($source, '$signal');
        $seal['fragment_sha256'] = hash('sha256', $fragment);
        $seal['signal_sha256'] = hash('sha256', $signal);
        \fwrite(STDERR, 'H2-PROBE-SEALED '.json_encode($seal, JSON_THROW_ON_ERROR).PHP_EOL);
        $marker = static fn (string $name): string => $directory.'/'.$name;
        eval('namespace H2Probe; use Tests\\Support\\MonotonicDeadline; use RuntimeException; use Throwable; '.$signal.' '.$fragment);
        $signal('protocol');
        $signalBytes = file_get_contents($directory.'/protocol');
        $invoke = static fn () => $wait('release');
    } else {
        \fwrite(STDERR, 'H2-PROBE-SEALED '.json_encode($seal, JSON_THROW_ON_ERROR).PHP_EOL);
        require $input['source'];
        \Illuminate\Support\Facades\DB::swap(new DatabaseDouble);
        $class = $target === 'revision' ? \Tests\Feature\ResultRevisionConcurrencyTest::class : \Tests\Feature\VenueOccupancyConcurrencyTest::class;
        $instance = new $class('probe');
        $method = new \ReflectionMethod($class, match ($target) { 'revision' => 'until', 'blocked' => 'waitUntilBlocked', default => 'waitForMarker' });
        $invoke = static function () use ($target, $method, $instance, $clock): void {
            if ($target === 'revision') {
                $method->invoke($instance, static function () use ($clock): bool {
                    $clock->predicates++;
                    return $clock->ready();
                }, 'controlled predicate');
            } else {
                $method->invoke($instance, $target === 'blocked' ? 'for update' : $clock->marker);
            }
        };
    }
    $status = 'satisfied';
    $error = null;
    $phases = [];
    ob_start();
    try {
        $invoke();
        if ($scenario === 'two_waits') {
            $phases[] = $clock->elapsed();
            unlink($clock->marker);
            $clock->readyAt = $clock->elapsed() + 19_000_000_000;
            $clock->firstSleepNs = null;
            $invoke();
            $phases[] = $clock->elapsed() - $phases[0];
        }
    } catch (\Throwable $failure) {
        $error = ['class' => $failure::class, 'message' => $failure->getMessage()];
        $status = $failure instanceof \PHPUnit\Framework\AssertionFailedError || ($failure instanceof \RuntimeException && str_starts_with($failure->getMessage(), 'Timeout esperando la barrera')) ? 'timed_out' : 'error';
    } finally {
        $stdout = ob_get_clean();
        foreach (glob($directory.'/*') as $file) { unlink($file); }
        rmdir($directory);
    }
    $elapsed = $clock->elapsed();
    $expectedStatus = in_array($scenario, ['backward', 'false', 'absent', 'boundary_exact', 'boundary_plus', 'diagnostic_failure'], true) ? 'timed_out' : 'satisfied';
    $passed = $status === $expectedStatus && $stdout === '' && hash_file('sha256', $input['source']) === $input['sha256'];
    if (in_array($scenario, ['backward', 'false', 'absent', 'diagnostic_failure'], true)) {
        $passed = $passed && $elapsed >= $budget * 1_000_000_000 && $elapsed <= $budget * 1_000_000_000 + $interval * 1000;
    } elseif ($scenario === 'forward') {
        $passed = $passed && $elapsed < $budget * 1_000_000_000;
    } elseif ($scenario === 'double_after') {
        $passed = $passed && $elapsed === 15_300_000_000 && $clock->observations === [14_900_000_000, 15_300_000_000];
    } elseif ($scenario === 'do_first') {
        $passed = $passed && $clock->predicates === 2;
    } elseif ($scenario === 'two_waits') {
        $passed = $passed && $phases === [19_000_000_000, 19_000_000_000];
    }
    $result = [...$seal, 'target' => $target, 'scenario' => $scenario, 'status' => $status, 'contract_passed' => $passed,
        'elapsed_ns' => $elapsed, 'wall_elapsed_seconds' => $clock->wall - 1000, 'sleep_count' => count($clock->sleeps),
        'sleeps' => array_values(array_unique($clock->sleeps)), 'predicates' => $clock->predicates, 'observations' => $clock->observations,
        'phases_ns' => $phases, 'signal_bytes' => $signalBytes, 'protocol_stdout' => $stdout, 'error' => $error];
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
    exit($passed ? 0 : 1);
}
H2_DRIVER."\n";

    public static function cases(): iterable
    {
        foreach (['blocked', 'marker', 'worker', 'revision'] as $target) {
            foreach (['forward', 'backward', 'success', 'false', 'immediate', 'boundary_minus', 'boundary_exact', 'boundary_plus', 'diagnostic_failure'] as $scenario) {
                yield $target.' '.$scenario => [$target, $scenario];
            }
        }
        yield 'double PROCESSLIST after deadline D12a' => ['blocked', 'double_after'];
        yield 'while observation after early jump D12d' => ['blocked', 'early_forward'];
        yield 'do while first predicate D12d' => ['revision', 'do_first'];
        yield 'worker independent invocations' => ['worker', 'two_waits'];
        yield 'parent absent marker' => ['marker', 'absent'];
        yield 'worker absent marker' => ['worker', 'absent'];
    }

    private function probe(string $target, string $scenario): array
    {
        $backend = dirname(__DIR__, 2);
        $source = $backend.'/tests/'.match ($target) {
            'revision' => 'Feature/ResultRevisionConcurrencyTest.php',
            'worker' => 'Support/VenueOccupancyRaceWorker.php',
            default => 'Feature/VenueOccupancyConcurrencyTest.php',
        };
        $input = ['backend' => $backend, 'source' => $source, 'sha256' => hash_file('sha256', $source),
            'target' => $target, 'scenario' => $scenario];
        $process = new Process([PHP_BINARY, '-r', self::DRIVER, json_encode($input, JSON_THROW_ON_ERROR)], $backend, timeout: 30);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $result = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($input['sha256'], $result['source_sha256']);
        $this->assertTrue($result['contract_passed']);
        $this->assertSame('', $result['protocol_stdout']);
        $this->assertStringContainsString('H2-PROBE-SEALED ', $process->getErrorOutput());

        return [$result, $process->getErrorOutput()];
    }

    #[DataProvider('cases')]
    public function test_actual_helpers_and_extracted_worker_closure(string $target, string $scenario): void
    {
        [$result, $stderr] = $this->probe($target, $scenario);
        if ($target === 'worker') {
            $this->assertSame('1', $result['signal_bytes']);
            $this->assertSame(64, strlen($result['fragment_sha256']));
            $this->assertSame(64, strlen($result['signal_sha256']));
        }
        if ($scenario === 'double_after') {
            $this->assertSame([14_900_000_000, 15_300_000_000], $result['observations']);
            $this->assertSame([400000], $result['sleeps']);
        }
        if ($scenario === 'early_forward') {
            $this->assertSame([4_000_000_000, 4_400_000_000], $result['observations']);
        }
        if ($target === 'revision' && $scenario === 'immediate') {
            $this->assertSame(1, $result['predicates']);
            $this->assertSame(0, $result['sleep_count']);
        }
        if ($target === 'revision' && in_array($scenario, ['boundary_exact', 'boundary_plus'], true)) {
            $this->assertSame(1, $result['predicates'], 'do/while must evaluate the first predicate.');
        }
        if ($target !== 'blocked' && in_array($scenario, ['boundary_exact', 'boundary_plus'], true)) {
            $this->assertSame('timed_out', $result['status']);
        }
        if ($scenario === 'two_waits') {
            $this->assertSame([19_000_000_000, 19_000_000_000], $result['phases_ns']);
        }
        if ($scenario === 'diagnostic_failure') {
            $this->assertSame('timed_out', $result['status']);
            $this->assertStringContainsString('H2-RECORDER-FAILURE', $stderr);
            $this->assertStringNotContainsString('Controlled diagnostic write failure', $result['error']['message']);
            $this->assertSame($target === 'worker' ? \RuntimeException::class : AssertionFailedError::class, $result['error']['class']);
        } else {
            $this->assertStringNotContainsString('H2-RECORDER-FAILURE', $stderr);
        }
    }

    public function test_a_terminated_worker_does_not_bypass_the_marker_predicate(): void
    {
        $terminated = new Process([PHP_BINARY, '-r', 'exit(0);'], timeout: 30);
        $this->assertSame(0, $terminated->run());
        $this->assertFalse($terminated->isRunning());
        [$result] = $this->probe('marker', 'absent');
        $this->assertSame('timed_out', $result['status']);
        $this->assertSame(20_000_000_000, $result['elapsed_ns']);
    }

    public function test_probes_do_not_install_clock_providers_in_the_physical_test_process(): void
    {
        foreach (['Tests\\Feature\\microtime', 'Tests\\Feature\\hrtime', 'Tests\\Feature\\usleep',
            'Tests\\Support\\hrtime', 'Tests\\Support\\microtime', 'H2Probe\\microtime'] as $function) {
            $this->assertFalse(function_exists($function));
        }
        $this->probe('worker', 'success');
        $this->assertFalse(function_exists('Tests\\Support\\hrtime'));
        $this->assertFalse(function_exists('Tests\\Feature\\microtime'));
    }

    public function test_each_probe_starts_with_fresh_clock_and_protocol_state(): void
    {
        [$first] = $this->probe('revision', 'forward');
        $this->probe('revision', 'backward');
        [$again] = $this->probe('revision', 'forward');
        foreach (['status', 'elapsed_ns', 'wall_elapsed_seconds', 'predicates', 'sleep_count', 'observations'] as $key) {
            $this->assertSame($first[$key], $again[$key]);
        }
    }
}
