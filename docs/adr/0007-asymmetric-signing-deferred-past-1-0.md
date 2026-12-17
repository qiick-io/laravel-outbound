# 0007 Asymmetric signing deferred past 1.0

## Status

Accepted

## Date

2026-11-24

## Context

Standard Webhooks defines asymmetric verification, but no qiick product needs it for 1.0, and shipping it half-finished would freeze the wrong columns.

## Decision

Symmetric `v1` is the 1.0 signing mode. Asymmetric `v2a` and related helpers stay out of 1.0. Schema columns reserved for later asymmetric material remain present but unused, and release notes say so.

## Alternatives considered

- Ship `v2a` in 1.0: rejected; no adopting product required it and the verifier surface was unfinished.
- Omit reserved columns: rejected; adding them after freeze would need additive migrations on hot tables.

## Consequences

Products must not rely on asymmetric fields. A future minor can enable `v2a` additively once the public verifier contract is ready.

## Links

- Related: [0002 Standard Webhooks](0002-standard-webhooks-for-fleet-signatures.md)
