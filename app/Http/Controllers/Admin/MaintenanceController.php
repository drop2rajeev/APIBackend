<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApplicationLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Laravel\Passport\Passport;

/**
 * @author  Rajeev Prakash
 * @purpose Admin panel Maintenance: switch the API down / up with a message, optional end time and apps that keep working.
 */
final class MaintenanceController extends Controller
{
    public function edit(): View
    {
        return view('admin.maintenance.edit', [
            'maintenance' => (array) $this->systemConfig->setting('APP_SETTINGS', 'maintenance', []),
            'apps' => Passport::client()->newQuery()->where('revoked', false)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['boolean'],
            'message' => ['required', 'string', 'max:255'],
            'retry_after' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'ends_at' => ['nullable', 'date', Rule::when($request->boolean('enabled'), 'after:now')],
            'allow_app_ids' => ['array'],
            'allow_app_ids.*' => ['string', 'exists:oauth_clients,id'],
        ]);

        // Read fresh from the DB and replace only the maintenance section, so other APP_SETTINGS edits are never overwritten by a cached copy.
        $settings = (array) ($this->systemConfig->getValue('APP_SETTINGS', fresh: true)['config_value'] ?? []);
        $old = (array) ($settings['maintenance'] ?? []);
        $settings['maintenance'] = [
            'enabled' => $request->boolean('enabled'),
            'message' => $data['message'],
            'retry_after' => (int) ($data['retry_after'] ?? 0),
            'ends_at' => filled($data['ends_at'] ?? null) ? now()->parse($data['ends_at'])->toIso8601String() : null,
            'allow_app_ids' => array_values($data['allow_app_ids'] ?? []),
        ];
        $config = $this->systemConfig->setValue('APP_SETTINGS', $settings, isSystem: true, adminId: $request->user('admin')->admin_id);
        ApplicationLog::record('maintenance', $request->boolean('enabled') ? 'switched_on' : 'switched_off', $config->config_id, ['changes' => ApplicationLog::changes($old, $settings['maintenance'])]);

        return back()->with('status', $request->boolean('enabled') ? 'Maintenance is ON: the API answers 503 to every app not allowed below.' : 'Maintenance is OFF: the API is up.');
    }
}
