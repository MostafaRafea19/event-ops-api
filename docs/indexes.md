# Non-Obvious Database Indexes

This document explains why each composite or secondary index exists and which query uses it.

| Table | Index | Query / Purpose |
|---|---|---|
| `tenant_user` | `UNIQUE(tenant_id, user_id)` & `INDEX(user_id, tenant_id)` | The unique index guards duplicate memberships and supports tenant-member lookups; the reversed `(user_id, tenant_id)` index supports `ResolveAdminTenant` (`WHERE user_id = ? AND tenant_id = ?`) and login membership loading. |
| `personal_access_tokens` | `INDEX(token_type, tenant_id)` | Supports tenant-scoped partner token management and cascade deletes when a tenant is removed. |
| `events` | `UNIQUE(id, tenant_id)` | Required target for composite foreign keys (`ticket_types_event_tenant_fk`, `price_rules_event_tenant_fk`, `orders_event_tenant_fk`) that enforce tenant ownership at the SQL level on both MySQL 8.4 and PostgreSQL 17. |
| `events` | `INDEX(tenant_id, status, starts_at)` | Supports `GET /api/v1/partner/events` (`WHERE tenant_id = ? AND status = 'published' ORDER BY starts_at`) and filtered admin event lists without filesort. |
| `ticket_types` | `UNIQUE(id, event_id)` | Required target for `price_rules_ticket_type_event_fk` and `order_items_ticket_type_event_fk`, preventing a price rule or order item from referencing a ticket type belonging to another event. |
| `price_rules` | `INDEX(event_id, is_active, type)` | Used by `PlaceOrderHold` and partner availability (`WHERE event_id = ? AND is_active = true`) to load active rules in one indexed scan. |
| `orders` | `UNIQUE(id, tenant_id, event_id)` & `UNIQUE(id, tenant_id)` | Required targets for `order_items_order_tenant_event_fk` and `payments_order_tenant_fk` so child rows cannot cross tenant or event boundaries. |
| `orders` | `INDEX(status, expires_at)` | Critical for `ExpireOverdueOrders` (`WHERE status = 'pending' AND expires_at <= ? ORDER BY id LIMIT ?`). |
| `orders` | `INDEX(tenant_id, created_at, id)` | Supports `GET /api/v1/admin/orders` cursor pagination (`WHERE tenant_id = ? ORDER BY created_at DESC, id DESC`). |
| `orders` | `INDEX(tenant_id, event_id, status)` | Supports `GET /api/v1/admin/sales-summary` aggregations and event/status-filtered admin order listings. |
| `idempotency_keys` | `UNIQUE(tenant_id, token_id, idempotency_key)` | Enforces atomic first-request claiming and serializes simultaneous duplicate requests on both MySQL and PostgreSQL. |
| `idempotency_keys` | `INDEX(expires_at)` | Supports daily `orders:prune-idempotency-keys` (`DELETE ... WHERE expires_at <= ?`) without full table scans. |
| `payments` | `UNIQUE(provider, provider_payment_id)` | Prevents duplicate payment records for the same provider reference and serves webhook settlement lookup (`WHERE provider = ? AND provider_payment_id = ? FOR UPDATE`). |
| `webhook_events` | `UNIQUE(provider, event_id)` | Enforces idempotent webhook ingestion. |
| `webhook_events` | `INDEX(status, received_at)` | Supports `payments:recover-webhooks` (`WHERE status = 'received' AND received_at <= ? ORDER BY id`). |
| `outbox_messages` | `UNIQUE(message_id)` | Ensures each outbox event carries a unique UUID for downstream consumer deduplication. |
| `outbox_messages` | `INDEX(status, leased_until, id)` | Supports `RelayOutboxBatch::claimBatch()` (`WHERE status = 'pending' AND (leased_until IS NULL OR leased_until <= ?) ORDER BY id LIMIT ? FOR UPDATE SKIP LOCKED`). |
| `outbox_messages` | `INDEX(tenant_id, event_type, created_at)` | Supports operational inspection of outbox backlog by tenant and event type. |
