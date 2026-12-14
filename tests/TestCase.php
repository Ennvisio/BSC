<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Some controllers call set_time_limit(300) for long imports. In a test
     * that limit would then apply to the rest of the whole suite run and stop
     * it after five minutes, so it is lifted again after every test.
     */
    protected function tearDown(): void
    {
        parent::tearDown();
        set_time_limit(0);
    }
}
