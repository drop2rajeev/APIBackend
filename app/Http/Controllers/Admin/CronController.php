<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Cron;
use App\Models\CronLog;
use App\Services\CronService;
use Cron\CronExpression;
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
        $crons = Cron::query()->orderByDesc('is_active')->orderBy('name')->get();

        return view('admin.crons.index', [
            'crons' => $crons,
            'editing' => $request->filled('edit') ? $crons->firstWhere('cron_id', (int) $request->query('edit')) : null,
            'logs' => CronLog::query()->with(['cron:cron_id,name', 'admin:admin_id,name'])->latest('cron_log_id')->limit(15)->get(),
            'commands' => $this->cronService->availableCommands(),
            'cronService' => $this->cronService,
            'todayRuns' => CronLog::query()->where('created_at', '>=', today())->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $cron = Cron::query()->create([...$this->validated($request), 'created_by' => $request->user('admin')->admin_id]);

        return redirect()->route('admin.crons.index')->with('status', "Cron \"{$cron->name}\" registered. Next run: {$this->cronService->nextRunAt($cron)}.");
    }

    public function update(Request $request, Cron $cron): RedirectResponse
    {
        $cron->update([...$this->validated($request), 'updated_by' => $request->user('admin')->admin_id]);

        return redirect()->route('admin.crons.index')->with('status', "Cron \"{$cron->name}\" updated.");
    }

    public function toggle(Request $request, Cron $cron): RedirectResponse
    {
        $cron->update(['is_active' => ! $cron->is_active, 'updated_by' => $request->user('admin')->admin_id]);

        return back()->with('status', "Cron \"{$cron->name}\" " . ($cron->is_active ? 'resumed.' : 'paused.'));
    }

    public function destroy(Cron $cron): RedirectResponse
    {
        $cron->delete();

        return redirect()->route('admin.crons.index')->with('status', "Cron \"{$cron->name}\" deleted. Its run history is kept.");
    }

    public function runCron(Request $request, Cron $cron): RedirectResponse
    {
        return $this->queueRun($request, $cron->command, $cron);
    }

    public function runCommand(Request $request): RedirectResponse
    {
        $command = (string) $request->validateWithBag('run', ['run_command' => ['required', 'string', 'max:255']])['run_command'];

        return $this->queueRun($request, $command, null);
    }

    public function showLog(CronLog $cronLog): View
    {
        return view('admin.crons.log', ['log' => $cronLog->load(['cron:cron_id,name', 'admin:admin_id,name'])]);
    }

    private function queueRun(Request $request, string $command, ?Cron $cron): RedirectResponse
    {
        try {
            $log = $this->cronService->runManually($command, $cron, $request->user('admin')->admin_id);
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
