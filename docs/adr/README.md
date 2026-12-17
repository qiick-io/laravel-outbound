# Architecture Decision Records

Package-specific architecture decisions for `qiick/laravel-outbound`. Fleet-wide decisions (shared packages, migrations freeze, conventions, security defaults) live once in [`qiick-io/app-ui` `docs/adr/`](https://github.com/qiick-io/app-ui/tree/develop/docs/adr) and are linked from here when useful, not copied.

Format: [MADR-light](https://github.com/adr/madr/blob/main/docs/madr-light/template.md).

## Index

| # | Title | Date | Status |
|---|-------|------|--------|
| 0001 | SSRF-safe outbound HTTP as the only path | 2026-11-19 | Accepted |
| 0002 | Standard Webhooks for fleet signatures | 2026-11-20 | Accepted |
| 0003 | Webhook delivery tables ship in the package | 2026-11-24 | Accepted |
| 0004 | Per-endpoint throttle before 1.0 | 2026-11-24 | Accepted |
| 0005 | organisation_id on endpoints and deliveries | 2026-12-01 | Accepted |
| 0006 | Public API boundary for 1.0 | 2026-11-27 | Accepted |
| 0007 | Asymmetric signing deferred past 1.0 | 2026-11-24 | Accepted |
| 0008 | Standard personal-data eraser shape | 2026-11-24 | Accepted |
| 0009 | Ship Laravel Boost guidance in the package | 2026-12-16 | Accepted |
| 0010 | Public names keep their domain terms for 1.0 | 2026-12-17 | Accepted |

## Fleet decisions this package implements

- [Shared packages for cross-cutting concerns](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0007-shared-packages-cross-cutting.md)
- [Core hardening and migrations freeze](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0006-core-hardening-and-migrations-freeze.md)
- [Security and release defaults](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0010-security-and-release-defaults.md)

## How to add a new ADR

1. Add `NNNN-kebab-title.md` with the next number.
2. Use Status, Date, Context, Decision, Alternatives considered, Consequences, Links.
3. Keep the record to one screen; link fleet ADRs in app-ui instead of restating them.
4. Update this index.
