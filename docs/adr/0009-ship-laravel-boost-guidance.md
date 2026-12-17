# 0009 Ship Laravel Boost guidance in the package

## Status

Accepted

## Date

2026-12-16

## Context

Adopters use their chosen coding agent. They need package-specific guidance to dispatch a signed outbound webhook.

## Decision

Ship a short guideline and one skill in the package's Composer distribution. Laravel Boost discovers both for direct dependencies. The adopter runs `php artisan boost:install` and selects the package when prompted.

## Alternatives considered

- Copy the guidance into each application, which would let it drift from the installed package version.
- Require Boost from the package, which would add a dependency for adopters that use other tooling.

## Consequences

Update the guidance alongside the README and public API.

## Links

- [Laravel Boost package guidelines and skills](https://laravel.com/docs/13.x/boost#third-party-package-ai-guidelines)
- [Package pull request](https://github.com/qiick-io/laravel-outbound/pull/167)
