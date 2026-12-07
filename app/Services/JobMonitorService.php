<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\FailedJob;
use App\Models\QueueJob;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * @author  Rajeev Prakash
 * @purpose Queue monitor (V3 JobMonitorService) on the database queue: live counts per queue, delete a waiting job, and failed-job retry / edited retry / delete / retry all / flush.
 */
final class JobMonitorService
{
    private const int RETRY_BATCH = 200;

    /** Keys a payload must keep when an admin edits it before a retry. */
    private const array STRUCTURAL_KEYS = ['uuid', 'displayName', 'job', 'data'];

    /** @return array<string, array{waiting: int, delayed: int, running: int}> counts per queue, one grouped query. */
    public function queueSummary(): array
    {
        $now = now()->getTimestamp();

        return QueueJob::query()
            // *_count aliases: "delayed" is a reserved word in MySQL.
            ->selectRaw('queue,
                sum(case when reserved_at is null and available_at <= ? then 1 else 0 end) as waiting_count,
                sum(case when reserved_at is null and available_at > ? then 1 else 0 end) as delayed_count,
                sum(case when reserved_at is not null then 1 else 0 end) as running_count', [$now, $now])
            ->groupBy('queue')->orderBy('queue')->get()
            ->mapWithKeys(fn ($row): array => [$row->queue => ['waiting' => (int) $row->waiting_count, 'delayed' => (int) $row->delayed_count, 'running' => (int) $row->running_count]])
            ->all();
    }

    /** @throws Exception 422 when the job is already running (a worker holds it) */
    public function deleteWaiting(QueueJob $job): void
    {
        if ($job->reserved_at !== null) {
            throw new Exception('This job is running on a worker and cannot be deleted now.', 422);
        }

        $job->delete();
    }

    /** @throws Exception 404 when the failed job no longer exists */
    public function retry(string $uuid): void
    {
        $this->pushBack($this->failedJob($uuid), null);
    }

    /** @throws Exception 422 when the edited payload is invalid, 404 when the failed job no longer exists */
    public function retryEdited(string $uuid, string $editedJson): void
    {
        $this->pushBack($this->failedJob($uuid), $editedJson);
    }

    public function delete(string $uuid): void
    {
        app('queue.failer')->forget($uuid);
    }

    /** Oldest first, at most RETRY_BATCH per click so the request stays inside the 2-second budget; click again for the rest. */
    public function retryAll(): int
    {
        $count = 0;

        // One read for the whole batch; each job then costs only its conditional delete + push.
        foreach (FailedJob::query()->orderBy('id')->limit(self::RETRY_BATCH)->get(['uuid', 'connection', 'queue', 'payload']) as $job) {
            try {
                $this->pushBack($job, null);
                $count++;
            } catch (Exception $e) {
                // Already retried by another admin: skip it instead of failing the whole batch.
                if ($e->getCode() !== 409) {
                    throw $e;
                }
            }
        }

        return $count;
    }

    public function flushAll(): int
    {
        return FailedJob::query()->delete();
    }

    /** Push the stored (or edited) payload back on its original connection / queue with fresh retry fields, then forget the failure (V3 pushBack). */
    private function pushBack(object $job, ?string $editedJson): void
    {
        $uuid = $job->uuid;
        $original = json_decode($job->payload, true) ?: [];
        $payload = $editedJson === null ? $original : $this->validateEditedPayload($editedJson, $original);
        $payload['uuid'] = (string) Str::uuid();
        $payload['attempts'] = 0;
        $payload['retry_of'] = $uuid;

        // Forget first and push only if this request removed the row: a double click or a second admin cannot push the job twice.
        // In one transaction, so a failed push puts the failure back (and with the database queue the two are fully atomic).
        DB::transaction(static function () use ($uuid, $job, $payload): void {
            if (! app('queue.failer')->forget($uuid)) {
                throw new Exception('This job was already retried or deleted.', 409);
            }

            Queue::connection($job->connection)->pushRaw(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $job->queue);
        });
    }

    /** @throws Exception 404 when the failed job no longer exists */
    private function failedJob(string $uuid): object
    {
        return app('queue.failer')->find($uuid) ?? throw new Exception('Failed job not found.', 404);
    }

    /**
     * @author  Rajeev Prakash
     * @purpose An edited payload may change values only: same structure, same job, and no PHP class the original did not already contain (blocks object-injection gadgets).
     * @throws Exception 422 on invalid JSON, a removed key, a changed job, a new class, or a command that no longer unserializes
     */
    private function validateEditedPayload(string $editedJson, array $original): array
    {
        $decoded = json_decode($editedJson, true);

        if (! is_array($decoded)) {
            throw new Exception('The edited payload is not valid JSON.', 422);
        }

        foreach (self::STRUCTURAL_KEYS as $key) {
            if (array_key_exists($key, $original) && ! array_key_exists($key, $decoded)) {
                throw new Exception("The edited payload is missing the required key [{$key}].", 422);
            }
        }

        if (($decoded['displayName'] ?? null) !== ($original['displayName'] ?? null) || ($decoded['job'] ?? null) !== ($original['job'] ?? null)) {
            throw new Exception('The job class cannot be changed; only its data can be edited.', 422);
        }

        $editedCommand = $decoded['data']['command'] ?? null;

        if (is_string($editedCommand) && str_starts_with($editedCommand, 'O:')) {
            $allowed = $this->classesIn((string) ($original['data']['command'] ?? ''));
            $added = array_diff($this->classesIn($editedCommand), $allowed);

            if ($added !== []) {
                throw new Exception('The edited payload adds a PHP class the original job did not use: ' . implode(', ', $added) . '.', 422);
            }

            if (@unserialize($editedCommand, ['allowed_classes' => $allowed]) === false) {
                throw new Exception('The job command in the edited payload could not be deserialized.', 422);
            }
        }

        return $decoded;
    }

    /** @return string[] class names a PHP-serialized string instantiates. */
    private function classesIn(string $serialized): array
    {
        preg_match_all('/(?:^|[;{:])[OC]:\d+:"([^"]+)"/', $serialized, $matches);

        return array_values(array_unique($matches[1]));
    }
}
