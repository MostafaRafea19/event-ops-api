<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers\Admin;

use App\Modules\Catalog\Actions\UpsertPriceRule;
use App\Modules\Catalog\Http\Requests\StorePriceRuleRequest;
use App\Modules\Catalog\Http\Requests\UpdatePriceRuleRequest;
use App\Modules\Catalog\Http\Resources\PriceRuleResource;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class PriceRuleController
{
    public function index(int $event, TenantContext $context): AnonymousResourceCollection
    {
        $eventModel = $context->tenant()->events()->findOrFail($event);

        return PriceRuleResource::collection(
            $eventModel->priceRules()->orderBy('id')->get(),
        );
    }

    public function store(
        StorePriceRuleRequest $request,
        int $event,
        TenantContext $context,
        UpsertPriceRule $action,
    ): JsonResponse {
        $tenant = $context->tenant();
        Gate::authorize('manageCatalog', $tenant);

        $eventModel = $tenant->events()->findOrFail($event);
        $rule = $action->create($eventModel, $request->validated());

        return (new PriceRuleResource($rule))->response($request)->setStatusCode(201);
    }

    public function update(
        UpdatePriceRuleRequest $request,
        int $event,
        int $priceRule,
        TenantContext $context,
        UpsertPriceRule $action,
    ): PriceRuleResource {
        $tenant = $context->tenant();
        Gate::authorize('manageCatalog', $tenant);

        $eventModel = $tenant->events()->findOrFail($event);
        $ruleModel = $eventModel->priceRules()
            ->where('tenant_id', $tenant->id)
            ->findOrFail($priceRule);

        return new PriceRuleResource($action->update($eventModel, $ruleModel, $request->validated()));
    }

    public function destroy(int $event, int $priceRule, TenantContext $context): Response
    {
        $tenant = $context->tenant();
        Gate::authorize('manageCatalog', $tenant);

        $eventModel = $tenant->events()->findOrFail($event);
        $ruleModel = $eventModel->priceRules()
            ->where('tenant_id', $tenant->id)
            ->findOrFail($priceRule);

        $ruleModel->delete();

        return new Response(status: 204);
    }
}
