<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * @author  Rajeev Prakash
 * @purpose Admin panel bell: mark notifications read.
 */
final class NotificationController extends Controller
{
    public function markAllRead(Request $request): RedirectResponse
    {
        Notification::query()->forAdmin($request->user('admin')->admin_id)->whereNull('read_at')->update(['read_at' => now()]);

        return back();
    }
}
