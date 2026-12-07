<?php

declare(strict_types=1);

namespace App\Traits;

use App\Handlers\NotificationHandler;
use App\Handlers\OtpHandler;
use App\Handlers\SmsHandler;
use App\Models\SystemConfig;

/**
 * @author  Rajeev Prakash
 * @purpose Shared tools as read-only properties — $this->otpHandler, $this->smsHandler, $this->notificationHandler, $this->systemConfig — so no class imports them; a new Handler is added here once.
 */
trait UsesHandlers
{
    protected OtpHandler $otpHandler {
        get => app(OtpHandler::class);
    }

    protected SmsHandler $smsHandler {
        get => app(SmsHandler::class);
    }

    protected NotificationHandler $notificationHandler {
        get => app(NotificationHandler::class);
    }

    // Its methods are static; PHP allows calling them on an instance, so callers write $this->systemConfig->setting(...).
    protected SystemConfig $systemConfig {
        get => app(SystemConfig::class);
    }
}
