<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers\Admin;

use App\Modules\Catalog\Actions\CreateEvent;
use App\Modules\Catalog\Actions\UpdateEvent;
use App\Modules\Catalog\Enums\EventStatus;
use App\Modules\Catalog\Http\Requests\StoreEventRequest;
use App\Modules\Catalog\Http\Requests\UpdateEventRequest;
use App\Modules\Catalog\Http\Resources\EventResource;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class EventController
{
    public function index(Request $request, TenantContext $context): AnonymousResourceCollection
    {
        $query = $context->tenant()->events()->orderBy('starts_at');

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

    public function destroy(int $event, TenantContext $context): Response
    {
        $tenant = $context->tenant();
        Gate::authorize('manageCatalog', $tenant);

        $model = $tenant->events()->findOrFail($event);
        $model->delete();

        return new Response(status: 204);
    }
}
