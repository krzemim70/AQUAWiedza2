<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    private static int $testsSinceGc = 0;

    protected function tearDown(): void
    {
        parent::tearDown();

        if (++self::$testsSinceGc >= 25) {
            self::$testsSinceGc = 0;
            gc_collect_cycles();
            gc_mem_caches();
        }
    }
}
