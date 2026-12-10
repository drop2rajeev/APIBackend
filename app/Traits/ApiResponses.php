<?php

declare(strict_types=1);

namespace App\Traits;

use App\Exceptions\ExceptionHandler;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Every API response: { message, data, meta?, errors? }; reading an empty list answers "No Record Found", a change keeps its own message.
 */
trait ApiResponses
{
    protected function respondSuccess(
        mixed $data = null,
        string $message = 'Request successful',
        string|int $status = Response::HTTP_OK,
        array $meta = [],
    ): JsonResponse {
        return $this->formatResponse($data, $message, $status, null, $meta);
    }

    protected function respondCreated(mixed $data = null, string $message = 'Resource created'): JsonResponse
    {
        return $this->formatResponse($data, $message, Response::HTTP_CREATED);
    }

    protected function respondError(
        string $message = 'Internal Server Error',
        string|int $status = Response::HTTP_BAD_REQUEST,
        mixed $exceptionData = null,
    ): JsonResponse {
        return $this->formatResponse(null, $message, $status, $exceptionData);
    }

    protected function respondNotFound(string $message = 'Resource not found'): JsonResponse
    {
        return $this->formatResponse(null, $message, Response::HTTP_NOT_FOUND);
    }

    protected function respondUnauthorized(string $message = 'Unauthorized'): JsonResponse
    {
        return $this->formatResponse(null, $message, Response::HTTP_UNAUTHORIZED);
    }

    protected function respondForbidden(string $message = 'Forbidden'): JsonResponse
    {
        return $this->formatResponse(null, $message, Response::HTTP_FORBIDDEN);
    }

    /** The first field error becomes the message, so a frontend can show one line without reading errors. */
    protected function respondValidationError(
        array $errors,
        string $message = 'Validation failed',
        string|int $status = Response::HTTP_UNPROCESSABLE_ENTITY,
    ): JsonResponse {
        $message = $errors === [] ? $message : (string) collect($errors)->flatten()->first();

        return $this->formatResponse(null, $message, $status, $errors);
    }

    /** A controller's catch answers exactly like an uncaught exception; $message replaces only a 5xx text. */
    protected function respondException(Throwable $exception, ?string $message = null): JsonResponse
    {
        return $this->exceptionHandler()->handle($exception, request(), $message)
            ?? $this->respondError($message ?? 'Internal Server Error', Response::HTTP_INTERNAL_SERVER_ERROR);
    }

    private function formatResponse(
        mixed $data = null,
        string $message = '',
        string|int $status = Response::HTTP_OK,
        mixed $exceptionData = null,
        array $meta = [],
    ): JsonResponse {
        $handler = $this->exceptionHandler();
        $resolvedData = $this->resolveData($data);

        // Only a read (GET) of an empty list says so; "Invite accepted." stays, even when no invites are left.
        $isEmptyList = is_countable($resolvedData) && count($resolvedData) === 0;
        if ($isEmptyList && request()->isMethodSafe()) {
            $message = 'No Record Found';
        }

        $response = ['message' => $message, 'data' => $resolvedData];

        // An explicit meta (e.g. a proxied list) wins over the paginator's own.
        $resolvedMeta = $meta !== [] ? $meta : $this->resolveMeta($data);
        if ($resolvedMeta !== null) {
            $response['meta'] = $resolvedMeta;
        }

        if ($data instanceof JsonResource && $data->additional !== []) {
            $response = array_merge($response, $data->additional);
        }

        $verifiedStatus = $handler->getValidStatus($status);

        // A 5xx's detail (exception text, SQL, trace) leaves the server only with debug on.
        if ($exceptionData && ($verifiedStatus < 500 || config('app.debug'))) {
            $response['errors'] = $exceptionData;
        }

        // Only a non-4xx error can be a system issue: a 4xx never builds an exception (and its backtrace) just to be ignored.
        $rawStatus = (int) $status;
        if (($rawStatus < 200 || $rawStatus >= 400) && ($rawStatus < 400 || $rawStatus >= 500)) {
            $detail = is_string($exceptionData) && $exceptionData !== '' ? ' — '.$exceptionData : '';

            $handler->reportSystemError(
                exception: new RuntimeException(trim($message.$detail), $rawStatus),
                fromResponse: true,
            );
        }

        return response()->json($response, $verifiedStatus);
    }

    /** Inside ExceptionHandler itself no second instance is built. */
    private function exceptionHandler(): ExceptionHandler
    {
        return $this instanceof ExceptionHandler ? $this : app(ExceptionHandler::class);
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

    /** Page-based lists give current_page (+ total / total_pages when counted, has_more_pages when not); cursor lists give the cursors. */
    private function resolveMeta(mixed $data): ?array
    {
        $paginator = $data instanceof ResourceCollection ? $data->resource : $data;

        if (! $paginator instanceof Paginator && ! $paginator instanceof CursorPaginator) {
            return null;
        }

        $meta = [
            'per_page' => $paginator->perPage(),
            'count' => count($paginator->items()),
        ];

        if ($paginator instanceof LengthAwarePaginator) {
            return $meta + [
                'total' => $paginator->total(),
                'current_page' => $paginator->currentPage(),
                'total_pages' => $paginator->lastPage(),
            ];
        }

        if ($paginator instanceof Paginator) {
            return $meta + [
                'current_page' => $paginator->currentPage(),
                'has_more_pages' => $paginator->hasMorePages(),
            ];
        }

        return $meta + [
            'next_cursor' => $paginator->nextCursor()?->encode(),
            'prev_cursor' => $paginator->previousCursor()?->encode(),
        ];
    }
}
