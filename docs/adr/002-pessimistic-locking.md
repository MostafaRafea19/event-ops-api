# ADR 002: Pessimistic Row Locking with Strict Lock Ordering for Ticket Inventory

**Status:** Accepted

## Context

General-admission ticket sales experience bursty contention on a small number of hot `ticket_types` rows (for example, a concert release where dozens of buyers compete for the last few General Admission tickets). Multiple concurrent flows mutate the same inventory counters (`held_quantity`, `sold_quantity`) and order rows:

- `PlaceOrderHold` (partner checkout)
- `ExpireOverdueOrders` (scheduled batch expiry)
- `CancelOrder` (admin cancellation)
- `ProcessWebhookEvent` (payment settlement, including late payments after expiry)
- `UpdateTicketType` (admin capacity changes)

Overselling even a single ticket violates a core business invariant, and deadlocks under multi-line orders cause unnecessary checkout failures.

## Decision

Use **pessimistic row-level locking (`SELECT ... FOR UPDATE`)** inside short database transactions, paired with a **global lock ordering rule** and **database `CHECK` constraints**:

1. **Global lock order across every mutating flow**:
   - `webhook_events` (when settling a webhook)
   - `payments` (when settling a webhook)
   - `orders` (whenever an order row already exists)
   - `ticket_types` locked in **one query ordered by ascending `id`** (`WHERE id IN (...) ORDER BY id FOR UPDATE`)
   - For `PlaceOrderHold`, `events` is locked with `sharedLock()` (`FOR SHARE`) before locking `ticket_types` so an event cannot be unpublished or have its currency changed mid-checkout without blocking concurrent checkouts on the same event.
2. **No external I/O inside locked transactions**: `StartPayment` commits the pending payment row before calling the external payment gateway.
3. **Database `CHECK` constraints as a hard safety net** on both MySQL 8.4 and PostgreSQL 17 (`held_quantity >= 0`, `sold_quantity >= 0`, `capacity >= 0`, `held_quantity + sold_quantity <= capacity`).
4. **No blind transaction retries on `PlaceOrderHold`**: because lock ordering prevents deadlocks, failures surface cleanly instead of masking lock bugs.

## Trade-offs

- **Pros**:
  - Serializes updates to each `ticket_types` row without retry loops, while SQL `CHECK` constraints reject any write that would push `held_quantity + sold_quantity` above `capacity` on both MySQL 8.4 and PostgreSQL 17.
  - Predictable tail latency under hot-row contention (waiting transactions queue on the row lock instead of thrashing on optimistic retries).
  - Locking `ticket_types` in ascending `id` order avoids lock-order cycles on multi-line holds (tested across 15 parallel opposite-order rounds on both engines, where both orders succeed in every round).
- **Cons**:
  - Holds database row locks for the duration of the hold/settlement transaction (a few milliseconds), which caps single-row throughput to serialized DB transactions.
  - Requires strict discipline: any new flow that locks `ticket_types` before `orders` or locks `ticket_types` out of ID order could reintroduce deadlocks.

## Rejected Options

### 1. Single Atomic Conditional `UPDATE`

Running `UPDATE ticket_types SET held_quantity = held_quantity + ? WHERE id = ? AND capacity - held_quantity - sold_quantity >= ?` and checking the affected row count is simpler and holds the row lock for less time on a single-line order—there is no read-compute-write lock window.

We chose `SELECT ... FOR UPDATE` instead because a single order here can contain multiple ticket types, and `PlaceOrderHold` must validate each line's sales window, compute price rules, and check remaining stock against the same locked rows before snapshotting prices onto `order_items`.

**When we would switch:** if checkout were limited to a single ticket type per request with pricing and sales-window checks decoupled from the stock decrement, or if single-row lock hold time on a hot ticket type became the bottleneck and we moved to a dedicated stock-reservation step.

### 2. Optimistic Locking (Version Column + Retry)

Adding a `version` column (`UPDATE ticket_types SET held_quantity = ..., version = version + 1 WHERE id = ? AND version = ?`) avoids holding row locks during reads, but under high contention on a popular ticket type, N concurrent buyers all read version `v`, 1 succeeds, and N-1 fail and retry repeatedly—creating a retry storm and high abort rates. For a single hot ticket type with a few milliseconds of work inside the transaction, pessimistic locking with strict ordering is simpler, fairer, and wastes less DB work.
