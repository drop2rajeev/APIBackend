<?php

declare(strict_types=1);

namespace Tests;

use Database\Seeders\ApplicationDataSeeder;
use Illuminate\Database\Seeder;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Test databases get only the Automated System accounts (id 1) of ApplicationDataSeeder, without its prompt or the development users.
 */
final class SystemAccountsSeeder extends Seeder
{
    public function run(): void
    {
        (new ApplicationDataSeeder)->defaultAdminAndUser(withDevelopmentUsers: false);
    }
}
