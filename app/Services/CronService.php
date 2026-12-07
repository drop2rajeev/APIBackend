<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ApplicationLog;
use App\Models\CronLog;
use App\Models\CronMaster;
use App\Models\FailedJob;
use App\Models\Notification;
use App\Traits\DeletesInBatches;
use App\Traits\UsesHandlers;
use Cron\CronExpression;
use Exception;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Passport;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * @author  Rajeev Prakash
 * @purpose Cron module (V3 CronSchedule / CronRunner / CronMaster / CronCache services in one): schedule registration, manual runs, run logging, command safety.
 */
final class CronService
{
    use DeletesInBatches, UsesHandlers;

    /** Framework commands the panel may run, each with the only options it accepts; everything else from Laravel / vendors is refused (an allowlist, so new vendor commands are never runnable by accident). */
    private const array ALLOWED_FRAMEWORK = [
        'about' => ['--only'], 'migrate' => ['--force', '--step'], 'migrate:status' => [],
        'queue:restart' => [], 'queue:prune-failed' => ['--hours'], 'queue:prune-batches' => ['--hours'], 'model:prune' => [],
        'optimize' => [], 'config:cache' => [], 'route:cache' => [], 'view:cache' => [], 'event:cache' => [],
        'config:clear' => [], 'route:clear' => [], 'view:clear' => [], 'event:clear' => [],
        'route:list' => ['--method', '--name', '--except-vendor'], 'schedule:list' => [], 'auth:clear-resets' => [],
    ];

    /** The app's own commands that only an operator on the server may run (they create or verify super admins). */
    private const array SERVER_ONLY = ['admin:create', 'admin:verify'];

    /** Options that point any command at another file, database or environment. */
    private const array BLOCKED_OPTIONS = ['--path', '--realpath', '--database', '--env', '--seed', '--seeder', '--prune'];

    /** Output kept per run; longer output keeps its tail, where errors are. */
    private const int OUTPUT_LIMIT = 65536;

    /** Called from routes/console.php on every scheduler tick; CronMaster::cached() keeps the tick off the DB. */
    public function registerSchedule(Schedule $schedule): void
    {
        try {
            $crons = CronMaster::cached()->where('is_active', true);

            foreach ($crons as $cron) {
                $expression = $this->expression($cron->frequency, $cron->schedule_config ?? []);

                if ($expression === null) {
                    continue;
                }

                // Each word quoted on its own: even a row edited directly in the DB cannot inject a shell command.
                $words = array_map(escapeshellarg(...), [...preg_split('/\s+/', trim($cron->command)), '--no-interaction']);
                $event = $schedule->command(implode(' ', $words))->cron($expression)->name("cron-{$cron->cron_master_id}")->storeOutput();

                if ($cron->without_overlapping) {
                    $event->withoutOverlapping($this->lockMinutes($expression));
                }

                if ($cron->run_in_background) {
                    $event->runInBackground();
                }

                $event->before(fn () => $this->startLog($cron->cron_master_id, $cron->command, 'schedule', null))
                    ->onSuccess(fn () => $this->finishScheduled($cron->cron_master_id, true, $event))
                    ->onFailure(fn () => $this->finishScheduled($cron->cron_master_id, false, $event));
            }
        } catch (Throwable $e) {
            // A missing table (fresh install) or a cache outage must never stop the rest of the schedule.
            Log::warning('Cron schedule registration skipped: ' . $e->getMessage());
        }
    }

