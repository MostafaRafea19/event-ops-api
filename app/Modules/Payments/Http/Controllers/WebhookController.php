<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Actions\IngestWebhook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WebhookController
{
    public function __invoke(Request $request, string $provider, IngestWebhook $action): JsonResponse
    {
        $signature = $request->header('X-Webhook-Signature');
        $timestamp = $request->header('X-Webhook-Timestamp');

        $result = $action->handle(
            provider: $provider,
            rawBody: $request->getContent(),
            signatureHeader: is_string($signature) ? $signature : '',
            timestampHeader: is_string($timestamp) ? $timestamp : '',
        );

        return new JsonResponse($result, 202);
    }
}
