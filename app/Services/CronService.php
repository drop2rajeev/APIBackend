<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Cron;
use App\Models\CronLog;
use Cron\CronExpression;
use Exception;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * @author  Rajeev Prakash
 * @purpose Cron module (V3 CronSchedule / CronRunner / CronMaster / CronCache services in one): schedule registration, manual runs, run logging, command safety.
 */
final class CronService
{
    private const string SCHEDULE_CACHE_KEY = 'crons:schedule:active';

    /** Registered Artisan commands that wipe data, change the app key, stop the app or never return; refused from the panel. */
    public const array BLOCKED_COMMANDS = [
        'migrate:fresh', 'migrate:reset', 'migrate:rollback', 'migrate:refresh', 'db:wipe', 'db:seed', 'db',
        'key:generate', 'down', 'up', 'tinker', 'serve', 'env:decrypt', 'env:encrypt',
        'queue:work', 'queue:listen', 'queue:flush', 'queue:clear', 'schedule:run', 'schedule:work',
        'octane:start', 'horizon', 'admin:create', 'passport:keys', 'passport:purge',
    ];

    /** Output kept per run; longer output keeps its tail, where errors are. */
    private const int OUTPUT_LIMIT = 65536;

    /** Called from routes/console.php on every scheduler tick; the active list is cached so a tick does not query the DB. */
    public function registerSchedule(Schedule $schedule): void
    {
        try {
            $crons = Cache::remember(self::SCHEDULE_CACHE_KEY, now()->addDay(), static fn (): array => Cron::query()->active()
                ->get(['cron_id', 'command', 'frequency', 'schedule_config', 'without_overlapping', 'run_in_background'])
                ->toArray());

            foreach ($crons as $cron) {
                $expression = $this->expression($cron['frequency'], $cron['schedule_config'] ?? []);

                if ($expression === null) {
                    continue;
                }

                // Each word quoted on its own: even a row edited directly in the DB cannot inject a shell command.
                $words = array_map(escapeshellarg(...), [...preg_split('/\s+/', trim($cron['command'])), '--no-interaction']);
                $event = $schedule->command(implode(' ', $words))->cron($expression)->name("cron-{$cron['cron_id']}")->storeOutput();

                if ($cron['without_overlapping']) {
                    $event->withoutOverlapping($this->lockMinutes($expression));
                }

                if ($cron['run_in_background']) {
                    $event->runInBackground();
                }

                $event->before(fn () => $this->startLog($cron['cron_id'], $cron['command'], 'schedule', null))
                    ->onSuccess(fn () => $this->finishScheduled($cron['cron_id'], true, $event))
                    ->onFailure(fn () => $this->finishScheduled($cron['cron_id'], false, $event));
            }
        } catch (Throwable $e) {
            // A missing table (fresh install) or a cache outage must never stop the rest of the schedule.
            Log::warning('Cron schedule registration skipped: ' . $e->getMessage());
        }
    }

    public function flushSchedule(): void
    {
        Cache::forget(self::SCHEDULE_CACHE_KEY);
    }

    /** One 5-field cron expression for every frequency; null when the config is incomplete or invalid. */
    public function expression(string $frequency, array $config): ?string
    {
        [$hour, $minute] = array_map(intval(...), array_pad(explode(':', (string) ($config['time'] ?? '')), 2, '0'));
        $days = implode(',', array_map(intval(...), (array) ($config['days'] ?? [])));

        $expression = match ($frequency) {
            'daily' => isset($config['time']) ? "{$minute} {$hour} * * *" : null,
            'weekly' => isset($config['time']) && $days !== '' ? "{$minute} {$hour} * * {$days}" : null,
            'monthly' => isset($config['time']) && $days !== '' ? "{$minute} {$hour} {$days} * *" : null,
            'custom' => trim((string) ($config['expression'] ?? '')) ?: null,
            default => null,
        };

        return $expression !== null && CronExpression::isValidExpression($expression) ? $expression : null;
    }

    public function nextRunAt(Cron $cron): ?string
    {
        $expression = $this->expression($cron->frequency, $cron->schedule_config ?? []);

        return $expression === null ? null : (new CronExpression($expression))->getNextRunDate(now())->format('d M Y, H:i');
    }

    /**
     * @author  Rajeev Prakash
     * @purpose The first word must be a registered Artisan command and not blocked; this is what keeps the runner shell-proof.
     * @throws Exception 422 when the command is unknown or blocked
     */
    public function assertRunnable(string $command): void
    {
        // The scheduler hands commands to the server shell, so anything that could chain or substitute a shell command is refused outright.
        if (preg_match('/[^A-Za-z0-9:_\-.=,\/@%+ ]/', $command) === 1) {
            throw new Exception('Only letters, numbers, spaces and : _ - . = , / @ % + are allowed in a command (no shell characters).', 422);
        }

        $base = explode(' ', trim($command))[0];

        if ($base === '' || ! array_key_exists($base, Artisan::all())) {
            throw new Exception("Unknown Artisan command [{$base}]. Only registered php artisan commands can run.", 422);
        }

        if (in_array($base, self::BLOCKED_COMMANDS, true)) {
            throw new Exception("[{$base}] is blocked from the admin panel: it can wipe data, stop the app or never finish.", 422);
        }
    }

