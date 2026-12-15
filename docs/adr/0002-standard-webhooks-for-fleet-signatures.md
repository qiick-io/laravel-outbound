# 0002 Standard Webhooks for fleet signatures

## Status

Accepted

## Date

2026-11-20

## Context

Products needed one outbound webhook signature clients can verify with existing tooling. A home-grown header pair had been sketched but never shipped.

## Decision

Outbound webhooks use [Standard Webhooks](https://www.standardwebhooks.com/): `webhook-id`, `webhook-timestamp` and `webhook-signature` with symmetric `v1` signatures over the exact raw body, `whsec_` secrets, multi-secret rotation bounds and the standard retry schedule. Inbound verification helpers use the same rules (timestamp skew, `hash_equals`, replay dedupe on `webhook-id`). Envelope shape is `{type, timestamp, data}`.

## Alternatives considered

- Custom `X-Qiick-*` HMAC headers: rejected before implementation in favour of the public standard.
- Asymmetric `v2a` in 1.0: deferred; columns are reserved instead.

## Consequences

Released products that still send legacy headers do so only through an explicit compatibility profile beside Standard Webhooks, then drop the legacy headers in a later minor. Consumers must be idempotent on `webhook-id`.

## Links

- Fleet: [Security and release defaults](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0010-security-and-release-defaults.md)
- Related: [0003 Webhook delivery tables](0003-webhook-delivery-tables-ship-in-the-package.md)
