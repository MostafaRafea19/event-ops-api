<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Http\Controllers\Admin;

use App\Modules\Ordering\Actions\CancelOrder;
use App\Modules\Ordering\Enums\OrderStatus;
use App\Modules\Ordering\Http\Resources\OrderResource;
use App\Modules\Tenancy\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class OrderController
{
    public function index(Request $request, TenantContext $context): AnonymousResourceCollection
    {
        /** @var array{event_id?: int|string, status?: string, customer_email?: string, from?: string, to?: string} $filters */
        $filters = $request->validate([
            'event_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::enum(OrderStatus::class)],
            'customer_email' => ['sometimes', 'string', 'max:255'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
        ]);

        $query = $context->tenant()
            ->orders()
            ->with('items')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (isset($filters['event_id'])) {
            $query->where('event_id', (int) $filters['event_id']);
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['customer_email']) && trim($filters['customer_email']) !== '') {
            $query->where('customer_email', trim($filters['customer_email']));
        }

        if (isset($filters['from'])) {
            $query->where('created_at', '>=', CarbonImmutable::parse($filters['from'])->utc());
        }

        if (isset($filters['to'])) {
            $query->where('created_at', '<=', CarbonImmutable::parse($filters['to'])->utc());
        }

        return OrderResource::collection($query->cursorPaginate(25));
    }

    public function show(int $order, TenantContext $context): OrderResource
    {
        $model = $context->tenant()->orders()->with('items')->findOrFail($order);

        return new OrderResource($model);
    }

    public function cancel(int $order, TenantContext $context, CancelOrder $action): OrderResource
    {
        $tenant = $context->tenant();
        Gate::authorize('manageOrders', $tenant);

        $cancelled = $action->handle($tenant->id, $order);

        return new OrderResource($cancelled);
    }
}
