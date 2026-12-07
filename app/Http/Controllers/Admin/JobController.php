<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApplicationLog;
use App\Models\FailedJob;
use App\Models\QueueJob;
use App\Services\JobMonitorService;
use Exception;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * @author  Rajeev Prakash
 * @purpose Admin panel queue jobs: live queue, delete a waiting job, failed jobs with retry / edited retry / delete / retry all / flush.
 */
final class JobController extends Controller
{
    public function __construct(private readonly JobMonitorService $jobs) {}

    public function index(Request $request): View
    {
        $queue = $request->query('queue');

        return view('admin.jobs.index', [
            'summary' => $this->jobs->queueSummary(),
            'failedCount' => FailedJob::query()->count(),
            'queue' => $queue,
            'pending' => QueueJob::query()->when($queue, fn ($q, $name) => $q->where('queue', $name))->orderByRaw('reserved_at is null')->orderBy('id')->paginate(25)->withQueryString(),
        ]);
    }

    public function destroyWaiting(QueueJob $queueJob): RedirectResponse
    {
        return $this->attempt(fn () => $this->jobs->deleteWaiting($queueJob), "Job #{$queueJob->id} deleted from the queue.", audit: ['waiting_deleted', ['job_id' => $queueJob->id, 'queue' => $queueJob->queue, 'job' => json_decode((string) $queueJob->payload, true)['displayName'] ?? null]]);
    }

    public function failed(Request $request): View
    {
        $filters = $request->validate(['queue' => ['nullable', 'string', 'max:100'], 'job' => ['nullable', 'string', 'max:150'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);

        $query = FailedJob::query()
            ->when($filters['queue'] ?? null, fn ($q, $queue) => $q->where('queue', $queue))
            ->when($filters['job'] ?? null, fn ($q, $job) => $q->where('payload', 'like', '%' . str_replace('\\', '\\\\\\\\', $job) . '%'))
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->where('failed_at', '>=', $from . ' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->where('failed_at', '<=', $to . ' 23:59:59'));

        // Both headline counts in one aggregate; "matching" is the paginator's own total, never counted twice.
        $totals = FailedJob::query()->selectRaw('count(*) as total, sum(case when failed_at >= ? then 1 else 0 end) as last24h', [now()->subDay()])->toBase()->first();
        // Unfiltered, the page total is the headline total already counted.
        $failedJobs = (clone $query)->latest('id')->paginate(20, total: array_filter($filters) === [] ? (int) $totals->total : null)->withQueryString();

        return view('admin.jobs.failed', [
            'failedJobs' => $failedJobs,
            'total' => (int) $totals->total,
            'matching' => $failedJobs->total(),
            'last24h' => (int) $totals->last24h,
            'queues' => FailedJob::query()->distinct()->orderBy('queue')->pluck('queue'),
            'filters' => $filters,
        ]);
    }

    public function showFailed(string $uuid): View
    {
        $job = FailedJob::query()->where('uuid', $uuid)->firstOrFail();
        $payload = json_decode((string) $job->payload, true) ?: [];

        return view('admin.jobs.failed-show', [
            'job' => $job,
            'attempts' => (int) ($payload['attempts'] ?? 0),
            'payloadPretty' => json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
    }

    public function retry(string $uuid): RedirectResponse
    {
        return $this->attempt(fn () => $this->jobs->retry($uuid), 'Job pushed back onto its queue.', 'admin.jobs.failed', audit: ['retried', ['uuid' => $uuid]]);
    }

    public function retryEdited(Request $request, string $uuid): RedirectResponse
    {
        $payload = (string) $request->validate(['payload' => ['required', 'string']])['payload'];

        return $this->attempt(fn () => $this->jobs->retryEdited($uuid, $payload), 'Job pushed back onto its queue with the edited payload.', 'admin.jobs.failed', audit: ['retried_edited', ['uuid' => $uuid, 'payload' => json_decode($payload, true)]]);
    }

    public function destroyFailed(string $uuid): RedirectResponse
    {
        return $this->attempt(fn () => $this->jobs->delete($uuid), 'Failed job deleted.', 'admin.jobs.failed', audit: ['failed_deleted', ['uuid' => $uuid]]);
    }

    public function retryAll(): RedirectResponse
    {
        return $this->attempt(fn () => $this->jobs->retryAll(), null, 'admin.jobs.failed', ' failed job(s) pushed back onto their queues (oldest 200 per click; click again for more).', ['retried_all', []]);
    }

    public function flushAll(): RedirectResponse
    {
        return $this->attempt(fn () => $this->jobs->flushAll(), null, 'admin.jobs.failed', ' failed job(s) deleted.', ['flushed_all', []]);
    }

    /** Runs a queue action, audits it as [action, values] and turns its result or 4xx exception into a flash message. */
    private function attempt(callable $action, ?string $message, ?string $route = null, string $countSuffix = '', array $audit = []): RedirectResponse
    {
        try {
            $result = $action();
        } catch (Exception $e) {
            return back()->withInput()->withErrors(['job' => $e->getMessage()]);
        }

        if ($audit !== []) {
            ApplicationLog::record('queue_job', $audit[0], null, [...$audit[1], ...(is_int($result) ? ['count' => $result] : [])]);
        }

        $redirect = $route ? redirect()->route($route) : back();

        return $redirect->with('status', $message ?? ((int) $result . $countSuffix));
    }
}
