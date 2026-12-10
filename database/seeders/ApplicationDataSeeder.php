<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Admin;
use App\Models\Country;
use App\Models\Currency;
use App\Models\Plan;
use App\Models\Template;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Default data of every install, one method per dataset; only missing rows are added, so admin edits are never overwritten.
 */
class ApplicationDataSeeder extends Seeder
{
    /** Paid tiers: monthly price (INR) and limits; NULL limit = unlimited. */
    private const TIERS = [
        'Base' => ['monthly_price' => 499, 'max_users' => 2, 'max_warehouses' => 1],
        'Silver' => ['monthly_price' => 999, 'max_users' => 5, 'max_warehouses' => 3],
        'Platinum' => ['monthly_price' => 1999, 'max_users' => null, 'max_warehouses' => null],
    ];

    /** Months sold => discount on the monthly price, so longer is cheaper per month. */
    private const DURATIONS = [1 => 0, 3 => 0.05, 6 => 0.10, 12 => 0.20, 24 => 0.30, 48 => 0.40];

    public function run(): void
    {
        // Accounts first: on a fresh database the Automated System takes id 1, which every created_by / updated_by defaults to.
        $methods = [
            'defaultAdminAndUser' => 'Default admin + user: Automated System (id 1) and the development users',
            'currencies' => 'Currencies (INR)',
            'countries' => 'Countries (India)',
            'plans' => 'Plans & prices + free trial',
            'templates' => 'Platform document templates (tax invoice, credit note)',
        ];

        // Type method names, comma-separated (e.g. "plans"); --no-interaction and DatabaseSeeder keep "all".
        $chosen = $this->command?->choice('Which default data to seed?', ['all' => 'every dataset', ...$methods], default: 'all', multiple: true) ?? ['all'];

        foreach (in_array('all', $chosen, true) ? $methods : array_intersect_key($methods, array_flip($chosen)) as $method => $label) {
            $this->{$method}();
            $this->command?->info("Seeded: {$label}");
        }
    }

    /**
     * Every seeded person, written to admins and users alike (same fields in every row; each table keeps the ones it has); the first is the Automated System, so it is id 1.
     *
     * @throws RuntimeException when the Automated System did not get id 1 (the table was not empty)
     */
    public function defaultAdminAndUser(bool $withDevelopmentUsers = true): void
    {
        $users = [
            // 1st, always: runs jobs, sign-ups, seeders and the console; never signs in (random unknown password, email never verified, admin inactive).
            [
                'name' => 'Automated System',
                'email' => 'system@system.invalid',
                'phone' => null,
                'password' => Hash::make(Str::random(64)),
                'email_verified_at' => null,
                'is_active' => false,
                'date_of_birth' => now()->toDateString(),
                'anniversary' => now()->toDateString(),
                'gender' => 'male',
            ],
            // DEVELOPMENT ONLY — FINAL AUDIT: remove every user below (hard-coded passwords) before the application goes live; add more here while developing.
            [
                'name' => 'Rajeev Gupta',
                'email' => 'drop2rajeev@gmail.com',
                'phone' => '+918804809613',
                'password' => Hash::make('Test@1234R'),
                'email_verified_at' => now(),
                'is_active' => true,
                'date_of_birth' => '1995-06-09',
                'anniversary' => '2020-12-11',
                'gender' => 'male',
            ],
        ];
        if (! $withDevelopmentUsers) {
            $users = [$users[0]];
        }

        foreach ([Admin::class, User::class] as $model) {
            $columns = array_flip(Schema::getColumnListing((new $model)->getTable()));
            $this->insertMissingRows($model, ['email'], array_map(static fn (array $user): array => array_intersect_key($user, $columns), $users));

            $automatedSystemId = $model::query()->where('email', $users[0]['email'])->value((new $model)->getKeyName());
            throw_unless($automatedSystemId === $model::AUTOMATED_SYSTEM_ID, RuntimeException::class, class_basename($model)." Automated System is id {$automatedSystemId}, not ".$model::AUTOMATED_SYSTEM_ID.': run php artisan migrate:fresh --seed on an empty database.');
        }
    }

