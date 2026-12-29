# event-ops-api

A multi-tenant Laravel 13 / PHP 8.4 API for event organizers to manage events, general-admission ticket inventory, pricing rules, orders, and payments, paired with a standalone Laravel notifications consumer over RabbitMQ and a small React + TypeScript admin page. Runs on MySQL 8.4 by default and passes the full API test suite—including real-process concurrency tests—on both MySQL 8.4 and PostgreSQL 17.

## Quick Start

```bash
git clone https://github.com/MostafaRafea19/event-ops-api.git && cd event-ops-api
make setup      # builds containers, installs dependencies, migrates, seeds two demo tenants
make test       # runs Pest on MySQL 8.4, PostgreSQL 17, and services/notifications (with RabbitMQ)
make lint       # runs Pint (strict_types) and Larastan (level 8) on both services
```

The API is served at `http://localhost:8088` (override with `APP_PORT`). To run the admin UI locally (proxies `/api` to `http://localhost:8088`): `cd frontend && npm install && npm run dev`. Seeded demo accounts: `owner@acme.test`, `viewer@acme.test`, and `admin@horizon.test` (password: `password`).

## Background

This is an independent sample that I built for demonstration. It covers a similar problem area to WbkPro, a multi-tenant Laravel admin API I helped deliver at Webook for managing events, inventory, pricing and orders. The design and code here are new: it contains no Webook code, data or internal details, and it does not describe how WbkPro is implemented.

## Order, Payment & Notification Flow

```mermaid
flowchart LR
    P["Partner API<br/>POST /orders"] -->|10m hold, FOR UPDATE| DB[("API DB<br/>orders + ticket_types")]
    W["Payment Webhook<br/>HMAC verified"] -->|settle in 1 tx| DB
    DB -->|same tx: order.paid| OB[("outbox_messages")]
    OB -->|FOR UPDATE SKIP LOCKED| R["Outbox Relay"]
    R -->|persistent + confirms| MQ[["RabbitMQ<br/>event_ops.events"]]
    MQ -->|manual ACK after commit| N["services/notifications"]
    N --> NDB[("Notifications DB<br/>processed_messages + notifications")]
    MQ -.->|3 retries w/ TTL| DLQ[["Dead-Letter Queue"]]
```

Order states: `pending -> paid | expired | cancelled`; `expired -> paid | refund_required`; `cancelled -> refund_required`.

## Admin UI

![Event Ops Admin UI](docs/images/admin-ui.png)

## Where to Look First

1. [PlaceOrderHold.php](app/Modules/Ordering/Actions/PlaceOrderHold.php) — single-transaction hold with shared event lock, ascending-ID `FOR UPDATE` locks, half-open sales windows, price snapshots, and zero-total outbox writes.
2. [PlaceIdempotentOrder.php](app/Modules/Ordering/Actions/PlaceIdempotentOrder.php) — transactional idempotency key claim scoped to `(tenant_id, token_id, idempotency_key)` with SHA-256 payload hashing and concurrent-request replay.
3. [ProcessWebhookEvent.php](app/Modules/Payments/Actions/ProcessWebhookEvent.php) — HMAC-verified webhook settlement with strict lock ordering (`webhook_events` → `payments` → `orders` → `ticket_types` by ID), late-payment stock re-claim, refund/review flagging, and transactional `order.paid` outbox writes.
4. [RelayOutboxBatch.php](app/Modules/Integration/Actions/RelayOutboxBatch.php) — `FOR UPDATE SKIP LOCKED` lease claiming in a short transaction, publishing outside any DB lock with mandatory RabbitMQ publisher confirms and lease/connection safeguards.
5. [RabbitMqConsumer.php](services/notifications/app/Messaging/RabbitMqConsumer.php) & [ProcessOrderPaidMessage.php](services/notifications/app/Actions/ProcessOrderPaidMessage.php) — standalone consumer with JSON Schema validation, atomic deduplication, manual ACK after commit, 3 delayed retries, DLQ routing, and masked email logging.

## Key Decisions

