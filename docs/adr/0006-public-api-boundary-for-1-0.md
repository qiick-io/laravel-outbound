# 0006 Public API boundary for 1.0

## Status

Accepted

## Date

2026-11-27

## Context

1.0 freezes what products and sibling packages may depend on. Several delivery helpers are implementation detail; the URL guard return type is not.

## Decision

`docs/public-api.md` and an architecture test list every `@api` type. Delivery store, disable policy, package model trait and console command classes are `@internal`; command names stay public. `AuthorizedDestination` and `DnsHostResolver` stay `@api` because the guard returns them to callers such as `qiick/laravel-oidc`. Transport, signer, verifier, rotator and retry policy resolve from the container; constructors stay internal.

## Alternatives considered

- Mark the guard result internal: rejected; a public method cannot return a hidden type.
- Freeze every class under `src/`: rejected; that prevents internal refactors without majors.

## Consequences

Sibling packages build only on the published list. Fakes used in product tests are `@api` and mutation-tested like production code.

## Links

- [Public API](https://github.com/qiick-io/laravel-outbound/blob/develop/docs/public-api.md)
