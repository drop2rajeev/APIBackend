<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SystemConfig;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** Real DB (rolled back): the copyright line always names the platform company from APP_SETTINGS.brand. */
class BrandCopyrightTest extends TestCase
{
    use DatabaseTransactions;

    public function test_copyright_comes_from_the_admin_brand_setting(): void
    {
        $settings = SystemConfig::getValue('APP_SETTINGS', fresh: true)['config_value'];
        SystemConfig::setValue('APP_SETTINGS', array_replace_recursive($settings, ['brand' => ['company_name' => 'Acme Soft Pvt Ltd']]));

        $this->assertSame('© ' . now()->year . ' Acme Soft Pvt Ltd. All rights reserved.', SystemConfig::copyright());
    }

    public function test_copyright_falls_back_to_the_app_name(): void
    {
        $settings = SystemConfig::getValue('APP_SETTINGS', fresh: true)['config_value'];
        SystemConfig::setValue('APP_SETTINGS', array_replace_recursive($settings, ['brand' => ['company_name' => '']]));

        $this->assertStringContainsString((string) config('app.name'), SystemConfig::copyright());
    }
}
