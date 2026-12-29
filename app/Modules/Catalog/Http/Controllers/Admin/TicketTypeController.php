<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers\Admin;

use App\Http\Responses\ProblemDetails;
use App\Modules\Catalog\Actions\CreateTicketType;
use App\Modules\Catalog\Actions\UpdateTicketType;
use App\Modules\Catalog\Http\Requests\StoreTicketTypeRequest;
use App\Modules\Catalog\Http\Requests\UpdateTicketTypeRequest;
use App\Modules\Catalog\Http\Resources\TicketTypeResource;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class TicketTypeController
{
    public function index(int $event, TenantContext $context): AnonymousResourceCollection
    {
        $eventModel = $context->tenant()->events()->findOrFail($event);

        return TicketTypeResource::collection(
            $eventModel->ticketTypes()->with('event')->orderBy('id')->get(),
        );
    }

    public function store(
        StoreTicketTypeRequest $request,
        int $event,
        TenantContext $context,
        CreateTicketType $action,
    ): JsonResponse {
        $tenant = $context->tenant();
        Gate::authorize('manageCatalog', $tenant);

        $eventModel = $tenant->events()->findOrFail($event);
        $ticketType = $action->handle($eventModel, $request->validated());

        return (new TicketTypeResource($ticketType))->response($request)->setStatusCode(201);
    }

    public function update(
        UpdateTicketTypeRequest $request,
        int $event,
        int $ticketType,
        TenantContext $context,
        UpdateTicketType $action,
    ): TicketTypeResource {
        $tenant = $context->tenant();
        Gate::authorize('manageCatalog', $tenant);

        $eventModel = $tenant->events()->findOrFail($event);
        $ticketTypeModel = $eventModel->ticketTypes()
            ->where('tenant_id', $tenant->id)
            ->findOrFail($ticketType);

        return new TicketTypeResource($action->handle($ticketTypeModel, $request->validated()));
    }

    public function destroy(int $event, int $ticketType, TenantContext $context): Response|JsonResponse
    {
        $tenant = $context->tenant();
        Gate::authorize('manageCatalog', $tenant);

        $eventModel = $tenant->events()->findOrFail($event);
        $ticketTypeModel = $eventModel->ticketTypes()
            ->where('tenant_id', $tenant->id)
            ->findOrFail($ticketType);

        try {
            DB::transaction(static function () use ($ticketTypeModel): void {
                $ticketTypeModel->delete();
            });
        } catch (QueryException $e) {
            if (in_array((string) $e->getCode(), ['23000', '23503'], true)) {
                return ProblemDetails::conflict('Cannot delete a ticket type that is referenced by existing orders.');
            }

            throw $e;
        }

        return new Response(status: 204);
    }
}
