# ADR 005: Single-Database Multi-Tenancy with Composite Foreign Keys

**Status:** Accepted

## Context

`event-ops-api` serves multiple event organizer tenants from one deployment. Every tenant has its own events, ticket types, price rules, orders, payments, partner API tokens, and outbox messages. Cross-tenant data leakage is a critical security failure, and probing another tenant's resource IDs should return `404 Not Found` rather than `403 Forbidden`.

## Decision

Use **single-database, shared-schema multi-tenancy** with explicit `tenant_id` columns, **composite foreign keys**, and **explicit query scoping** (no hidden Eloquent global scopes):

1. **Database-level integrity**:
   - Every tenant-owned table carries a non-null `tenant_id` column.
   - Parent/child relationships use composite foreign keys (`ticket_types(event_id, tenant_id) -> events(id, tenant_id)`, `price_rules(event_id, tenant_id) -> events(id, tenant_id)`, `order_items(order_id, tenant_id, event_id) -> orders(id, tenant_id, event_id)`, `payments(order_id, tenant_id) -> orders(id, tenant_id)`). Even if an application bug mixes IDs across tenants, MySQL 8.4 and PostgreSQL 17 reject the write at the SQL layer (tested directly with SQL in `DatabaseConstraintsTest`).
2. **Request-scoped tenant context**:
   - Admin requests resolve `X-Tenant-Id` against `tenant_user` via `ResolveAdminTenant`; partner requests bind tenant context directly from their tenant-bound Sanctum token (`token_type = 'partner'`).
   - `TenantContext` is registered as `scoped` (not `singleton`) so Octane/queue workers do not carry tenant state across requests.
3. **Explicit scoping + cross-tenant `404` tests**:
   - Every controller/action scopes queries explicitly by `$tenantId` (or through the resolved `Tenant` relation) and returns `404` when a record belongs to another tenant.
   - Webhooks never trust tenant or order IDs in the request body; `ProcessWebhookEvent` resolves the tenant exclusively from our own `payments` table.

## Trade-offs

- **Pros**:
  - Simple operations: one migration run, one connection pool, straightforward backup and CI matrix testing across MySQL 8.4 and PostgreSQL 17.
  - Composite foreign keys enforce tenant boundaries in SQL rather than relying solely on ORM discipline.
  - Explicit scoping keeps queries readable and avoids subtle global-scope surprises in background jobs, webhooks, and CLI commands (`orders:expire-holds`, `outbox:relay`).
- **Cons**:
  - No physical tenant isolation (a noisy tenant shares DB CPU/I/O with others).
  - Skipping global scopes means every new endpoint must explicitly filter by `tenant_id` and include a cross-tenant `404` test.

## Rejected Option: Database-Per-Tenant or Schema-Per-Tenant

Giving each tenant its own database or PostgreSQL schema provides stronger physical isolation and easier per-tenant backups, but multiplies connection-pool management, complicates cross-tenant background workers (`orders:expire-holds`, `outbox:relay`, webhook lookup by `provider_payment_id`), and requires dynamic connection switching and per-tenant migration orchestration. For a SaaS event operations API without regulatory single-tenant DB mandates, a shared database with composite FKs is far simpler to operate.
