# 0010 Public names keep their domain terms for 1.0

## Status

Accepted

## Date

2026-12-17

## Context

The fleet code standard gives every class that is not an Eloquent model a role suffix, and value objects take `Data`. The 1.0 naming review found public value classes without it: `WebhookMessage`, `SignedWebhook`, `WebhookSigningSet`, `WebhookIdClaim`, `WebhookSecret`, `HttpRequestOptions`, `OutboundHttpLimits`, `RetryDecision`, `RetryAfter`, `AuthorizedDestination` and `UrlGuardOptions`. The package also uses role nouns outside the fleet table: `Signer`, `Verifier`, `Rotator`, `Guard`, `Resolver`, `Store`, `Coordinator`, `Client`, `Policy` for retries, and `Proxy`. 1.0 freezes these names, and sibling packages and products already type against them from the release candidate.

## Decision

The `@api` names listed in `docs/public-api.md` stay as they are. This is a recorded exception to the role suffix rule, not a rename.

- The value classes carry the terms of Standard Webhooks and of the HTTP and SSRF domains. `WebhookMessage` is the specification's own word for the envelope; `WebhookMessageData` would name the same thing less clearly.
- The role nouns are the package's own roles, which the standard allows a package to add. The namespaces are domains, not role folders, so the architecture test config maps no namespace to a suffix.
- New internal DTOs take the `Data` suffix, as `DeliveryOutcomeData` and `OutboundHttpStackData` do. Interfaces, enums, events, exceptions, commands, listeners and notifications already follow the table, and the shared architecture test enforces them.
- Boolean options keep the verb form adopters already pass as named arguments and mirror in config: `UrlGuardOptions::$httpsOnly` and `$enforceHostAllowlist`, `HttpRequestOptions::$followRedirects` and `$allowCrossOriginRedirects`, `ErasureReport::$dryRun`, and the config keys `migrations.load`, `ssrf.allow_private_hosts`, `ssrf.https_only` and `webhooks.schedule` with their `OUTBOUND_*` variables. They read as booleans without an `is`, `has`, `can` or `should` prefix, and a rename would change constructor calls, published config files and deployed environments.
- The same review found no `organization` spelling, no cryptic public name and no comment that cites a private document.

## Alternatives considered

- Rename the eleven value classes to `*Data` before 1.0: rejected. Every adopter of the release candidate would change imports and type hints for `dispatch()`, the signer, the verifier and the URL guard, with no change in behaviour and names further from the Standard Webhooks vocabulary. The boolean options have the same cost.
- Rename and keep deprecated aliases: rejected. The aliases would be public surface for the whole 1.x line.

## Consequences

The public names are stable through 1.x. A reviewer who meets one of these classes checks this record instead of asking for a suffix. A new public value class needs either the `Data` suffix or an entry here, and a new public boolean takes the standard prefix.

## Links

- [Public API](https://github.com/qiick-io/laravel-outbound/blob/develop/docs/public-api.md)
- [0006 Public API boundary for 1.0](0006-public-api-boundary-for-1-0.md)
