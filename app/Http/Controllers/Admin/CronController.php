<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApplicationLog;
use App\Models\CronLog;
use App\Models\CronMaster;
use App\Services\CronService;
use Exception;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * @author  Rajeev Prakash
 * @purpose Admin panel cron module: register / edit / pause / delete crons, run a cron or any allowed Artisan command, view run output.
 */
final class CronController extends Controller
{
    public function __construct(private readonly CronService $cronService) {}

    public function index(Request $request): View
    {
        // From the DB, not CronMaster::cached(): run totals / last status change with every run and are not in the cached copy.
        $crons = CronMaster::query()->orderByDesc('is_active')->orderBy('name')->get();

        return view('admin.crons.index', [
            'crons' => $crons,
            'editing' => $request->filled('edit') ? $crons->firstWhere('cron_master_id', (int) $request->query('edit')) : null,
            'logs' => CronLog::query()->with(['cron:cron_master_id,name', 'admin:admin_id,name'])->latest('cron_log_id')->limit(15)->get(),
            'commands' => $this->cronService->availableCommands(),
            'cronService' => $this->cronService,
            'todayRuns' => CronLog::query()->where('created_at', '>=', today())->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $cron = CronMaster::query()->create([...$this->validated($request), 'created_by' => $request->user('admin')->admin_id]);
        ApplicationLog::record('cron', 'created', $cron->cron_master_id, ['new' => $cron->only(['name', 'command', 'frequency', 'schedule_config', 'without_overlapping', 'run_in_background', 'is_one_time'])]);

        return redirect()->route('admin.crons.index')->with('status', "Cron \"{$cron->name}\" registered. Next run: {$this->cronService->nextRunAt($cron)}.");
    }

    public function update(Request $request, CronMaster $cron): RedirectResponse
    {
        $cron->update([...$this->validated($request), 'updated_by' => $request->user('admin')->admin_id]);

        if ($changes = ApplicationLog::diff($cron)) {
            ApplicationLog::record('cron', 'updated', $cron->cron_master_id, ['name' => $cron->name, 'changes' => $changes]);
        }

        return redirect()->route('admin.crons.index')->with('status', "Cron \"{$cron->name}\" updated.");
    }

    public function toggle(Request $request, CronMaster $cron): RedirectResponse
    {
        $cron->update(['is_active' => ! $cron->is_active, 'updated_by' => $request->user('admin')->admin_id]);
        ApplicationLog::record('cron', $cron->is_active ? 'resumed' : 'paused', $cron->cron_master_id, ['name' => $cron->name]);

        return back()->with('status', "Cron \"{$cron->name}\" " . ($cron->is_active ? 'resumed.' : 'paused.'));
    }

    public function destroy(CronMaster $cron): RedirectResponse
    {
        $cron->delete();
        ApplicationLog::record('cron', 'deleted', $cron->cron_master_id, ['old' => $cron->only(['name', 'command', 'frequency', 'schedule_config'])]);

        return redirect()->route('admin.crons.index')->with('status', "Cron \"{$cron->name}\" deleted. Its run history is kept.");
    }

    public function runCron(Request $request, CronMaster $cron): RedirectResponse
    {
        return $this->queueRun($request, $cron->command, $cron);
    }

    /** Same command again as a new manual run; a deleted cron's run comes back as an ad-hoc command. */
    public function rerun(Request $request, CronLog $cronLog): RedirectResponse
    {
        $cron = $cronLog->cron;

        return $this->queueRun($request, $cronLog->command, $cron?->trashed() ? null : $cron, $cronLog->cron_log_id);
    }

    public function runCommand(Request $request): RedirectResponse
    {
        $command = (string) $request->validateWithBag('run', ['run_command' => ['required', 'string', 'max:255']])['run_command'];

        return $this->queueRun($request, $command, null);
    }

    public function show(Request $request, CronMaster $cron): View
    {
        // The status counts already add up to the total, so the pager gets it instead of running its own COUNT.
        $statusCounts = CronLog::query()->where('cron_master_id', $cron->cron_master_id)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return view('admin.crons.show', [
            'cron' => $cron,
            'cronService' => $this->cronService,
            'runs' => CronLog::query()->with('admin:admin_id,name')->where('cron_master_id', $cron->cron_master_id)->latest('cron_log_id')
                ->paginate(25, total: (int) $statusCounts->sum())->withQueryString(),
            'statusCounts' => $statusCounts,
        ]);
    }

    /** Two ways (V3 cron logs page): "By cron" lists the master crons with their totals; "All runs" lists every run, filterable down to one cron. */
    public function logs(Request $request): View
    {
        if ($request->query('view') === 'master') {
            return view('admin.crons.logs', [
                'view' => 'master',
                'crons' => CronMaster::withTrashed()->orderByDesc('is_active')->orderBy('name')->get(),
                'adhocCount' => CronLog::query()->whereNull('cron_master_id')->count(),
            ]);
        }

        $filters = $request->validate([
            'cron_master_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:queued,running,success,failed,stopped'],
            'trigger_type' => ['nullable', 'in:schedule,manual'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'command' => ['nullable', 'string', 'max:100'],
        ]);

        $query = CronLog::query()
            ->when($filters['cron_master_id'] ?? null, fn ($q, $id) => (int) $id === -1 ? $q->whereNull('cron_master_id') : $q->where('cron_master_id', (int) $id))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['trigger_type'] ?? null, fn ($q, $trigger) => $q->where('trigger_type', $trigger))
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->where('created_at', '>=', $from . ' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->where('created_at', '<=', $to . ' 23:59:59'))
            ->when($filters['command'] ?? null, fn ($q, $command) => $q->where('command', 'like', '%' . $command . '%'));

        $statusCounts = (clone $query)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $crons = CronMaster::withTrashed()->orderBy('name')->get(['cron_master_id', 'name']);
        $logs = (clone $query)->with('admin:admin_id,name')->latest('cron_log_id')->paginate(25, total: (int) $statusCounts->sum())->withQueryString();
        // Each log's cron comes from the filter list already loaded, not a second query.
        $cronsById = $crons->keyBy('cron_master_id');
        $logs->getCollection()->each(static fn (CronLog $log) => $log->setRelation('cron', $cronsById->get($log->cron_master_id)));

        return view('admin.crons.logs', [
            'view' => 'all',
            'logs' => $logs,
            'statusCounts' => $statusCounts,
            'crons' => $crons,
            'filters' => $filters,
        ]);
    }

    public function bulkStatus(Request $request): RedirectResponse
    {
        $data = $request->validate(['cron_ids' => ['required', 'array', 'min:1'], 'cron_ids.*' => ['integer'], 'action' => ['required', 'in:pause,resume']]);

        $count = CronMaster::query()->whereIn('cron_master_id', $data['cron_ids'])->update(['is_active' => $data['action'] === 'resume', 'updated_by' => $request->user('admin')->admin_id]);
        // A mass update skips model events, so the cached schedule is dropped here.
        CronMaster::flushCache();
        ApplicationLog::record('cron', $data['action'] === 'resume' ? 'bulk_resumed' : 'bulk_paused', null, ['cron_ids' => array_map(intval(...), $data['cron_ids']), 'count' => $count]);

        return back()->with('status', "{$count} cron(s) " . ($data['action'] === 'resume' ? 'resumed.' : 'paused.'));
    }

    public function stop(Request $request, CronLog $cronLog): RedirectResponse
    {
        try {
            $this->cronService->stopRun($cronLog, $request->user('admin')->admin_id);
            ApplicationLog::record('cron_run', 'stopped', $cronLog->cron_log_id, ['command' => $cronLog->command, 'cron_master_id' => $cronLog->cron_master_id]);
        } catch (Exception $e) {
            return back()->withErrors(['stop' => $e->getMessage()]);
        }

        return back()->with('status', "Run #{$cronLog->cron_log_id} stopped.");
    }

    public function showLog(CronLog $cronLog): View
    {
        return view('admin.crons.log', ['log' => $cronLog->load(['cron:cron_master_id,name', 'admin:admin_id,name'])]);
    }

    private function queueRun(Request $request, string $command, ?CronMaster $cron, ?int $rerunOf = null): RedirectResponse
    {
        try {
            $log = $this->cronService->runManually($command, $cron, $request->user('admin')->admin_id);
            ApplicationLog::record('cron_run', $rerunOf ? 'rerun' : ($cron ? 'run_now' : 'command_run'), $log->cron_log_id, array_filter(['command' => $log->command, 'cron_master_id' => $cron?->cron_master_id, 'rerun_of' => $rerunOf]));
        } catch (Exception $e) {
            // Own error bag, so the message shows under the Run box and not under the cron form's command field.
            return back()->withInput()->withErrors(['run_command' => $e->getMessage()], 'run');
        }

        return redirect()->route('admin.crons.logs.show', $log)->with('status', 'Queued. A worker picks it up in a moment; this page refreshes until it finishes.');
    }

    /** @throws ValidationException 422 on any invalid field, unknown / blocked command or an unusable schedule */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'command' => ['required', 'string', 'max:255'],
            'frequency' => ['required', 'in:daily,weekly,monthly,custom'],
            'time' => ['required_unless:frequency,custom', 'nullable', 'date_format:H:i'],
            'week_days' => ['required_if:frequency,weekly', 'array'],
            'week_days.*' => ['integer', 'between:0,6'],
            'month_days' => ['required_if:frequency,monthly', 'nullable', 'string', 'regex:/^\s*([1-9]|[12]\d|3[01])(\s*,\s*([1-9]|[12]\d|3[01]))*\s*$/'],
            'expression' => ['required_if:frequency,custom', 'nullable', 'string', 'max:100'],
        ], ['month_days.regex' => 'Month days must be numbers from 1 to 31, separated by commas, e.g. 1,15.']);

        try {
            $this->cronService->assertRunnable($data['command']);
        } catch (Exception $e) {
            throw ValidationException::withMessages(['command' => $e->getMessage()]);
        }

        $config = match ($data['frequency']) {
            'daily' => ['time' => $data['time']],
            'weekly' => ['days' => array_map(intval(...), $data['week_days']), 'time' => $data['time']],
            'monthly' => ['days' => array_map(intval(...), explode(',', (string) $data['month_days'])), 'time' => $data['time']],
            'custom' => ['expression' => trim((string) $data['expression'])],
        };

        if ($this->cronService->expression($data['frequency'], $config) === null) {
            throw ValidationException::withMessages(['expression' => 'This is not a valid 5-field cron expression, e.g. */15 * * * *.']);
        }

        return [
            'name' => $data['name'],
            'command' => trim($data['command']),
            'frequency' => $data['frequency'],
            'schedule_config' => $config,
            'without_overlapping' => $request->boolean('without_overlapping'),
            'run_in_background' => $request->boolean('run_in_background'),
            'is_one_time' => $request->boolean('is_one_time'),
        ];
    }
}
