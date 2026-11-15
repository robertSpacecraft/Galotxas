<?php

use PHPUnit\Event\Facade;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Event\Test\Prepared;
use PHPUnit\Event\Test\PreparedSubscriber;

/** Opt-in diagnostic bootstrap; does not change memory limits. */
require dirname(__DIR__).'/bootstrap.php';

Facade::instance()->registerSubscriber(new class implements PreparedSubscriber
{
    public function notify(Prepared $event): void
    {
        fwrite(STDOUT, 'MEMORY '.json_encode([
            'phase' => 'prepared', 'test' => $event->test()->id(),
            'used' => memory_get_usage(), 'allocated' => memory_get_usage(true),
            'peak' => memory_get_peak_usage(true), 'gc' => gc_status(),
        ], JSON_THROW_ON_ERROR).PHP_EOL);
    }
});
Facade::instance()->registerSubscriber(new class implements FinishedSubscriber
{
    public function notify(Finished $event): void
    {
        $before = memory_get_usage();
        $collected = defined('GALOTXAS_MEMORY_PROFILE_GC') ? gc_collect_cycles() : null;
        fwrite(STDOUT, 'MEMORY '.json_encode([
            'phase' => 'finished', 'test' => $event->test()->id(),
            'before_gc' => $before, 'forced_collected' => $collected,
            'used' => memory_get_usage(), 'allocated' => memory_get_usage(true),
            'peak' => memory_get_peak_usage(true), 'gc' => gc_status(),
        ], JSON_THROW_ON_ERROR).PHP_EOL);
    }
});
register_shutdown_function(static function (): void {
    fwrite(STDOUT, 'MEMORY '.json_encode([
        'phase' => 'shutdown', 'used' => memory_get_usage(),
        'allocated' => memory_get_usage(true), 'peak' => memory_get_peak_usage(true),
        'gc' => gc_status(), 'last_error' => error_get_last(),
    ], JSON_THROW_ON_ERROR).PHP_EOL);
});
