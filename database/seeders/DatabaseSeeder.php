<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Entry point of db:seed and migrate:fresh --seed; seeds only the application's default data.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(ApplicationDataSeeder::class);

        // User::factory(10)->create();
    }
}
