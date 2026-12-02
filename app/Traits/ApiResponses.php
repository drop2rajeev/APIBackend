<?php

declare(strict_types=1);

namespace App\Traits;

use App\Exceptions\ExceptionHandler;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * @author  Rajeev Prakash
 * @purpose The single builder of every API JSON response: { message, data, meta?, errors? } — used by controllers and ExceptionHandler.
 */
trait ApiResponses
{
    /** 4xx statuses the API answers with; any other non-2xx/5xx code becomes 500. */
    private const array CLIENT_STATUSES = [400, 401, 402, 403, 404, 405, 409, 422, 429];

    protected function respondSuccess(mixed $data = null, string $message = 'Request successful', int $status = Response::HTTP_OK): JsonResponse
    {
        return $this->formatResponse($data, $message, $status);
    }

    protected function respondCreated(mixed $data = null, string $message = 'Resource created'): JsonResponse
    {
        return $this->formatResponse($data, $message, Response::HTTP_CREATED);
    }

    /** A 5xx built here without an exception still alerts, unless this request already alerted. */
    protected function respondError(string $message, int $status = Response::HTTP_BAD_REQUEST, mixed $errors = null, array $headers = []): JsonResponse
    {
        $status = $this->validStatus($status);

        if ($status >= 500) {
            app(ExceptionHandler::class)->reportResponse($message, $status);
        }

        return $this->formatResponse(null, $message, $status, $errors, $headers);
    }

    protected function respondNotFound(string $message = 'Resource not found'): JsonResponse
    {
        return $this->respondError($message, Response::HTTP_NOT_FOUND);
    }

    protected function respondUnauthorized(string $message = 'Unauthenticated'): JsonResponse
    {
        return $this->respondError($message, Response::HTTP_UNAUTHORIZED);
    }

    protected function respondForbidden(string $message = 'Forbidden'): JsonResponse
    {
        return $this->respondError($message, Response::HTTP_FORBIDDEN);
    }

    /** 422 whose message is the first error, so the frontend can show it directly. */
    protected function respondValidationError(array $errors, ?string $message = null): JsonResponse
    {
        $message ??= (string) (collect($errors)->flatten()->first() ?? 'Validation failed');

        return $this->formatResponse(null, $message, Response::HTTP_UNPROCESSABLE_ENTITY, $errors);
    }

    /** For a caught exception: reports system faults (log + alert), then answers exactly as an uncaught one would; $message replaces only 5xx text. */
    protected function respondException(Throwable $exception, ?string $message = null): JsonResponse
    {
        if (app(ExceptionHandler::class)->isSystemIssue($exception)) {
            report($exception);
        }

        return app(ExceptionHandler::class)->toResponse($exception, $message);
    }

    protected function validStatus(int $status): int
    {
        return ($status >= 200 && $status <= 299) || ($status >= 500 && $status <= 599) || in_array($status, self::CLIENT_STATUSES, true)
            ? $status
            : Response::HTTP_INTERNAL_SERVER_ERROR;
    }

    private function formatResponse(mixed $data, string $message, int $status, mixed $errors = null, array $headers = []): JsonResponse
    {
        $resolved = $this->resolveData($data);

        if (is_countable($resolved) && count($resolved) === 0) {
            $message = 'No Record Found';
        }

        $body = ['message' => $message, 'data' => $resolved];

        if ($meta = $this->resolveMeta($data)) {
            $body['meta'] = $meta;
        }

        if ($data instanceof JsonResource && $data->additional !== []) {
            $body += $data->additional;
        }

        if ($errors !== null) {
            $body['errors'] = $errors;
        }

        return new JsonResponse($body, $status, $headers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function resolveData(mixed $data): mixed
    {
        return match (true) {
            $data instanceof ResourceCollection => $data->collection,
            $data instanceof JsonResource => $data->resolve(),
            $data instanceof Paginator, $data instanceof CursorPaginator => $data->items(),
            default => $data ?? (object) [],
        };
    }

    private function resolveMeta(mixed $data): ?array
    {
        $paginator = $data instanceof ResourceCollection ? $data->resource : $data;

        if (! $paginator instanceof Paginator && ! $paginator instanceof CursorPaginator) {
            return null;
        }

        $meta = ['per_page' => $paginator->perPage(), 'count' => $paginator->count()];

        if ($paginator instanceof LengthAwarePaginator) {
            $meta += ['total' => $paginator->total(), 'current_page' => $paginator->currentPage(), 'total_pages' => $paginator->lastPage()];
        }

        if ($paginator instanceof CursorPaginator) {
            $meta += ['next_cursor' => $paginator->nextCursor()?->encode(), 'prev_cursor' => $paginator->previousCursor()?->encode()];
        }

        return $meta;
    }
}