    /**
     * @author  Rajeev Prakash
     * @purpose Daily upkeep (app:housekeeping): fail runs whose worker died, delete dead API sign-ins, then delete logs past APP_SETTINGS.retention in small batches.
     *
     * @return array<string, int> rows touched per step
     */
    public function housekeeping(): array
    {
        $days = fn (string $key, int $default): int => max(1, (int) $this->systemConfig->setting('APP_SETTINGS', "retention.{$key}", $default));

        $done = [
            // A manual run writes a heartbeat every second; a scheduled one gets a day.
            'stale_runs_failed' => CronLog::query()->where('status', 'running')
                ->where(fn ($q) => $q->where(fn ($m) => $m->where('trigger_type', 'manual')->where('updated_at', '<', now()->subMinutes(5)))
                    ->orWhere(fn ($s) => $s->where('trigger_type', 'schedule')->where('started_at', '<', now()->subDay())))
                ->update(['status' => 'failed', 'finished_at' => now(), 'pid' => null, 'error_text' => 'The worker running this stopped responding (worker restarted or timed out).']),
            // Replaces passport:purge, which also clears the auth-code table this app does not have; refresh tokens first, so a token with a live one stays.
            'oauth_refresh_tokens' => Passport::refreshToken()->newQuery()->where(fn ($q) => $q->where('revoked', true)->orWhere('expires_at', '<', now()))->delete(),
            'oauth_access_tokens' => Passport::token()->newQuery()->where(fn ($q) => $q->where('revoked', true)->orWhere('expires_at', '<', now()))->whereDoesntHave('refreshToken')->delete(),
            'cron_logs' => $this->deleteOlderThanDays(CronLog::query(), 'created_at', $days('cron_logs_days', 90)),
            'failed_jobs' => $this->deleteOlderThanDays(FailedJob::query(), 'failed_at', $days('failed_jobs_days', 30)),
            'notifications' => $this->deleteOlderThanDays(Notification::query(), 'created_at', $days('notifications_days', 180)),
            // Admin-panel trail only; the client portals' business history follows its own rules.
            'admin_audit_log' => $this->deleteOlderThanDays(ApplicationLog::query()->whereIn('module_name', array_keys(ApplicationLog::ADMIN_MODULES)), 'created_at', $days('audit_days', 365)),
        ];

        CronMaster::query()->where('last_status', 'running')->whereDoesntHave('logs', fn ($q) => $q->where('status', 'running'))->update(['last_status' => 'failed']);

        return $done;
    }

