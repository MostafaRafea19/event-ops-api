<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;

final class ProblemDetails
{
    /**
     * @param  array<string, mixed>  $extensions
     * @param  array<string, string>  $headers
     */
    public static function make(
        int $status,
        string $title,
        ?string $detail = null,
        ?string $type = null,
        array $extensions = [],
        array $headers = [],
    ): JsonResponse {
        $payload = array_filter([
            'type' => $type ?? 'about:blank',
            'title' => $title,
            'status' => $status,
            'detail' => $detail,
        ], static fn (mixed $value): bool => $value !== null);

        return new JsonResponse(
            data: [...$payload, ...$extensions],
            status: $status,
            headers: [
                ...$headers,
                'Content-Type' => 'application/problem+json',
            ],
        );
    }

    public static function badRequest(string $detail): JsonResponse
    {
        return self::make(400, 'Bad Request', $detail);
    }

    public static function unauthorized(string $detail = 'Authentication is required.'): JsonResponse
    {
        return self::make(401, 'Unauthorized', $detail);
    }

    public static function forbidden(string $detail = 'You do not have permission to perform this action.'): JsonResponse
    {
        return self::make(403, 'Forbidden', $detail);
    }

    public static function notFound(string $detail = 'The requested resource was not found.'): JsonResponse
    {
        return self::make(404, 'Not Found', $detail);
    }

    public static function conflict(string $detail): JsonResponse
    {
        return self::make(409, 'Conflict', $detail);
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    public static function validation(array $errors, string $detail = 'The given data was invalid.'): JsonResponse
    {
        return self::make(422, 'Unprocessable Content', $detail, extensions: ['errors' => $errors]);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public static function tooManyRequests(string $detail = 'Too many requests.', array $headers = []): JsonResponse
    {
        return self::make(429, 'Too Many Requests', $detail, headers: $headers);
    }
}