- **Modular monolith + one service** ([ADR 001](docs/adr/001-modular-monolith-plus-one-service.md)): core domains live in `app/Modules/{Tenancy,Catalog,Ordering,Payments,Integration}`; `services/notifications` has its own `composer.json`, `Dockerfile`, database, and tests, sharing only [order.paid.v1.schema.json](docs/events/order.paid.v1.schema.json).
- **Pessimistic locking + DB `CHECK` constraints** ([ADR 002](docs/adr/002-pessimistic-locking.md)): all flows lock in the same order (`orders` before `ticket_types` by ascending `id`), backed by named SQL `CHECK` constraints (`held_quantity + sold_quantity <= capacity`, non-negative balances, valid windows).
- **Transactional outbox** ([ADR 003](docs/adr/003-transactional-outbox.md)): `order.paid` is written in the same transaction as the paid transition; the relay claims with `FOR UPDATE SKIP LOCKED` and leases, publishes outside any lock with mandatory confirms, and relies on consumer deduplication for at-least-once delivery.
- **Transactional idempotency** ([ADR 004](docs/adr/004-idempotency.md)): `POST /api/v1/partner/orders` claims `idempotency_keys(tenant_id, token_id, idempotency_key)` in the same transaction as the hold; `StartPayment` uses `payment:{id}` as the gateway idempotency key outside any DB lock.
- **Single-database multi-tenancy** ([ADR 005](docs/adr/005-single-database-multi-tenancy.md)): `tenant_id` on every tenant-owned table, enforced in SQL by composite foreign keys; cross-tenant lookups return `404`.
- **API contract, indexes & infrastructure**: [OpenAPI 3.1 spec](docs/openapi.yaml) (linted in CI and checked against registered routes in Pest), [index rationale](docs/indexes.md), and AWS Terraform outline in [infra/terraform/](infra/terraform/) (**validated, not deployed**).

## Testing

- **Unit**: integer money rounding, half-open timezone pricing boundaries, `OrderStatus` transition matrix, `TenantRole` capabilities, email masking, and JSON Schema validation.
- **Feature**: auth, fail-closed tokens, cross-tenant `404` isolation, direct-SQL `CHECK` and composite FK constraint tests (asserting exact constraint names on both engines), idempotency, expiry, cancel, webhook outcomes, and outbox writes/rollbacks.
- **Concurrency** (`tests/Concurrency/`): spawns real parallel PHP processes against committed data (not wrapped in `RefreshDatabase`), pre-connects to the DB, synchronizes on a shared `start_at` barrier, and tests last-ticket contention, 15 rounds of opposite-order `(A, B)` vs `(B, A)` holds, parallel expiry/cancel, 5 simultaneous same-key requests, 5 simultaneous identical webhooks, payment vs expiry races, and parallel outbox relay claiming.
- **Integration (real RabbitMQ)**: mandatory publish/return handling, crash-after-publish resend with publisher confirms, consumer end-to-end delivery + duplicate skip, direct DLQ for invalid payloads, and 3 delayed retries before dead-lettering on transient failures.
- **Frontend & Infrastructure**: React Testing Library component tests, ESLint, `tsc --noEmit`, Vite build, OpenAPI lint, event schema sync check, and `terraform fmt -check` + `terraform validate` in CI.
- Every API test run prints `DB::getDriverName()` and `SELECT version()` and asserts against `EXPECTED_DB_DRIVER` on both MySQL 8.4 and PostgreSQL 17 in CI.

## Known Limits

- General admission only (quantities per ticket type, no seat maps).
- Single-currency per event (locked once ticket types exist; no multi-currency FX conversion).
- Payment integration ships with `FakeGateway` only; refunds and review-flagged payments are recorded as states for operational follow-up rather than auto-refunded.
- Partner tokens in the same tenant can see each other's orders. Separating them needs a partner identity that survives token rotation.
- Published outbox rows are not pruned yet.
- Notifications are logged with masked emails rather than sent via an external SMTP/email provider.
- `infra/terraform/` is validated in CI (`fmt` and `validate`) and not deployed to a live AWS account.

## What a Real Deployment Would Still Need

- Remote Terraform state backend (S3 + DynamoDB locking) and environment-specific workspaces/tfvars.
- Provisioning least-privilege non-master MySQL users (`event_ops` and `notifications`) and the separate `notifications` schema, plus populating Secrets Manager values out-of-band.
- An ACM TLS certificate, Route 53 DNS record pointing to the ALB, and an ECS migration task run before rolling out new images.
- Trusted proxy configuration (`trustProxies`) so rate limits use the client's IP rather than the load balancer's.
- Amazon MQ Multi-AZ (`ACTIVE_STANDBY_MULTI_AZ`) with RabbitMQ quorum queues, ElastiCache auth token, and CloudWatch alarms/dashboards.
- Serving the built `frontend/` bundle behind the same domain (CloudFront/ALB path routing) or configuring strict origin-locked CORS/cookie auth.

---

AI tools were used during development. I directed the design and reviewed the code.
