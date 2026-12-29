<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers\Partner;

use App\Modules\Catalog\DTOs\PricingContext;
use App\Modules\Catalog\DTOs\PricingRuleData;
use App\Modules\Catalog\Enums\EventStatus;
use App\Modules\Catalog\Http\Resources\EventResource;
use App\Modules\Catalog\Http\Resources\PartnerTicketAvailabilityResource;
use App\Modules\Catalog\Models\PriceRule;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Catalog\Pricing\PricingCalculator;
use App\Modules\Tenancy\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class EventController
{
    public function index(TenantContext $context): AnonymousResourceCollection
    {
        $events = $context->tenant()
            ->events()
            ->where('status', EventStatus::Published->value)
            ->orderBy('starts_at')
            ->orderBy('id')
            ->cursorPaginate(25);

        return EventResource::collection($events);
    }

    public function availability(
        Request $request,
        int $event,
        TenantContext $context,
        PricingCalculator $calculator,
    ): JsonResponse {
        $eventModel = $context->tenant()
            ->events()
            ->where('status', EventStatus::Published->value)
            ->with([
                'ticketTypes' => static fn ($q) => $q->orderBy('id'),
                'priceRules' => static fn ($q) => $q->where('is_active', true),
            ])
            ->findOrFail($event);

        $now = CarbonImmutable::now('UTC');
        $promoCode = is_string($request->query('promo_code')) ? $request->query('promo_code') : null;

        /** @var list<PricingRuleData> $rules */
        $rules = $eventModel->priceRules
            ->map(static fn (PriceRule $rule): PricingRuleData => PricingRuleData::fromModel($rule))
            ->values()
            ->all();

        $ticketTypes = $eventModel->ticketTypes->map(
            static function (TicketType $ticketType) use ($calculator, $eventModel, $now, $rules, $promoCode, $request): array {
                $priced = $calculator->calculate(new PricingContext(
                    ticketTypeId: $ticketType->id,
                    basePriceMinor: $ticketType->base_price_minor,
                    currency: $eventModel->currency,
                    quantity: 1,
                    at: $now,
                    rules: $rules,
                    promoCode: $promoCode,
                ));

                return (new PartnerTicketAvailabilityResource($ticketType, $priced))->resolve($request);
            },
        )->values()->all();

        return new JsonResponse([
            'event' => (new EventResource($eventModel))->resolve($request),
            'ticket_types' => $ticketTypes,
        ]);
    }
}
