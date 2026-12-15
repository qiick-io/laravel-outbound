# 0004 Per-endpoint throttle before 1.0

## Status

Accepted

## Date

2026-11-24

## Context

Per-endpoint rate limits change delivery rhythm for every adopting product. Adding them after the 1.0 freeze would be a behaviour break disguised as a feature.

## Decision

`rate_limit_per_minute` and halved concurrency after 429, 502, 503 and 504 ship in 1.0. The column already exists on endpoints; the coordinator enforces it before freeze.

## Alternatives considered

- Defer to a post-1.0 minor: rejected; it would change delivery timing under a stable API.
- Global only throttle: rejected; noisy endpoints must not starve others on the same worker.

## Consequences

Products configuring endpoints can set per-endpoint limits from day one of 1.0. Load tests and fakes cover the throttle paths as public behaviour.

## Links

- Related: [0003 Webhook delivery tables](0003-webhook-delivery-tables-ship-in-the-package.md)
