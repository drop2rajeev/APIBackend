<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminDevice;
use App\Models\ApplicationLog;
use App\Models\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * @author  Rajeev Prakash
 * @purpose Admin panel bell: register this browser for push, mark notifications read.
 */
final class NotificationController extends Controller
{
    /** Called by admin.js after the browser grants push permission; the same token re-registered just moves to the current admin. */
    public function registerDevice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_token' => ['required', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);
        $adminId = $request->user('admin')->admin_id;

        AdminDevice::query()->updateOrCreate(
            ['device_token' => $data['device_token']],
            ['admin_id' => $adminId, 'device_type' => 'web', 'device_name' => $data['device_name'] ?? null, 'last_used_at' => now(), 'created_by' => $adminId, 'updated_by' => $adminId],
        );

        ApplicationLog::record('admin_device', 'push_enabled', $adminId, ['device_name' => $data['device_name'] ?? null]);

        return $this->respondSuccess(null, 'Push notifications are enabled on this device.');
    }

    public function markAllRead(Request $request): RedirectResponse
    {
        Notification::query()->forAdmin($request->user('admin')->admin_id)->whereNull('read_at')->update(['read_at' => now()]);

        return back();
    }
}
