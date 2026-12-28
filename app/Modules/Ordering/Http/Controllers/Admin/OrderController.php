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

final class OrderController
{
    public function index(Request $request, TenantContext $context): AnonymousResourceCollection
    {
        $query = $context->tenant()
            ->orders()
            ->with('items')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $eventId = $request->query('event_id');
        if (is_string($eventId) && ctype_digit($eventId)) {
            $query->where('event_id', (int) $eventId);
        }

        $status = $request->query('status');
        if (is_string($status) && OrderStatus::tryFrom($status) !== null) {
            $query->where('status', $status);
        }

        $email = $request->query('customer_email');
        if (is_string($email) && trim($email) !== '') {
            $query->where('customer_email', trim($email));
        }

        $from = $request->query('from');
        if (is_string($from) && trim($from) !== '') {
            $query->where('created_at', '>=', CarbonImmutable::parse($from)->utc());
        }

        $to = $request->query('to');
        if (is_string($to) && trim($to) !== '') {
            $query->where('created_at', '<=', CarbonImmutable::parse($to)->utc());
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
