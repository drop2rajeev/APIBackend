<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Base of every test; RefreshDatabase seeds the System accounts (id 1) once after rebuilding the schema, like a seeded install.
 */
abstract class TestCase extends BaseTestCase
{
    protected bool $seed = true;

    protected string $seeder = SystemAccountsSeeder::class;
}
