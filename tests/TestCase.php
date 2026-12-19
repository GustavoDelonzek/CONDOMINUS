<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Safety net: RefreshDatabase wipes the database, so refuse to boot tests against a
     * non-test one (e.g. when `php artisan config:cache` left the dev config cached).
     * Runs right after the app boots and before traits like RefreshDatabase are set up.
     */
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        $database = (string) config('database.connections.'.config('database.default').'.database');

        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Refusing to run tests against database [{$database}]: its name must end with _test.");
        }
    }
}
