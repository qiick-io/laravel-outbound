# Docs

`qiick/laravel-outbound` provides SSRF-safe outbound HTTP and Standard Webhooks
signing for qiick Laravel products.

Most guidance lives in the root [README](../README.md); this index organises
it by Diátaxis.

## Tutorials

- [Installation and quick start](../README.md) — install the package, configure
  the URL guard and verify with `php artisan outbound:check`.

## How-to guides

- [Security checklist](security-checklist.md) — harden an outbound delivery
  deployment.

## Reference

- [Public API](public-api.md) — the `@api` surface and the deprecation policy.
- [Dependencies](dependencies.md) — the `composer.json` require tree.

## Explanation

- [Design decisions](decisions/) — dated decisions about scope and the 1.0 gaps.
