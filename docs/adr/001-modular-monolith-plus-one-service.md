# ADR 001: Modular Monolith Plus One Separate Service

**Status:** Accepted

## Context

`event-ops-api` manages closely coupled operational workflows: tenant authorization, event and ticket catalog, pricing rules, inventory holds, and payment settlement. These flows share a single consistency boundary: placing an order must check the event's status, lock `ticket_types` rows, apply pricing rules, and insert `orders` and `order_items` in one database transaction.

Downstream customer notifications, by contrast, do not need to participate in the checkout or payment transaction. They can be processed asynchronously, scaled or restarted independently, and tolerantly retried if a downstream provider fails.

## Decision

Organize the core API as a **modular monolith** under `app/Modules/{Tenancy,Catalog,Ordering,Payments,Integration}`, and extract **one standalone service** (`services/notifications`):

1. **Core modular monolith**:
   - Thin controllers → Form Requests → action classes → Eloquent models, with API Resources for serialization.
   - No generic repository layer over Eloquent; modules communicate through explicit action classes, DTOs, and backed enums.
   - All inventory, order, payment, and outbox writes happen in local ACID transactions without distributed commits.
2. **Standalone `services/notifications` service**:
   - Separate minimal Laravel 13 application with its own `composer.json`, `Dockerfile`, database (`notifications`), migrations, and Pest test suite.
   - Shares no PHP code, models, or database credentials with the main API.
   - Communicates exclusively over RabbitMQ via a versioned JSON Schema contract (`docs/events/order.paid.v1.schema.json`).

## Trade-offs

- **Pros**:
  - Single-transaction consistency across catalog, inventory, orders, payments, and outbox writes.
  - Low operational overhead compared to splitting every domain into a microservice while still demonstrating true service isolation (independent DB, deployable image, and schema contract) where async decoupling fits.
  - Failure or backlog in `services/notifications` does not block checkout or payment webhook settlement.
- **Cons**:
  - Module boundaries inside `app/Modules` are enforced by code review and conventions rather than network/process isolation.
  - Operating a second service introduces contract versioning (`order.paid.v1`), a message broker (RabbitMQ), and a second CI build/test pipeline.

## Rejected Option: Microservices Per Domain (Catalog, Ordering, Payments)

Splitting Catalog, Ordering, and Payments into separate services with separate databases would turn a single-transaction inventory hold into a distributed saga with compensating transactions, extra network hops, and weaker consistency between pricing rules, sales windows, and stock counters. For a domain where those invariants must be checked atomically, a modular monolith is simpler, faster, and easier to reason about.
