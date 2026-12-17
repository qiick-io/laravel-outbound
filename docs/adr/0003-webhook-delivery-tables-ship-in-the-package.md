# 0003 Webhook delivery tables ship in the package

## Status

Accepted

## Date

2026-11-24

## Context

An early design left delivery tables and auto-disable to each product. Reviews found every product rebuilding the same delivery loop with different gaps.

## Decision

The package loads five migrations: `webhook_endpoints`, `webhook_endpoint_secrets`, `webhook_subscriptions`, `webhook_deliveries` and `webhook_delivery_attempts`. `WebhookDeliveryCoordinator` owns claim timing, per-endpoint concurrency, Standard Webhooks retries with `Retry-After`, redelivery that keeps the same `webhook-id`, and auto-disable policy. Work runs from package commands rather than a shipped job base class.

## Alternatives considered

- Signer-only package with product-owned delivery: rejected; deliverability rules cannot be met by signing alone.
- Shipping a framework job base class: deferred; commands keep the runtime explicit.

## Consequences

Products authorize endpoint actions against organisation scope before mutate or redeliver. Schema edits before 1.0.0 fold into the create migrations ([fleet ADR 0006](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0006-core-hardening-and-migrations-freeze.md)).

## Links

- Related: [0002 Standard Webhooks](0002-standard-webhooks-for-fleet-signatures.md)
