<?php

namespace Tests\Unit;

use Illuminate\Database\Events\QueryExecuted;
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
        public array $predicateTimes = [];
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
            $this->advanceInitial();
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

    function significant(array $tokens): array
    {
        return array_values(array_filter($tokens, static fn ($t) => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    }

    function named($token): bool
    {
        return is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true);
    }

    /** Single unbracketed namespace and single imports, as used by the workers. */
    function sourceContext(string $source): array
    {
        $tokens = significant(token_get_all($source));
        $context = ['namespace' => '', 'strict' => 0, 'imports' => ['class' => [], 'function' => [], 'const' => []], 'declarations' => []];
        $depth = 0; $seenNamespace = false;
        foreach ($tokens as $i => $token) {
            if ($depth === 0 && is_array($token) && $token[0] === T_NAMESPACE) {
                if ($seenNamespace || ! named($tokens[$i + 1] ?? null) || ($tokens[$i + 2] ?? null) !== ';') {
                    throw new \LogicException('Unsupported namespace syntax.');
                }
                $context['namespace'] = $tokens[$i + 1][1];
                $seenNamespace = true;
            }
            if ($depth === 0 && is_array($token) && $token[0] === T_DECLARE) {
                $statement = '';
                for ($j = $i; isset($tokens[$j]); $j++) {
                    $statement .= is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
                    if ($tokens[$j] === ';') { break; }
                }
                if (! preg_match('/\Adeclare\(strict_types=([01])\);\z/', $statement, $match)) {
                    throw new \LogicException('Unsupported declare directive.');
                }
                $context['strict'] = (int) $match[1];
            }
            if ($depth === 0 && is_array($token) && $token[0] === T_USE && ($tokens[$i + 1] ?? null) !== '(') {
                $j = $i + 1; $kind = 'class';
                if (is_array($tokens[$j] ?? null) && in_array($tokens[$j][0], [T_FUNCTION, T_CONST], true)) {
                    $kind = $tokens[$j++][0] === T_FUNCTION ? 'function' : 'const';
                }
                if (! named($tokens[$j] ?? null) || $tokens[$j][0] === T_NAME_RELATIVE) {
                    throw new \LogicException('Unsupported namespace import.');
                }
                $fq = ltrim($tokens[$j++][1], '\\');
                $alias = substr($fq, strrpos('\\'.$fq, '\\'));
                if (is_array($tokens[$j] ?? null) && $tokens[$j][0] === T_AS) {
                    $j++;
                    if (! is_array($tokens[$j] ?? null) || $tokens[$j][0] !== T_STRING) {
                        throw new \LogicException('Unsupported import alias.');
                    }
                    $alias = $tokens[$j++][1];
                }
                if (($tokens[$j] ?? null) !== ';') {
                    throw new \LogicException('Unsupported namespace import: groups and comma lists are not supported.');
                }
                $key = $kind === 'const' ? $alias : strtolower($alias);
                if (isset($context['imports'][$kind][$key])) {
                    throw new \LogicException('Duplicate import alias: '.$alias);
                }
                if ($kind === 'function' && in_array(strtolower($alias), ['microtime', 'hrtime', 'usleep', 'fwrite'], true)) {
                    throw new \LogicException('Import collides with controlled function: '.$alias);
                }
                $context['imports'][$kind][$key] = ['name' => $fq, 'alias' => $alias];
                $statement = '';
                for ($k = $i; $k <= $j; $k++) { $statement .= (is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k]).' '; }
                $context['declarations'][] = trim($statement);
            }
            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $depth++; }
            elseif ($token === '}') { $depth--; }
        }
        return $context;
    }

    /** Identify named class positions without rewriting the executable fragment. */
    function classPositions(array $tokens): array
    {
        $positions = [];
        foreach ($tokens as $i => $token) {
            if (! is_array($token)) { continue; }
            if ($token[0] === T_ATTRIBUTE || in_array($token[0], [T_INTERFACE, T_TRAIT, T_ENUM], true) || ($token[0] === T_CLASS && (! is_array($tokens[$i - 1] ?? null) || $tokens[$i - 1][0] !== T_DOUBLE_COLON))) {
                throw new \LogicException('Unsupported declaration or attribute in fragment.');
            }
            if (in_array($token[0], [T_NEW, T_INSTANCEOF], true)) {
                if (! named($tokens[$i + 1] ?? null)) { throw new \LogicException('Unsupported dynamic or anonymous class.'); }
                $positions[$i + 1] = true;
            }
            if ($token[0] === T_DOUBLE_COLON) {
                if (named($tokens[$i - 1] ?? null)) { $positions[$i - 1] = true; }
                elseif (! is_array($tokens[$i - 1] ?? null) || $tokens[$i - 1][0] !== T_VARIABLE) { throw new \LogicException('Unsupported class scope expression.'); }
            }
            if ($token[0] === T_CATCH) {
                for ($j = $i + 2; isset($tokens[$j]) && $tokens[$j] !== ')'; $j++) {
                    if (named($tokens[$j])) { $positions[$j] = true; }
                }
            }
            if (! in_array($token[0], [T_FUNCTION, T_FN], true)) { continue; }
            $j = $i + 1;
            if (($tokens[$j] ?? null) !== '(') { throw new \LogicException('Unsupported named or reference-returning function.'); }
            $depth = 1; $pastVariable = false;
            for ($j++; isset($tokens[$j]); $j++) {
                $t = $tokens[$j];
                if ($t === '(') { $depth++; }
                elseif ($t === ')') { $depth--; if ($depth === 0) { break; } }
                if ($depth === 1 && $t === ',') { $pastVariable = false; }
                if ($depth === 1 && is_array($t) && $t[0] === T_VARIABLE) { $pastVariable = true; }
                if ($depth === 1 && ! $pastVariable && named($t)) { $positions[$j] = true; }
            }
            $j++;
            if (is_array($tokens[$j] ?? null) && $tokens[$j][0] === T_USE) {
                $j += 2;
                while (isset($tokens[$j]) && $tokens[$j] !== ')') { $j++; }
                $j++;
            }
            if (($tokens[$j] ?? null) === ':') {
                for ($j++; isset($tokens[$j]) && $tokens[$j] !== '{' && (! is_array($tokens[$j]) || $tokens[$j][0] !== T_DOUBLE_ARROW); $j++) {
                    if ($tokens[$j] === '(' || $tokens[$j] === ')') { throw new \LogicException('Unsupported composite return type.'); }
                    if (named($tokens[$j])) { $positions[$j] = true; }
                }
            }
        }
        return $positions;
    }

    function existsSymbol(string $kind, string $name): bool
    {
        return match ($kind) {
            'class' => class_exists($name) || interface_exists($name) || enum_exists($name),
            'function' => function_exists($name),
            'const' => defined($name),
        };
    }

    function wrapper(string $source, array $fragments, string $return, bool $expression = false): array
    {
        $context = sourceContext($source);
        $bridges = []; $bindings = [];
        $nativeTypes = ['int','float','string','bool','array','object','callable','iterable','void','mixed','never','null','true','false'];
        foreach ($fragments as $fragment) {
            if (! str_contains($source, $fragment)) { throw new \LogicException('Fragment is not present verbatim in its sealed source.'); }
            $tokens = significant(token_get_all('<?php '.$fragment.';', TOKEN_PARSE));
            $classes = classPositions($tokens);
            foreach ($tokens as $i => $token) {
                if (! named($token)) { continue; }
                $name = $token[1]; $previous = $tokens[$i - 1] ?? null; $next = $tokens[$i + 1] ?? null;
                $previousId = is_array($previous) ? $previous[0] : $previous;
                if ($token[0] === T_NAME_RELATIVE) { throw new \LogicException('Unsupported namespace-relative name: '.$name); }
                if (in_array(strtolower($name), ['self','parent','static'], true)) { throw new \LogicException('Unsupported class-bound name: '.$name); }
                if (in_array(strtolower($name), $nativeTypes, true)) { continue; }
                if (isset($classes[$i])) { $kind = 'class'; }
                elseif (in_array($previousId, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true) || $next === ':') { continue; }
                elseif ($next === '(') { $kind = 'function'; }
                else { $kind = 'const'; }
                $parts = explode('\\', ltrim($name, '\\')); $head = $parts[0];
                $fully = str_starts_with($name, '\\');
                $own = count($parts) === 1 ? ($context['imports'][$kind][$kind === 'const' ? $head : strtolower($head)] ?? null) : null;
                $classImport = $context['imports']['class'][strtolower($head)] ?? null;
                $import = $own ?? (($kind === 'class' || count($parts) > 1) ? $classImport : null);
                if ($fully) { $fq = ltrim($name, '\\'); }
                elseif ($import !== null) { $fq = $import['name'].(count($parts) > 1 ? '\\'.implode('\\', array_slice($parts, 1)) : ''); }
                else {
                    $fq = ($context['namespace'] !== '' ? $context['namespace'].'\\' : '').$name;
                    if ($kind !== 'class' && count($parts) === 1 && ! existsSymbol($kind, $fq)) { $fq = $name; }
                }
                if (! existsSymbol($kind, $fq)) { throw new \LogicException('Unresolved '.$kind.' symbol: '.$fq); }
                $bindings[] = ['kind' => $kind, 'spelling' => $name, 'resolved' => $fq, 'source_import' => $import !== null && ! $fully];
                if (! $fully && $import === null && ($kind === 'class' || count($parts) > 1)) {
                    $prefix = count($parts) > 1 ? substr($fq, 0, -(strlen(implode('\\', array_slice($parts, 1))) + 1)) : $fq;
                    $key = 'class:'.strtolower($head);
                    $bridge = 'use \\'.$prefix.' as '.$head.';';
                } elseif (! $fully && $import === null && $kind !== 'class' && str_contains($fq, '\\')) {
                    $key = $kind.':'.($kind === 'const' ? $head : strtolower($head));
                    $bridge = 'use '.$kind.' \\'.$fq.' as '.$head.';';
                } else { continue; }
                if (isset($bridges[$key]) && $bridges[$key] !== $bridge) { throw new \LogicException('Conflicting derived binding: '.$head); }
                $bridges[$key] = $bridge;
            }
        }
        $ns = 'H2Fragment_'.substr(hash('sha256', $source.implode('', $fragments)), 0, 24);
        if (function_exists($ns.'\\microtime')) { throw new \LogicException('Wrapper namespace already evaluated.'); }
        $shims = 'function microtime(bool $float=false): float { return \\H2Probe\\Clock::$current->wallTime(); }'
            .'function hrtime(bool $number=false): int { return \\H2Probe\\Clock::$current->monotonic(); }'
            .'function usleep(int $us): void { \\H2Probe\\Clock::$current->sleep($us); }'
            .'function fwrite($stream,string $bytes): int|false { return \\H2Probe\\Clock::write($stream,$bytes); }';
        $body = $expression ? 'return '.$fragments[0].';' : implode("\n", $fragments)."\nreturn ".$return.';';
        $code = 'declare(strict_types='.$context['strict'].'); namespace '.$ns.';'.implode("\n", $context['declarations'])."\n".implode("\n", $bridges)."\n".$shims."\n".$body;
        token_get_all('<?php '.$code, TOKEN_PARSE);
        return ['source_sha256' => hash('sha256', $source), 'fragment_hashes' => array_map(static fn ($f) => hash('sha256', $f), $fragments),
            'fragments' => $fragments, 'context' => $context, 'derived_bindings' => array_values($bridges), 'resolved_symbols' => $bindings,
            'wrapper' => $code, 'wrapper_sha256' => hash('sha256', $code)];
    }

    function listener(string $source): string
    {
        $tokens = token_get_all($source, TOKEN_PARSE); $offset = 0; $start = null; $depth = 0; $opened = false;
        foreach ($tokens as $token) {
            $bytes = is_array($token) ? $token[1] : $token;
            if ($start === null && is_array($token) && $token[0] === T_FUNCTION) { $start = $offset; }
            if ($start !== null) {
                if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $depth++; $opened = true; }
                elseif ($token === '}' && --$depth === 0 && $opened) { return substr($source, $start, $offset + 1 - $start); }
            }
            $offset += strlen($bytes);
        }
        throw new \LogicException('No anonymous listener found.');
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
    $source = $input['source_text'] ?? file_get_contents($input['source']);
    if (hash('sha256', $source) !== $input['sha256']) {
        throw new \LogicException('Source seal mismatch before evaluation.');
    }
    if (($input['mode'] ?? null) === 'wrapper_test') {
        try {
            $expression = ($input['fixture'] ?? '') === 'listener';
            $fragment = $expression ? listener($source) : assignment($source, '$probe');
            $seal = wrapper($source, [$fragment], '$probe', $expression);
            \fwrite(STDERR, 'H2-PROBE-SEALED '.json_encode($seal, JSON_THROW_ON_ERROR).PHP_EOL);
            $directory = 'unused';
            $discovered = true;
            $captured = 'abcd';
            $callback = eval($seal['wrapper']);
            $reflection = new \ReflectionFunction($callback);
            $type = $reflection->getParameters()[0]->getType()->getName();
            $event = (new \ReflectionClass($type))->newInstanceWithoutConstructor();
            $value = $callback($event);
            $rejected = false;
            try { $callback(new \stdClass); } catch (\TypeError) { $rejected = true; }
            echo json_encode([...$seal, 'status' => 'wrapper_ok', 'parameter_type' => $type,
                'return_type' => (string) $reflection->getReturnType(), 'value' => $value,
                'returned_event' => $value === $event, 'rejects_wrong_type' => $rejected], JSON_THROW_ON_ERROR).PHP_EOL;
            exit(0);
        } catch (\Throwable $failure) {
            echo json_encode(['status' => 'wrapper_error', 'source_sha256' => hash('sha256', $source),
                'error' => ['class' => $failure::class, 'message' => $failure->getMessage()]], JSON_THROW_ON_ERROR).PHP_EOL;
            exit(2);
        }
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
    } elseif ($scenario === 'deadline_elapsed') {
        $clock->initialNs = $budget * 1_000_000_000;
        $clock->readyAt = $target === 'blocked' ? 0 : null;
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
        $seal += wrapper($source, [$signal, $fragment], '[$signal, $wait]');
        \fwrite(STDERR, 'H2-PROBE-SEALED '.json_encode($seal, JSON_THROW_ON_ERROR).PHP_EOL);
        $marker = static fn (string $name): string => $directory.'/'.$name;
        [$signal, $wait] = eval($seal['wrapper']);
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
                    $ready = $clock->ready();
                    $clock->predicateTimes[] = $clock->elapsed();
                    return $ready;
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
    $expectedStatus = in_array($scenario, ['backward', 'false', 'absent', 'boundary_exact', 'boundary_plus', 'diagnostic_failure', 'deadline_elapsed'], true) ? 'timed_out' : 'satisfied';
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
    } elseif ($scenario === 'deadline_elapsed') {
        $passed = $passed && ($target === 'blocked' ? $clock->observations === [] : $clock->predicateTimes === [10_000_000_000]);
    }
    $result = [...$seal, 'target' => $target, 'scenario' => $scenario, 'status' => $status, 'contract_passed' => $passed,
        'elapsed_ns' => $elapsed, 'wall_elapsed_seconds' => $clock->wall - 1000, 'sleep_count' => count($clock->sleeps),
        'sleeps' => array_values(array_unique($clock->sleeps)), 'predicates' => $clock->predicates, 'predicate_times_ns' => $clock->predicateTimes, 'observations' => $clock->observations,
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
        yield 'while has no observations at an elapsed deadline' => ['blocked', 'deadline_elapsed'];
        yield 'do while observes once at an elapsed deadline' => ['revision', 'deadline_elapsed'];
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

        // A sealed wrapper contains diagnostic literals; only emitted records count.
        return [$result, preg_replace('/^H2-PROBE-SEALED .*\R/m', '', $process->getErrorOutput())];
    }

    #[DataProvider('cases')]
    public function test_actual_helpers_and_extracted_worker_closure(string $target, string $scenario): void
    {
        [$result, $stderr] = $this->probe($target, $scenario);
        if ($target === 'worker') {
            $this->assertSame('1', $result['signal_bytes']);
            $this->assertSame(64, strlen($result['fragment_sha256']));
            $this->assertSame(64, strlen($result['signal_sha256']));
            $this->assertContains('use \\Throwable as Throwable;', $result['derived_bindings']);
            $this->assertArrayNotHasKey('throwable', $result['context']['imports']['class']);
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
        if ($target === 'blocked' && in_array($scenario, ['boundary_exact', 'boundary_plus'], true)) {
            $this->assertSame([], $result['observations'], 'while must not evaluate PROCESSLIST once its deadline is reached.');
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
        if ($scenario === 'deadline_elapsed') {
            $this->assertSame([], $result['observations']);
            $this->assertSame($target === 'blocked' ? 0 : 1, $result['predicates']);
            $this->assertSame($target === 'blocked' ? [] : [10_000_000_000], $result['predicate_times_ns']);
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

    public function test_an_absent_marker_times_out_without_a_worker_liveness_condition(): void
    {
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

    private function wrapperProbe(?string $source = null, string $fixture = 'assignment', int $exit = 0): array
    {
        $backend = dirname(__DIR__, 2);
        $path = $backend.'/tests/Support/ParticipantDeletionRaceWorker.php';
        $input = ['backend' => $backend, 'source' => $path, 'mode' => 'wrapper_test', 'fixture' => $fixture,
            'sha256' => $source === null ? hash_file('sha256', $path) : hash('sha256', $source)];
        if ($source !== null) {
            $input['source_text'] = $source;
        }
        $process = new Process([PHP_BINARY, '-r', self::DRIVER, json_encode($input, JSON_THROW_ON_ERROR)], $backend, timeout: 30);
        $process->run();
        $this->assertSame($exit, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $result = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($input['sha256'], $result['source_sha256']);
        if ($exit === 0) {
            $this->assertSame('wrapper_ok', $result['status']);
            $this->assertTrue($result['rejects_wrong_type']);
            $this->assertSame(hash('sha256', $result['wrapper']), $result['wrapper_sha256']);
            foreach ($result['fragments'] as $i => $fragment) {
                $this->assertStringContainsString($fragment, $source ?? file_get_contents($path));
                $this->assertStringContainsString($fragment, $result['wrapper']);
                $this->assertSame(hash('sha256', $fragment), $result['fragment_hashes'][$i]);
            }
        } else {
            $this->assertSame('wrapper_error', $result['status']);
            $this->assertSame(\LogicException::class, $result['error']['class']);
        }
        fwrite(STDERR, "\nH2-WRAPPER-EVIDENCE ".json_encode(['source' => $source ?? file_get_contents($path),
            'driver_sha256' => hash('sha256', self::DRIVER), 'result' => $result], JSON_THROW_ON_ERROR)."\n");

        return $result;
    }

    public function test_real_query_listener_preserves_its_imported_parameter_type(): void
    {
        // The real callback returns immediately; no database or sporting operation runs.
        $result = $this->wrapperProbe(fixture: 'listener');
        $this->assertSame(QueryExecuted::class, $result['parameter_type']);
        $this->assertSame('void', $result['return_type']);
        $this->assertNull($result['value']);
        $this->assertSame('Illuminate\\Database\\Events\\QueryExecuted', $result['context']['imports']['class']['queryexecuted']['name']);
        $this->assertArrayNotHasKey('directory', $result['context']['imports']['class']);
    }

    private static function aliasFixture(): string
    {
        return <<<'PHP'
<?php
declare(strict_types=1);
use Illuminate\Database\Events\QueryExecuted as Event;
use function strlen as bytes;
use const PHP_VERSION as Version;
$probe = static function (Event $event) use ($captured): array {
    try { throw new RuntimeException('fixture'); }
    catch (Throwable $caught) { return [$event::class, bytes($captured), Version, $caught::class]; }
};
PHP;
    }

    public function test_aliases_functions_constants_captures_and_throwable_keep_source_resolution(): void
    {
        $result = $this->wrapperProbe(self::aliasFixture());
        $this->assertSame([QueryExecuted::class, 4, PHP_VERSION, \RuntimeException::class], $result['value']);
        $this->assertCount(1, $result['context']['imports']['class']);
        $this->assertSame('Event', $result['context']['imports']['class']['event']['alias']);
        $this->assertContains('use \\Throwable as Throwable;', $result['derived_bindings']);
        $this->assertContains('use \\RuntimeException as RuntimeException;', $result['derived_bindings']);
    }

    public function test_imports_resolve_typed_returns_and_a_named_source_namespace(): void
    {
        $source = <<<'PHP'
<?php
namespace H2WrapperFixture;
use Illuminate\Database\Events\QueryExecuted as Event;
$probe = static function (?Event $event): Event { return $event; };
PHP;
        $result = $this->wrapperProbe($source);
        $this->assertSame(QueryExecuted::class, $result['return_type']);
        $this->assertTrue($result['returned_event']);
    }

    public static function incompatibleWrappers(): iterable
    {
        $fixture = self::aliasFixture();
        yield 'grouped imports' => [str_replace('use Illuminate\\Database\\Events\\QueryExecuted as Event;', 'use Illuminate\\Database\\Events\\{QueryExecuted as Event};', $fixture), 'Unsupported namespace import'];
        yield 'unknown signature class' => [str_replace('(Event $event)', '(MissingEvent $event)', $fixture), 'Unresolved class symbol: MissingEvent'];
        yield 'unknown catch class' => [str_replace('catch (Throwable', 'catch (MissingFailure', $fixture), 'Unresolved class symbol: MissingFailure'];
        yield 'clock import collision' => [str_replace('use function strlen as bytes;', 'use function strlen as microtime;', $fixture), 'Import collides with controlled function'];
        yield 'dynamic class' => [str_replace("new RuntimeException('fixture')", 'new $captured', $fixture), 'Unsupported dynamic or anonymous class'];
        yield 'namespace relative name' => [str_replace('catch (Throwable', 'catch (namespace\\Throwable', $fixture), 'Unsupported namespace-relative name'];
        yield 'bracketed namespace' => [str_replace('<?php', '<?php namespace Fixture {', $fixture).'}', 'Unsupported namespace syntax'];
        yield 'duplicate aliases' => [str_replace('use function strlen as bytes;', 'use Throwable as Event;', $fixture), 'Duplicate import alias'];
    }

    #[DataProvider('incompatibleWrappers')]
    public function test_incompatible_wrappers_fail_explicitly(string $source, string $message): void
    {
        $result = $this->wrapperProbe($source, exit: 2);
        $this->assertStringContainsString($message, $result['error']['message']);
    }

    public function test_wrapper_symbols_and_failures_do_not_contaminate_other_processes(): void
    {
        $first = $this->wrapperProbe(self::aliasFixture());
        $this->wrapperProbe(str_replace('catch (Throwable', 'catch (MissingFailure', self::aliasFixture()), exit: 2);
        $again = $this->wrapperProbe(self::aliasFixture());
        $this->assertSame($first, $again);
        $this->assertFalse(function_exists($first['context']['namespace'].'\\bytes'));
        $this->assertFalse(function_exists('H2Fragment_'.substr(hash('sha256', self::aliasFixture().implode('', $first['fragments'])), 0, 24).'\\microtime'));
    }
}
