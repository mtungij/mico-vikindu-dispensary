<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;
use Tests\Support\IsolatedDatabase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        if (! $app->environment('testing')) {
            throw new RuntimeException('Refusing to use a non-testing Laravel environment.');
        }

        IsolatedDatabase::verify($app['db']->connection());

        return $app;
    }
}
