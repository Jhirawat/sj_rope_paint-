<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        $db = $app->make('db')->connection();
        if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('Tests only run on an in-memory SQLite database, never on a real one.');
        }
        // The reports use this MySQL function; SQLite has no such name.
        $db->getPdo()->sqliteCreateFunction('DATE_FORMAT', fn ($date, $format) => $date === null ? null
            : date(strtr($format, ['%Y' => 'Y', '%m' => 'm', '%d' => 'd', '%H' => 'H', '%i' => 'i']), strtotime($date)), 2);

        return $app;
    }
}
