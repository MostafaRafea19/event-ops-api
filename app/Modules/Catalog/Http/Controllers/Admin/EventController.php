<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers\Admin;

use App\Http\Responses\ProblemDetails;
use App\Modules\Catalog\Actions\CreateEvent;
use App\Modules\Catalog\Actions\UpdateEvent;
use App\Modules\Catalog\Enums\EventStatus;
use App\Modules\Catalog\Http\Requests\StoreEventRequest;
use App\Modules\Catalog\Http\Requests\UpdateEventRequest;
use App\Modules\Catalog\Http\Resources\EventResource;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class EventController
{
    public function index(Request $request, TenantContext $context): AnonymousResourceCollection
    {
        $query = $context->tenant()->events()->orderBy('starts_at')->orderBy('id');

        $status = $request->query('status');
        if (is_string($status) && EventStatus::tryFrom($status) !== null) {
            $query->where('status', $status);
        }

        return EventResource::collection($query->cursorPaginate(25));
    }

    public function store(
        StoreEventRequest $request,
        TenantContext $context,
        CreateEvent $action,
    ): JsonResponse {
        $tenant = $context->tenant();
        Gate::authorize('manageCatalog', $tenant);

        $event = $action->handle($tenant, $request->validated());

        return (new EventResource($event))->response($request)->setStatusCode(201);
    }

    public function show(int $event, TenantContext $context): EventResource
    {
        $model = $context->tenant()->events()->findOrFail($event);

        return new EventResource($model);
    }

    public function update(
        UpdateEventRequest $request,
        int $event,
        TenantContext $context,
        UpdateEvent $action,
    ): EventResource {
        $tenant = $context->tenant();
        Gate::authorize('manageCatalog', $tenant);

        $model = $tenant->events()->findOrFail($event);

        return new EventResource($action->handle($model, $request->validated()));
    }

    public function destroy(int $event, TenantContext $context): Response|JsonResponse
    {
        $tenant = $context->tenant();
        Gate::authorize('manageCatalog', $tenant);

        $model = $tenant->events()->findOrFail($event);

        try {
            DB::transaction(static function () use ($model): void {
                $model->delete();
            });
        } catch (QueryException $e) {
            if (in_array((string) $e->getCode(), ['23000', '23503'], true)) {
                return ProblemDetails::conflict('Cannot delete an event that has existing orders.');
            }

            throw $e;
        }

        return new Response(status: 204);
    }
}
