# SQL transaction boundaries

The API uses Laravel's `DB::transaction($callback, 3)` for multi-row business operations. Laravel commits only when the callback completes and rolls back when an exception escapes. The retry count allows Laravel to retry recognized deadlocks.

## Operations that must remain atomic

- Sales: sale header, sale items, stock decrements and stock movement records.
- Losses and expenses: idempotency record, loss/expense record and any associated stock updates.
- Stock movements and transfers: both stock locations, transfer record and paired movement records.
- Inventory: inventory header/items, count updates, final reconciliation and movement records.
- Supplier purchasing: purchase order and lines; each receipt, stock increment, price history and order status.
- Online checkout and Terminal payments: order/sale records, item snapshots, stock changes and payment-session state.
- Stock alert thresholds: the vendor row is locked before the stock location is created or updated, serializing the upsert with the other vendor stock mutations.
- Stripe account snapshots and terminal-session state transitions: local updates are persisted under a row lock in a short SQL transaction.

## Lock ordering and external services

Stock-changing operations should acquire locks in a stable order: vendor, business document/session, then stock rows ordered by product or row ID. This reduces deadlocks and makes concurrent operations easier to reason about.

Stripe HTTP requests are intentionally made outside ordinary SQL transactions so network latency does not hold database locks. The local state change that follows each Stripe response is committed in a short transaction. Stripe cannot participate in the database transaction: a successful capture followed by a database failure must be reconciled through the idempotent PaymentIntent/capture request and webhook or synchronization retry. Do not describe SQL and Stripe as one atomic transaction.

## Single-row writes

A single SQL `UPDATE` or `INSERT` statement is already atomic at the database level. Avoid opening a transaction solely to wrap a trivial one-statement CRUD operation unless it is part of a larger state transition or needs a row lock to coordinate concurrent business operations.
