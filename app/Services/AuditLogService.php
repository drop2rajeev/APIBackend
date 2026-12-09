<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\ApplicationLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Shared reader of application_logs (admin Audit log today, the client order timeline later): the filtered list (newest first, cursor pages) and its filter options.
 */
final class AuditLogService extends BaseService
{
    public const PAGE_SIZE = 50;

    public const IP_DETAILS_CACHE_DAYS = 7;

    /**
     * One indexed query plus one for the admins on the page; no count(*): one extra row tells whether more exist.
     *
     * @return array{rows: list<array<string, mixed>>, next_before_id: int|null}
     */
    public function list(array $filters): array
    {
        $conditions = array_filter([
            'module_name' => $filters['module_name'] ?? null,
            'action' => $filters['action'] ?? null,
            'admin_id' => $filters['admin_id'] ?? null,
            'record_id' => $filters['record_id'] ?? null,
            'created_at >=' => isset($filters['from']) ? Carbon::parse($filters['from'])->startOfDay() : null,
            'created_at <' => isset($filters['to']) ? Carbon::parse($filters['to'])->addDay()->startOfDay() : null,
            'application_log_id <' => $filters['before_id'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);

        $rows = $this->applyFilters(ApplicationLog::query()->with('admin:admin_id,name,email'), $conditions)
            ->orderByDesc('application_log_id')
            ->limit(self::PAGE_SIZE + 1)
            ->get();
        $hasMore = $rows->count() > self::PAGE_SIZE;
        $rows = $rows->take(self::PAGE_SIZE);

        return [
            'rows' => $rows->map(static fn (ApplicationLog $log): array => [
                'application_log_id' => $log->application_log_id,
                'created_at' => $log->created_at?->toIso8601String(),
                'admin' => $log->admin?->only(['admin_id', 'name', 'email']),
                'module_name' => $log->module_name,
                'module_label' => ApplicationLog::ADMIN_MODULES[$log->module_name]['label'] ?? $log->module_name,
                'action' => $log->action,
                'action_label' => ApplicationLog::ADMIN_MODULES[$log->module_name]['actions'][$log->action] ?? $log->action,
                'record_id' => $log->record_id,
                'changed_values' => $log->changed_values,
                'ip_address' => $log->ip_address,
            ])->values()->all(),
            'next_before_id' => $hasMore ? $rows->last()->application_log_id : null,
        ];
    }

    /** @return array{modules: list<array{value: string, label: string}>, actions: array<string, list<array{value: string, label: string}>>, admins: list<array<string, mixed>>} */
    public function filters(): array
    {
        $options = static fn (array $labels): array => array_map(static fn (string $value, string $label): array => ['value' => $value, 'label' => $label], array_keys($labels), $labels);

        return [
            'modules' => $options(array_map(static fn (array $module): string => $module['label'], ApplicationLog::ADMIN_MODULES)),
            'actions' => array_map(static fn (array $module): array => $options($module['actions']), ApplicationLog::ADMIN_MODULES),
            'admins' => Admin::query()->whereKeyNot(Admin::AUTOMATED_SYSTEM_ID)->orderBy('name')->get(['admin_id', 'name', 'email'])->toArray(),
        ];
    }

    /**
     * Where an IP is: private / reserved ranges answer without an outside call; a public IP is looked up once a week at most (ip-api.com allows 45 a minute).
     *
     * @throws ApiException 422 for a malformed IP or a failed lookup
     */
    public function ipDetails(string $ip): array
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new ApiException('Enter a valid IP address.', 422);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return ['ip' => $ip, 'is_private' => true, 'message' => 'Private or local network address (this machine, office or home network): it has no public location.'];
        }

        return Cache::remember('ip-details:'.$ip, now()->addDays(self::IP_DETAILS_CACHE_DAYS), static function () use ($ip): array {
            $details = geoIpDetails($ip);

            return [
                'ip' => $ip,
                'is_private' => false,
                'continent' => $details->continent ?? null,
                'country' => $details->country ?? null,
                'country_code' => $details->countryCode ?? null,
                'region' => $details->regionName ?? null,
                'city' => $details->city ?? null,
                'district' => ($details->district ?? '') ?: null,
                'zip' => ($details->zip ?? '') ?: null,
                'latitude' => $details->lat ?? null,
                'longitude' => $details->lon ?? null,
                'timezone' => $details->timezone ?? null,
                'utc_offset_seconds' => $details->offset ?? null,
                'currency' => $details->currency ?? null,
                'isp' => $details->isp ?? null,
                'organisation' => ($details->org ?? '') ?: null,
                'as_number' => ($details->as ?? '') ?: null,
                'as_name' => ($details->asname ?? '') ?: null,
                'hostname' => ($details->reverse ?? '') ?: null,
                'is_mobile' => (bool) ($details->mobile ?? false),
                'is_proxy' => (bool) ($details->proxy ?? false),
                'is_hosting' => (bool) ($details->hosting ?? false),
            ];
        });
    }
}
