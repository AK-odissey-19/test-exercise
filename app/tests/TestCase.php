<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        // Tests refresh the database. On a server database they must never reach the dev one.
        if ($app['config']['database.default'] !== 'sqlite') {
            $app['config']->set('database.connections.'.$app['config']['database.default'].'.database', 'northbank_test');
        }

        return $app;
    }
}
