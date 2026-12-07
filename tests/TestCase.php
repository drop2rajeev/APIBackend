<?php

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use LogicException;

abstract class TestCase extends BaseTestCase
{
    /** Tests run on the dev DB (phpunit.xml keeps .env's connection): only DatabaseTransactions, which rolls back, is allowed. */
    protected function setUpTraits()
    {
        if (array_intersect([RefreshDatabase::class, DatabaseMigrations::class, DatabaseTruncation::class], class_uses_recursive(static::class)) !== []) {
            throw new LogicException('Tests share the dev DB: use DatabaseTransactions, never RefreshDatabase / DatabaseMigrations / DatabaseTruncation.');
        }

        return parent::setUpTraits();
    }
}