    private function deleteOlderThanDays(Builder $query, string $column, int $days): int
    {
        return $this->deleteInBatches($query->where($column, '<', now()->subDays($days)));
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

    public function nextRunAt(CronMaster $cron): ?string
    {
        $expression = $this->expression($cron->frequency, $cron->schedule_config ?? []);

        return $expression === null ? null : (new CronExpression($expression))->getNextRunDate(now())->format('d M Y, H:i');
    }

    /** @return string[] the next $count run times, for the cron detail page. */
    public function nextRunDates(CronMaster $cron, int $count = 5): array
    {
        $expression = $this->expression($cron->frequency, $cron->schedule_config ?? []);

        return $expression === null ? [] : array_map(
            static fn ($date): string => $date->format('D, d M Y H:i'),
            (new CronExpression($expression))->getMultipleRunDates($count, now()),
        );
    }

    /**
     * @author  Rajeev Prakash
     * @purpose The first word must be a registered Artisan command and not blocked; this is what keeps the runner shell-proof.
     *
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

        if (! $this->isRunnable($base)) {
            throw new Exception(in_array($base, ['queue:work', 'queue:listen', 'schedule:work'], true)
                ? "[{$base}] runs forever and panel runs are carried out by the queue worker itself: start it on the server (see Server setup)."
                : "[{$base}] is not allowed from the admin panel: only the app's own commands and a short list of safe Laravel ones can run here.", 422);
        }

        $own = ! isset(self::ALLOWED_FRAMEWORK[$base]);
        foreach (array_slice(preg_split('/\s+/', trim($command)), 1) as $word) {
            $option = explode('=', $word)[0];
            // Own commands are this codebase, so only file / DB / env options are refused; framework ones accept just their listed options.
            if (str_starts_with($option, '-') && (in_array($option, self::BLOCKED_OPTIONS, true) || (! $own && ! in_array($option, self::ALLOWED_FRAMEWORK[$base], true)))) {
                throw new Exception("The option {$option} is not allowed from the admin panel.", 422);
            }
        }
    }

    /** The app's own commands (App\ classes and routes/console.php closures) except SERVER_ONLY, plus ALLOWED_FRAMEWORK. */
    private function isRunnable(string $name): bool
    {
        $command = Artisan::all()[$name] ?? null;
        $own = $command !== null && (str_starts_with($command::class, 'App\\') || str_contains($command::class, 'ClosureCommand'));

        return isset(self::ALLOWED_FRAMEWORK[$name]) || ($own && ! $command->isHidden() && ! in_array($name, self::SERVER_ONLY, true));
    }

    /** @return array<int, array{name: string, description: string}> suggestions for the command field: the app's own commands first, then Laravel's. */
    public function availableCommands(): array
    {
        return Cache::remember('crons:commands', now()->addHour(), fn (): array => collect(Artisan::all())
            ->filter(fn ($command, string $name): bool => ! $command->isHidden() && $this->isRunnable($name))
            ->map(fn ($command, string $name): array => ['name' => $name, 'description' => (string) $command->getDescription(), 'own' => str_starts_with($command::class, 'App\\') || str_contains($command::class, 'ClosureCommand')])
            ->sortBy([['own', 'desc'], ['name', 'asc']])
            ->values()
            ->all());
    }

    /**
     * @author  Rajeev Prakash
     * @purpose Queue a run from the admin panel (a cron's Run now, or an ad-hoc command); it executes on a worker, never in the request.
     *
     * @throws Exception 422 when the command is unknown or blocked
     */
    public function runManually(string $command, ?CronMaster $cron, int $adminId): CronLog
    {
        $this->assertRunnable($command);

        $log = CronLog::query()->create([
            'cron_master_id' => $cron?->cron_master_id,
            'command' => trim($command),
            'trigger_type' => 'manual',
            'status' => 'queued',
            'created_by' => $adminId,
            'updated_by' => $adminId,
        ]);

        // Own queue: an hour-long command never holds up the workers that send OTPs and notifications.
        dispatch(static fn () => app(self::class)->executeLog($log->cron_log_id))->onQueue('long');

        return $log;
    }

    /** Worker side of a manual run: a separate `php artisan` process started without a shell, so it has its own PID (stoppable) and its output is saved every second. */
    public function executeLog(int $cronLogId): void
    {
        // Claim the run atomically: a Cancel that lands at the same moment wins, and a retried job never runs it twice.
        if (CronLog::query()->whereKey($cronLogId)->where('status', 'queued')->update(['status' => 'running', 'started_at' => now()]) === 0) {
            return;
        }

        $log = CronLog::query()->findOrFail($cronLogId);

        $process = new Process([PHP_BINARY, 'artisan', ...preg_split('/\s+/', trim($log->command)), '--no-interaction'], base_path(), null, null, null);
        $started = hrtime(true);

        try {
            $process->start();
        } catch (Throwable $e) {
            $this->finishLog($log, 'failed', '', 'Could not start the process: ' . $e->getMessage(), $started);

            return;
        }

        $log->forceFill(['pid' => $process->getPid()])->save();
        $this->markCronRunning($log->cron_master_id);
        $peakKb = 0;
        $lastFlush = 0.0;

        while ($process->isRunning()) {
            usleep(250000);
            $peakKb = max($peakKb, $this->peakMemoryKb((int) $process->getPid()));

            if (microtime(true) - $lastFlush >= 1.0) {
                $lastFlush = microtime(true);
                // One query a second: saves the output, is the heartbeat housekeeping checks, and matches nothing once an admin pressed Stop.
                $stillRunning = CronLog::query()->whereKey($cronLogId)->where('status', 'running')
                    ->update(['output' => $this->tail($process->getOutput() . $process->getErrorOutput()), 'updated_at' => now()]);

                // Stop is carried out here, on the host that owns the process: SIGTERM, SIGKILL after 5 s.
                if ($stillRunning === 0) {
                    $process->stop(5);
                }
            }
        }

        // An admin may have stopped it meanwhile; keep that outcome instead of overwriting it.
        if ($log->refresh()->status === 'stopped') {
            $log->forceFill(['output' => $this->tail($process->getOutput() . $process->getErrorOutput()), 'pid' => null])->save();

            return;
        }

        $exitCode = (int) $process->getExitCode();
        $this->finishLog($log, $exitCode === 0 ? 'success' : 'failed', $process->getOutput() . $process->getErrorOutput(), $exitCode === 0 ? null : "Exited with code {$exitCode}.", $started, $peakKb > 0 ? $peakKb / 1024 : null);
    }

    /**
     * @author  Rajeev Prakash
     * @purpose Stop a manual run: a queued one is cancelled; a running one is marked stopped and its worker ends the process within a second (V3 stopRunLog).
     *
     * @throws Exception 422 when the run is not queued / running or has no process to stop
     */
    public function stopRun(CronLog $log, int $adminId): void
    {
        if (! in_array($log->status, ['queued', 'running'], true)) {
            throw new Exception('This run has already finished.', 422);
        }

        if ($log->status === 'running' && $log->trigger_type === 'schedule') {
            throw new Exception('A scheduled run is owned by the scheduler and cannot be stopped from here; pause the cron instead.', 422);
        }

        $log->forceFill(['updated_by' => $adminId])->save();
        $this->finishLog($log, 'stopped', (string) $log->output, 'Stopped by an admin.', null);
    }

    private function startLog(int $cronId, string $command, string $trigger, ?int $adminId): void
    {
        CronLog::query()->create([
            'cron_master_id' => $cronId,
            'command' => $command,
            'trigger_type' => $trigger,
            'status' => 'running',
            'started_at' => now(),
            'created_by' => $adminId,
        ]);
        $this->markCronRunning($cronId);
    }

    /** The scheduler's success / failure hook: closes the newest running scheduled log of that cron (never a manual run of it). */
    private function finishScheduled(int $cronId, bool $success, Event $event): void
    {
        $log = CronLog::query()->where('cron_master_id', $cronId)->where('trigger_type', 'schedule')->where('status', 'running')->latest('cron_log_id')->first();

        if ($log instanceof CronLog) {
            $output = is_readable((string) $event->output) ? (string) file_get_contents($event->output) : '';
            $this->finishLog($log, $success ? 'success' : 'failed', $output, $success ? null : 'The scheduled run exited with an error.', null);
        }
    }

    /** Closes a run and folds it into its cron's totals; a one-time cron switches itself off. */
    private function finishLog(CronLog $log, string $status, string $output, ?string $error, ?float $startedNs, ?float $memoryMb = null): void
    {
        $durationMs = $startedNs !== null
            ? (int) round((hrtime(true) - $startedNs) / 1e6)
            : (int) max(0, ($log->started_at?->diffInMilliseconds(now()) ?? 0));

        $log->forceFill([
            'status' => $status,
            'finished_at' => now(),
            'duration_ms' => $durationMs,
            'memory_mb' => $memoryMb === null ? $log->memory_mb : round($memoryMb, 2),
            'output' => $output === '' ? null : $this->tail($output),
            'error_text' => $error,
            'pid' => null,
        ])->save();

        // is_one_time / is_active from the cached registry (toggling them flushes it), so closing a run reads no cron row.
        $cron = $log->cron_master_id === null ? null : CronMaster::cached()->firstWhere('cron_master_id', $log->cron_master_id);

        if ($cron instanceof CronMaster) {
            // One UPDATE computed by the database, so two runs finishing together cannot lose a count.
            $avg = $cron->getConnection()->raw('(coalesce(avg_duration_ms, 0) * total_runs + ' . $durationMs . ') / (total_runs + 1)');
            CronMaster::query()->whereKey($cron->cron_master_id)->update([
                'avg_duration_ms' => $avg,
                'total_runs' => $cron->getConnection()->raw('total_runs + 1'),
                'success_count' => $cron->getConnection()->raw('success_count + ' . ($status === 'success' ? 1 : 0)),
                'failed_count' => $cron->getConnection()->raw('failed_count + ' . ($status === 'failed' ? 1 : 0)),
                'last_status' => $status,
                'last_duration_ms' => $durationMs,
                'is_active' => ! $cron->is_one_time && $cron->is_active,
            ]);

            if ($cron->is_one_time) {
                CronMaster::flushCache();
            }
        }
    }

    private function tail(string $output): string
    {
        return strlen($output) > self::OUTPUT_LIMIT ? '…' . substr($output, -self::OUTPUT_LIMIT) : $output;
    }

    /** Peak resident memory of a running process (Linux /proc); 0 when it cannot be read. */
    private function peakMemoryKb(int $pid): int
    {
        $status = @file_get_contents("/proc/{$pid}/status");

        return $status !== false && preg_match('/^VmHWM:\s+(\d+)/m', $status, $m) === 1 ? (int) $m[1] : 0;
    }

    private function markCronRunning(?int $cronId): void
    {
        if ($cronId !== null) {
            CronMaster::query()->whereKey($cronId)->update(['last_run_at' => now(), 'last_status' => 'running']);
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