    public function currencies(): void
    {
        $this->insertMissingRows(Currency::class, ['currency_code'], [
            ['currency_code' => 'INR', 'name' => 'Indian Rupee', 'symbol' => '₹'],
        ]);
    }

    public function countries(): void
    {
        $this->insertMissingRows(Country::class, ['country_code'], [
            ['country_code' => 'IN', 'name' => 'India', 'phone_code' => '+91'],
        ]);
    }

    /** The free trial (30 days, Silver limits) and every tier × duration. */
    public function plans(): void
    {
        // Keyed on is_trial alone: the admin may change the trial's days, and a re-run must not add a second trial.
        $this->insertMissingRows(Plan::class, ['is_trial'], [[
            'plan_name' => 'Free trial', 'duration_count' => 30, 'duration_unit' => 'day', 'price' => 0, 'strike_price' => null,
            'max_users' => self::TIERS['Silver']['max_users'], 'max_warehouses' => self::TIERS['Silver']['max_warehouses'],
            'is_trial' => true, 'sort_order' => 0,
        ]]);

        $rows = [];
        foreach (self::TIERS as $tierName => $tier) {
            foreach (self::DURATIONS as $months => $discount) {
                $fullPrice = $tier['monthly_price'] * $months;
                $rows[] = [
                    'plan_name' => $tierName, 'duration_count' => $months, 'duration_unit' => 'month',
                    // Rounded to a price ending in 9 (e.g. 2,849); the full price is the strike price when there is a saving.
                    'price' => $discount ? (int) (round($fullPrice * (1 - $discount) / 10) * 10 - 1) : $fullPrice,
                    'strike_price' => $discount ? $fullPrice : null,
                    'max_users' => $tier['max_users'], 'max_warehouses' => $tier['max_warehouses'],
                    'is_trial' => false, 'sort_order' => count($rows) + 1,
                ];
            }
        }
        $this->insertMissingRows(Plan::class, ['plan_name', 'duration_count', 'duration_unit'], $rows);
    }

    /**
     * One read of the existing keys and one insert of the rows not there yet.
     *
     * @param  class-string<Model>  $model
     * @param  list<string>  $keys
     * @param  list<array<string, mixed>>  $rows
     */
    /** Platform default designs from resources/templates; the super admin edits them later, a re-run never overwrites. */
    public function templates(): void
    {
        $this->insertMissingRows(Template::class, ['template_type', 'event_key', 'is_default'], [
            ['template_type' => 'tax_invoice', 'event_key' => 'document', 'name' => 'Classic GST invoice (A4)', 'body' => file_get_contents(resource_path('templates/tax-invoice.html')), 'is_default' => true],
            ['template_type' => 'credit_note', 'event_key' => 'document', 'name' => 'Classic credit note (A4)', 'body' => file_get_contents(resource_path('templates/credit-note.html')), 'is_default' => true],
        ]);
    }

    private function insertMissingRows(string $model, array $keys, array $rows): void
    {
        // Booleans compare as 1 / 0 whether they come from the code or the database (MySQL int, PostgreSQL bool).
        $uniqueKeyOf = static fn (array $row): string => implode('|', array_map(static fn (string $key): string => is_bool($row[$key]) ? (string) (int) $row[$key] : (string) $row[$key], $keys));
        // Without scopes: a row the admin soft-deleted counts as present, so a re-run never brings it back.
        $existing = $model::query()->withoutGlobalScopes()->get($keys)->map(static fn (Model $row): string => $uniqueKeyOf($row->getAttributes()))->flip();
        $now = now();

        $missing = array_values(array_filter($rows, static fn (array $row): bool => ! $existing->has($uniqueKeyOf($row))));
        if ($missing !== []) {
            $model::query()->insert(array_map(static fn (array $row): array => [...$row, 'created_at' => $now, 'updated_at' => $now], $missing));
        }
    }
}
