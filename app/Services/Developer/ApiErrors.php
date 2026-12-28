<?php

namespace App\Services\Developer;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class ApiErrors
{
    /** @param  array<string, mixed>  $extra */
    public static function response(int $status, string $code, string $message, array $extra = [], array $headers = []): JsonResponse
    {
        return response()->json(['message' => $message, 'error' => $code] + $extra, $status, $headers + [
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public static function handles(Request $request): bool
    {
        return $request->is('api/v1', 'api/v1/*') && ! $request->is('api/v1/mikrotik', 'api/v1/mikrotik/*');
    }

    public static function render(Throwable $exception, Request $request): ?JsonResponse
    {
        if (! self::handles($request) || $exception instanceof HttpResponseException) {
            return null;
        }

        if ($exception instanceof ValidationException) {
            return self::response(422, 'validation_failed', $exception->getMessage(), ['errors' => $exception->errors()]);
        }

        if ($exception instanceof AuthorizationException) {
            return self::response(403, 'forbidden', 'This action is not allowed.');
        }

        if ($exception instanceof ModelNotFoundException) {
            return self::response(404, 'not_found', 'The requested resource was not found.');
        }

        if ($exception instanceof HttpExceptionInterface) {
            $status = $exception->getStatusCode();
            [$code, $message] = match ($status) {
                401 => ['unauthenticated', 'A valid API token is required.'],
                403 => ['forbidden', 'This action is not allowed.'],
                404 => ['not_found', 'The requested resource was not found.'],
                405 => ['method_not_allowed', 'This method is not allowed.'],
                429 => ['rate_limited', 'Too many requests.'],
                default => $status >= 500
                    ? ['server_error', 'The server could not complete this request.']
                    : ['bad_request', 'The request could not be processed.'],
            };

            return self::response($status, $code, $message, [], $exception->getHeaders());
        }

        return self::response(500, 'server_error', 'The server could not complete this request.');
    }
}