    /** @return array<int, array{name: string, description: string}> suggestions for the command field: the app's own commands first, then Laravel's. */
    public function availableCommands(): array
    {
        return Cache::remember('crons:commands', now()->addHour(), fn (): array => collect(Artisan::all())
            ->reject(fn ($command, string $name): bool => $command->isHidden() || in_array($name, self::BLOCKED_COMMANDS, true))
            ->map(fn ($command, string $name): array => ['name' => $name, 'description' => (string) $command->getDescription(), 'own' => str_starts_with($command::class, 'App\\') || str_contains($command::class, 'ClosureCommand')])
            ->sortBy([['own', 'desc'], ['name', 'asc']])
            ->values()
            ->all());
    }

    /**
     * @author  Rajeev Prakash
     * @purpose Queue a run from the admin panel (a cron's Run now, or an ad-hoc command); it executes on a worker, never in the request.
     * @throws Exception 422 when the command is unknown or blocked
     */
    public function runManually(string $command, ?Cron $cron, int $adminId): CronLog
    {
        $this->assertRunnable($command);

        $log = CronLog::query()->create([
            'cron_id' => $cron?->cron_id,
            'command' => trim($command),
            'trigger_type' => 'manual',
            'status' => 'queued',
            'created_by' => $adminId,
            'updated_by' => $adminId,
        ]);

        dispatch(static fn () => app(self::class)->executeLog($log->cron_log_id))->onQueue('default');

        return $log;
    }

    /** Worker side of a manual run: Artisan::call (no shell), output and memory captured. */
    public function executeLog(int $cronLogId): void
    {
        $log = CronLog::query()->find($cronLogId);

        if (! $log instanceof CronLog || $log->status !== 'queued') {
            return;
        }

        $log->forceFill(['status' => 'running', 'started_at' => now()])->save();
        $this->markCronRunning($log->cron_id);
        $started = hrtime(true);
        memory_reset_peak_usage();

        try {
            $exitCode = Artisan::call($log->command . ' --no-interaction');
            $this->finishLog($log, $exitCode === 0, Artisan::output(), $exitCode === 0 ? null : "Exited with code {$exitCode}.", $started);
        } catch (Throwable $e) {
            $this->finishLog($log, false, '', $e->getMessage(), $started);
        }
    }

    private function startLog(int $cronId, string $command, string $trigger, ?int $adminId): void
    {
        CronLog::query()->create([
            'cron_id' => $cronId,
            'command' => $command,
            'trigger_type' => $trigger,
            'status' => 'running',
            'started_at' => now(),
            'created_by' => $adminId,
        ]);
        $this->markCronRunning($cronId);
    }

    /** The scheduler's success / failure hook: closes the newest running log of that cron with the stored output. */
    private function finishScheduled(int $cronId, bool $success, Event $event): void
    {
        $log = CronLog::query()->where('cron_id', $cronId)->where('status', 'running')->latest('cron_log_id')->first();

        if ($log instanceof CronLog) {
            $output = is_readable((string) $event->output) ? (string) file_get_contents($event->output) : '';
            $this->finishLog($log, $success, $output, $success ? null : 'The scheduled run exited with an error.', null);
        }
    }

    private function finishLog(CronLog $log, bool $success, string $output, ?string $error, ?float $startedNs): void
    {
        $durationMs = $startedNs !== null
            ? (int) round((hrtime(true) - $startedNs) / 1e6)
            : (int) max(0, ($log->started_at?->diffInMilliseconds(now()) ?? 0));

        $log->forceFill([
            'status' => $success ? 'success' : 'failed',
            'finished_at' => now(),
            'duration_ms' => $durationMs,
            'memory_mb' => $startedNs !== null ? round(memory_get_peak_usage(true) / 1048576, 2) : null,
            'output' => $output === '' ? null : (strlen($output) > self::OUTPUT_LIMIT ? '…' . substr($output, -self::OUTPUT_LIMIT) : $output),
            'error_text' => $error,
        ])->save();

        $cron = $log->cron_id === null ? null : Cron::query()->find($log->cron_id);

        if ($cron instanceof Cron) {
            $runs = $cron->total_runs + 1;
            $cron->forceFill([
                'total_runs' => $runs,
                'success_count' => $cron->success_count + ($success ? 1 : 0),
                'failed_count' => $cron->failed_count + ($success ? 0 : 1),
                'avg_duration_ms' => round((((float) $cron->avg_duration_ms) * ($runs - 1) + $durationMs) / $runs, 2),
                'last_status' => $success ? 'success' : 'failed',
                'last_duration_ms' => $durationMs,
                'is_active' => $cron->is_one_time ? false : $cron->is_active,
            ])->saveQuietly();

            if ($cron->is_one_time) {
                $this->flushSchedule();
            }
        }
    }

    private function markCronRunning(?int $cronId): void
    {
        if ($cronId !== null) {
            Cron::query()->whereKey($cronId)->update(['last_run_at' => now(), 'last_status' => 'running']);
        }
    }

    /** The overlap lock expires after two of the cron's own intervals, so a crashed run cannot block an every-5-minutes cron for a day (V3 fix). */
    private function lockMinutes(string $expression): int
    {
        try {
            $cron = new CronExpression($expression);
            $first = $cron->getNextRunDate('now');
            $second = $cron->getNextRunDate($first);

            return min(1440, max(5, (int) ceil(($second->getTimestamp() - $first->getTimestamp()) / 60) * 2));
        } catch (Throwable) {
            return 1440;
        }
    }
}
