# Governance

`qiick/laravel-outbound` is part of the qiick fleet of Laravel packages and is
stewarded by the qiick maintainers.

## Stewardship

The package lives in the `qiick-io` organisation on GitHub. The maintainer
triages issues, reviews pull requests and cuts releases from `develop` to
`main`. Releases target `develop` first and are squash-merged into `main` as a
merge commit; the maintainer signs each stable tag.

## Decision-making

Design changes are recorded as dated decisions under `docs/decisions/`. Public
API additions and removals go through `docs/public-api.md` and are governed by
the deprecation policy linked there. Breaking changes are allowed only before
the first stable release; after `1.0.0` they follow Semantic Versioning.

## Security

Security vulnerabilities are reported through a private GitHub security
advisory and handled per [SECURITY.md](../SECURITY.md). Do not disclose
suspected vulnerabilities in public issues.

## Releases

The package is pre-1.0 (`0.x`). The public API may change in any minor until
the first stable release, after which it follows SemVer. Each release's
upgrade path is in [UPGRADING.md](../UPGRADING.md).

## Contributing

See [CONTRIBUTING.md](../CONTRIBUTING.md) for how to report issues and submit
pull requests. All contributors abide by the [Code of
Conduct](../CODE_OF_CONDUCT.md).
