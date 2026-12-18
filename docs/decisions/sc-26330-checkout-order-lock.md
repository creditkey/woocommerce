# Serialize Credit Key checkout operations per WooCommerce order

Date: 2026-12-18  
Status: Accepted for this release candidate; PR approval pending

## Context

A checkout retry and a hosted return may run in separate requests with different snapshots of the same order. Reading the binding again without exclusion still allows the retry to replace it between callback validation and payment. WooCommerce 11.2.3 does not supply the newer Store API order mutex, and the hosted return does not go through the Store API on either version.

## Decision

Use a plugin-owned, non-autoloaded row with a unique per-order name in the site's options table. Start and return acquire it by an atomic insert and reread the binding after acquiring it. A legacy return can match two local identifiers, so it acquires both candidates before deciding which one to use. A busy start does not contact Credit Key; a busy return gets HTTP 503 and can replay the original URL. The owning request releases its row on normal return or PHP shutdown, using the owner token to avoid deleting another request's row.

## Consequences

No time-based takeover: the SDK caps individual requests at 30 seconds, but a return can make several requests and run WooCommerce payment hooks. Expiring ownership while a worker can still run would reopen the race. A hard worker kill or database failure during cleanup can leave rows behind.

If contention persists, an authorized administrator must confirm the original worker is no longer active and reconcile the specific Credit Key attempt with support. Identify the exact `ck_checkout_lock_<internal order ID>` option name for each candidate the return could have locked: a numeric legacy return can acquire both the direct internal-ID candidate and the distinct order-number lookup candidate. They share the same owner token. In the site's options table, delete only the identified name(s) **and** only where `option_value` still matches the verified original owner token in the delete predicate itself. If the owner cannot be identified or has changed, leave that row alone. Never delete by prefix, delete a successor's lock, or clear payment metadata as part of lock cleanup.

This serializes gateway starts and hosted returns, including synchronous payment hooks. It does not serialize unrelated order edits made by WooCommerce or other plugins.
