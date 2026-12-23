# Enforce a PHP security floor in the compatibility harness

- Date: 2026-12-22
- Status: Accepted

## Context

The compatibility harness uses floating `php:<series>-apache` tags. PHP security releases recur, and a stale cached image could otherwise pass compatibility tests below the required patch level.

## Decision

Keep the floating tags. Enforce the per-series floor from `tests/php-security-floor.json` in `tests/bin/result.py` and record the Apache-served base image runtime with `tests/bin/php-runtime.sh`.

Evidence alone goes stale and does not prevent a stale-cache pass. Pinning exact image tags or digests in the harness would require updating the matrix to adopt every patch rather than allowing the floating tags to take newer patch versions.

## Consequences

One floor file changes per security release. A stale image below the floor fails the cell, and a new PHP series needs a floor before its cell can pass. The version check and probe do not verify a hosted or merchant runtime.
