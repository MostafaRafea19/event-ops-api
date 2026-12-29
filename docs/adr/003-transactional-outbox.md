# ADR 003: Transactional Outbox with `FOR UPDATE SKIP LOCKED` Relay

**Status:** Accepted

## Context

When an order transitions to `paid` (via normal payment settlement, late payment with stock re-claim, or zero-total checkout), we need to publish an `order.paid` event to RabbitMQ for `services/notifications`.

Publishing directly to RabbitMQ inside or right after the database transaction creates a dual-write problem:
- If we publish before committing and the DB transaction rolls back, downstream services receive a phantom `order.paid` event.
- If we commit first and the process crashes or RabbitMQ is unreachable before publishing, the event is silently lost.

## Decision

Use a **transactional outbox** (`outbox_messages` table) paired with a separate **lease-based relay** (`RelayOutboxBatch` / `php artisan outbox:relay`):

1. **Atomic write**: every code path that marks an order `paid` calls `OutboxWriter::recordOrderPaid()` inside the **same database transaction**. If the transaction rolls back, no outbox row is written (verified in `OrderPaidOutboxTest`).
2. **Short claim transaction with `FOR UPDATE SKIP LOCKED`**: the relay claims up to N pending rows whose `leased_until` is null or expired, sets `leased_by`, `leased_until`, and increments `attempts`, then commits immediately. Running `FOR UPDATE SKIP LOCKED` lets multiple relay workers claim disjoint batches without blocking each other (tested with parallel processes in `OutboxRelayConcurrencyTest` on MySQL 8.4 and PostgreSQL 17).
3. **Publish outside any DB transaction or lock**: the relay publishes persistent AMQP messages (`delivery_mode = 2`) with RabbitMQ publisher confirms (`confirm_select` + `wait_for_pending_acks_returns`), then marks each row `published`.
4. **At-least-once delivery + idempotent consumer**: if a relay crashes after RabbitMQ confirms a message but before updating `status = 'published'`, the lease expires and another relay resends the same `message_id`. `services/notifications` records `message_id` in `processed_messages` in the same DB transaction as `notifications` and skips duplicates (tested in `OutboxRabbitMqIntegrationTest` and `RabbitMqConsumerIntegrationTest`).

## Trade-offs

- **Pros**:
  - Avoids dual-write drift between order state and published events.
  - Keeps RabbitMQ I/O strictly out of database transactions and row locks.
  - Horizontally scalable relays via `FOR UPDATE SKIP LOCKED` and lease expiry recovery.
- **Cons**:
  - Adds polling latency (configurable `--sleep`, default 1s) and extra writes to `outbox_messages`.
  - Delivery is at-least-once rather than exactly-once, so every consumer must deduplicate by `message_id`.

## Rejected Option: Publish Directly in `DB::afterCommit()`

Using Laravel's `DB::afterCommit()` to publish directly to RabbitMQ avoids the `outbox_messages` table and relay process, but if the PHP worker crashes or RabbitMQ experiences a brief outage right after commit, the `order.paid` event is lost with no durable record to replay. For payment-triggered notifications where lost events are hard to detect after the fact, a durable outbox is worth the extra table and relay.
