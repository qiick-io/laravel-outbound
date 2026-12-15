# 0001 SSRF-safe outbound HTTP as the only path

## Status

Accepted

## Date

2026-11-19

## Context

Products call operator-configured URLs for webhooks, discovery documents and similar fetches. Audits found DNS-rebinding gaps where a URL was validated and then contacted without pinning the checked address.

## Decision

All operator-configured outbound HTTP goes through this package's guarded client. The guard parses IPv4 the way curl does, normalises IPv6, blocks metadata and private ranges according to policy, resolves DNS itself and pins every hop with `CURLOPT_CONNECT_TO`. Redirects never use transport auto-follow. `CURLOPT_RESOLVE` alone is not accepted as sufficient.

## Alternatives considered

- Per-product HTTP wrappers: rejected; the same pinning bugs returned in more than one app.
- Rely on framework HTTP fakes in tests only: rejected; transport behaviour is proven with real local requests as well.

## Consequences

OIDC, MCP OAuth CIMD fetches and webhook delivery share one SSRF policy. Products that need a different destination policy compose through the published guard stack rather than bypassing it.

## Links

- Fleet: [Shared packages](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0007-shared-packages-cross-cutting.md)
- Package docs: [cryptography inventory](https://github.com/qiick-io/laravel-outbound/blob/develop/docs/cryptography.md)
