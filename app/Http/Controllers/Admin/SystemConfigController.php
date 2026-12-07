<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApplicationLog;
use App\Models\SystemConfig;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * @author  Rajeev Prakash
 * @purpose Admin panel System Config: list, add, edit (JSON), refresh cache and delete non-system settings; secrets stay in env and are only reported as set / not set.
 */
final class SystemConfigController extends Controller
{
    /** The .env secrets each settings row depends on (env name => config path); shown only as Set / Not set. */
    private const array SECRETS = [
        'APP_SETTINGS' => [
            'ERROR_ALERT_GOOGLE_CHAT_WEBHOOK' => 'services.error_alert.google_chat_webhook',
            'FCM_CREDENTIALS_PATH' => 'services.fcm.credentials_path',
            'TWILIO_SID' => 'services.twilio.sid',
            'TWILIO_TOKEN' => 'services.twilio.token',
        ],
        'LOGIN' => ['GOOGLE_CLIENT_SECRET' => 'services.google.client_secret', 'GITHUB_CLIENT_SECRET' => 'services.github.client_secret'],
    ];

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('search', ''));

        return view('admin.system-config.index', [
            'search' => $search,
            'configs' => SystemConfig::query()
                ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('config_key', 'like', "%{$search}%")->orWhere('description', 'like', "%{$search}%")))
                ->orderBy('config_key')->get(),
        ]);
    }

    public function edit(SystemConfig $systemConfig): View
    {
        // Only "set / not set" leaves the server for a secret, never its value.
        $secrets = collect(self::SECRETS[$systemConfig->config_key] ?? [])->map(fn (string $path): bool => filled(config($path)));

        return view('admin.system-config.edit', ['config' => $systemConfig, 'secrets' => $secrets]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'config_key' => ['required', 'string', 'max:100', 'regex:/^[A-Z][A-Z0-9_]*$/', 'unique:system_configs,config_key'],
            'description' => ['nullable', 'string', 'max:255'],
            'config_value' => ['required', 'string'],
        ], ['config_key.regex' => 'Use UPPER_SNAKE_CASE, e.g. INVOICE_DEFAULTS.']);

        $config = $this->systemConfig->setValue($data['config_key'], $this->decodeJson($data['config_value']), $data['description'] ?? null, false, $request->user('admin')->admin_id);
        ApplicationLog::record('system_config', 'created', $config->config_id, ['key' => $config->config_key, 'new' => $config->config_value]);

        return redirect()->route('admin.system-config.edit', $config)->with('status', "Config {$config->config_key} added.");
    }

    public function update(Request $request, SystemConfig $systemConfig): RedirectResponse
    {
        $data = $request->validate(['description' => ['nullable', 'string', 'max:255'], 'config_value' => ['required', 'string']]);

        [$oldValue, $oldDescription] = [(array) $systemConfig->config_value, $systemConfig->description];
        $config = $this->systemConfig->setValue($systemConfig->config_key, $this->decodeJson($data['config_value']), $data['description'] ?? '', null, $request->user('admin')->admin_id);
        $changes = ApplicationLog::changes($oldValue, (array) $config->config_value);

        if ($oldDescription !== $config->description) {
            $changes['(description)'] = ['old' => $oldDescription, 'new' => $config->description];
        }

        if ($changes !== []) {
            ApplicationLog::record('system_config', 'updated', $config->config_id, ['key' => $config->config_key, 'changes' => $changes]);
        }

        return back()->with('status', "Config {$systemConfig->config_key} saved. It applies on the next request.");
    }

    public function refresh(SystemConfig $systemConfig): RedirectResponse
    {
        $this->systemConfig->refreshConfig($systemConfig->config_key);
        ApplicationLog::record('system_config', 'cache_refreshed', $systemConfig->config_id, ['key' => $systemConfig->config_key]);

        return back()->with('status', "Cache of {$systemConfig->config_key} refreshed from the database.");
    }

    public function destroy(SystemConfig $systemConfig): RedirectResponse
    {
        if ($systemConfig->is_system) {
            return back()->withErrors(['config_value' => "{$systemConfig->config_key} is a system config used by the application and cannot be deleted."]);
        }

        $systemConfig->delete();
        ApplicationLog::record('system_config', 'deleted', $systemConfig->config_id, ['key' => $systemConfig->config_key, 'old' => $systemConfig->config_value]);

        return redirect()->route('admin.system-config.index')->with('status', "Config {$systemConfig->config_key} deleted.");
    }

    /** @throws ValidationException 422 when the text is not a JSON object or array */
    private function decodeJson(string $json): array
    {
        $value = json_decode($json, true);

        if (! is_array($value)) {
            throw ValidationException::withMessages(['config_value' => 'The value must be valid JSON: an object {…} or a list […]. ' . json_last_error_msg() . '.']);
        }

        return $value;
    }
}
