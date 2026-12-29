# event-ops-api

A multi-tenant Laravel 13 / PHP 8.4 API for event organizers to manage events, general-admission ticket inventory, pricing rules, orders, and payments. Runs on MySQL 8.4 by default and passes the full test suite—including real-process concurrency tests—on both MySQL 8.4 and PostgreSQL 17.

## Quick Start

```bash
git clone https://github.com/MostafaRafea19/event-ops-api.git && cd event-ops-api
make setup      # builds containers, installs dependencies, migrates, seeds two demo tenants
make test       # runs Pest (Unit, Feature, Concurrency) on both MySQL 8.4 and PostgreSQL 17
make lint       # runs Pint (strict_types) and Larastan (level 8)
```

The API is served at `http://localhost:8088` (override with `APP_PORT`). Seeded demo accounts: `owner@acme.test`, `viewer@acme.test`, and `admin@horizon.test` (password: `password`).

## Background

This is an independent sample that I built for demonstration. It covers a similar problem area to WbkPro, a multi-tenant Laravel admin API I helped deliver at Webook for managing events, inventory, pricing and orders. The design and code here are new: it contains no Webook code, data or internal details, and it does not describe how WbkPro is implemented.

## Order, Hold, Payment, Expiry & Refund Flow

```mermaid
stateDiagram-v2
    [*] --> pending : PlaceOrderHold (10m hold, held += qty)
    [*] --> paid : PlaceOrderHold (zero-total order, sold += qty)

    pending --> paid : payment.succeeded (held -= qty, sold += qty)
    pending --> expired : orders:expire-holds (held -= qty)
    pending --> cancelled : Admin cancel (held -= qty)

    expired --> paid : Late payment.succeeded & stock left (sold += qty)
    expired --> refund_required : Late payment.succeeded & no stock left
    cancelled --> refund_required : Late payment.succeeded after cancel

    paid --> [*]
    refund_required --> [*]
```

## Where to Look First

1. [PlaceOrderHold.php](app/Modules/Ordering/Actions/PlaceOrderHold.php) — single-transaction hold with shared event lock, ascending-ID `FOR UPDATE` locks, half-open sales windows, and price snapshots.
2. [PlaceIdempotentOrder.php](app/Modules/Ordering/Actions/PlaceIdempotentOrder.php) — transactional idempotency key claim scoped to `(tenant_id, token_id, idempotency_key)` with SHA-256 payload hashing and concurrent-request replay.
3. [ProcessWebhookEvent.php](app/Modules/Payments/Actions/ProcessWebhookEvent.php) — HMAC-verified webhook settlement with strict lock ordering (`webhook_events` → `payments` → `orders` → `ticket_types` by ID), late-payment stock re-claim, and refund/review flagging.
4. [PricingCalculator.php](app/Modules/Catalog/Pricing/PricingCalculator.php) — strategy pipeline (`BasePrice` → `EarlyBird` → `PercentagePromo`) using integer minor units and float-free half-up rounding (`Money::percentageHalfUp`).
5. [PlaceOrderHoldConcurrencyTest.php](tests/Concurrency/PlaceOrderHoldConcurrencyTest.php) — real parallel PHP processes on committed data that test last-ticket contention and opposite-order multi-line holds on MySQL 8.4 and PostgreSQL 17.

## Key Decisions

- **Modular monolith** (`app/Modules/{Tenancy,Catalog,Ordering,Payments}`): thin controllers → Form Requests → action classes → Eloquent, with RFC 9457 `application/problem+json` errors and `Model::shouldBeStrict()` to catch N+1 queries.
- **Single-database multi-tenancy**: every tenant-owned table carries `tenant_id`, enforced in SQL by composite foreign keys (`(event_id, tenant_id)`, `(ticket_type_id, event_id)`, `(order_id, tenant_id)`), and cross-tenant lookups return `404`.
- **Pessimistic locking + DB `CHECK` constraints** ([ADR 002](docs/adr/002-pessimistic-locking.md)): all flows lock in the same order (`orders` before `ticket_types` by ascending `id`), backed by named SQL `CHECK` constraints (`held_quantity + sold_quantity <= capacity`, non-negative balances, valid windows).
- **Transactional idempotency** ([ADR 004](docs/adr/004-idempotency.md)): `POST /api/v1/partner/orders` claims `idempotency_keys(tenant_id, token_id, idempotency_key)` in the same transaction as the hold; `StartPayment` uses `payment:{id}` as the gateway idempotency key outside any DB lock.
- **Fail-closed token separation**: Sanctum tokens carry an explicit `token_type` (`admin` vs `partner`); partner tokens are tenant-bound with abilities and independent per-token rate limits.
- **Webhook safety**: HMAC-SHA256 over `timestamp.raw_body` with `hash_equals` and a 5-minute tolerance; tenant/order are resolved only from our own `payments` row; persist-then-dispatch with a 5-minute grace recovery command (`payments:recover-webhooks`).
- **API contract & indexes**: [OpenAPI 3.1 spec](docs/openapi.yaml) (linted in CI and checked against registered routes in Pest) and [index rationale](docs/indexes.md).

## Testing

- **Unit**: integer money rounding, half-open timezone pricing boundaries, `OrderStatus` transition matrix, `TenantRole` capabilities.
- **Feature**: auth, fail-closed tokens, cross-tenant `404` isolation, direct-SQL `CHECK` and composite FK constraint tests (asserting exact constraint names on both engines), idempotency, expiry, cancel, and every webhook outcome.
- **Concurrency** (`tests/Concurrency/`): spawns real parallel PHP processes against committed data (not wrapped in `RefreshDatabase`), pre-connects to the DB, synchronizes on a shared `start_at` barrier, and verifies:
  - 5 processes competing for the last ticket → exactly 1 wins.
  - 15 rounds of opposite-order `(A, B)` vs `(B, A)` holds → both orders succeed in every round.
  - Parallel expiry workers, expiry vs cancel, 5 simultaneous same-key requests (both succeeding and failing), 5 simultaneous identical webhooks, and payment vs expiry races.
- Every test run prints `DB::getDriverName()` and `SELECT version()` and asserts against `EXPECTED_DB_DRIVER` on both MySQL 8.4 and PostgreSQL 17 in CI.

## Known Limits

- General admission only (quantities per ticket type, no seat maps).
- Single-currency per event (locked once ticket types exist; no multi-currency FX conversion).
- Payment integration ships with `FakeGateway` only; refunds and review-flagged payments are recorded as states for operational follow-up rather than auto-refunded.

## In Progress

- Transactional outbox + RabbitMQ + standalone `services/notifications` consumer (and remaining ADRs)
- React + TypeScript + Vite admin inventory/pricing page
- AWS Terraform outline (`infra/terraform/`)

---

AI tools were used during development. I directed the design and reviewed the code.
