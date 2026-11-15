<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            // Long suites otherwise retain cyclic application/ORM garbage until
            // the automatic GC threshold, competing with temporary image buffers.
            gc_collect_cycles();
            gc_mem_caches();
        }
    }
}
