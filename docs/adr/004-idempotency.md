# ADR 004: Transactional Idempotency Keys for Order Creation

**Status:** Accepted

## Context

Partner clients call `POST /api/v1/partner/orders` over unreliable networks. If a response is lost after the server commits an order hold, the client retries. Without idempotency, retries reserve duplicate ticket inventory and create duplicate orders. Conversely, if a client accidentally reuses a key with a different request body, silently returning the old order would mask a client bug.

We also must handle:
- **Simultaneous first requests** arriving at the exact same millisecond with the same key.
- **Failed orders** (for example, `InsufficientStockException` or `InvalidPromoCodeException`) without permanently poisoning the key.
- **Cross-DB parity** between MySQL 8.4 and PostgreSQL 17 (including PostgreSQL's transaction-abort semantics on unique violations).

## Decision

Require an `Idempotency-Key` header on `POST /api/v1/partner/orders`, backed by an `idempotency_keys` table with `UNIQUE(tenant_id, token_id, idempotency_key)` and a SHA-256 `request_hash` of the canonicalized request payload:

1. **Claim and execute in the same transaction** (`PlaceIdempotentOrder`):
   - Insert the `idempotency_keys` row first inside the outer `DB::transaction(..., 5)` (the only transaction allowed deadlock retries).
   - Call `PlaceOrderHold::handle()` inside the same transaction.
   - Update `order_id`, `response_status`, and `response_body` on the `idempotency_keys` row and commit.
   - If `PlaceOrderHold` throws, the entire transaction rolls back—leaving **no stale key behind**.
2. **Simultaneous first requests**:
   - Both MySQL 8.4 and PostgreSQL 17 block concurrent inserts of the same unique key on the unique index until the first transaction commits or rolls back.
   - If the winner commits, waiters wake up with `UniqueConstraintViolationException` (caught *outside* the transaction so PostgreSQL's aborted transaction is already rolled back), read the committed row, verify `request_hash`, and return the exact stored `201` response (`Idempotency-Replayed: true`).
   - If `request_hash` differs, return `409 Conflict` (`application/problem+json`).
3. **Scoping & retention**:
   - Keys are scoped to `(tenant_id, token_id, idempotency_key)` so two partner clients never collide.
   - A scheduled daily command (`orders:prune-idempotency-keys`) deletes rows past `expires_at` (24 hours).

## Trade-offs

- **Pros**:
  - Atomic: if the worker crashes or `PlaceOrderHold` throws, the transaction rolls back the `idempotency_keys` insert so no orphaned `in_progress` row is left behind.
  - Zero external coordination (no Redis distributed lock that can expire mid-transaction).
  - Tested with 5 simultaneous processes (both succeeding and insufficient-stock cases) on MySQL 8.4 and PostgreSQL 17.
- **Cons**:
  - Concurrent duplicate requests hold a DB connection waiting on the unique-index lock for the duration of the first order transaction (acceptable because `PlaceOrderHold` does no external I/O).
  - Storing the serialized JSON response in `idempotency_keys` increases write size slightly and requires daily pruning.

## Rejected Option: Two-Phase `in_progress` Key + Redis Lock

Inserting an `in_progress` row before the order transaction (or acquiring a Redis `SET NX` lock) avoids blocking on a DB unique index, but introduces failure modes: if the PHP worker crashes between claiming the key and finishing the order, the key is stuck `in_progress` until a TTL or sweeper cleans it up, and concurrent duplicates receive transient `409` errors instead of waiting cleanly for the result. Because `PlaceOrderHold` is pure local DB work with no external HTTP calls, claiming inside the same DB transaction is strictly simpler and cleaner. (For `StartPayment`, which *does* make an external gateway call, we instead commit the `payments` row first and pass `payment:{id}` as the gateway's idempotency key.)
