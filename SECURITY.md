# Security Policy

## Supported versions

| Version | Security fixes | Supported until |
| --- | --- | --- |
| `1.x` (first stable line, from `1.0.0`) | Yes, as a patch release. | 6 months after the next major version ships, capped by the security support end of the newest Laravel version supported by `1.x`. |
| Latest pre-release and `develop` | Fixed in the next candidate or stable release. | None: not a supported line. |
| `0.x` | No: upgrade to the latest release. | Ended. |

<!-- When a new major ships, add a row for the previous one with "Yes, security fixes only" and its end date (YYYY-MM-DD). -->

One major line supports several Laravel versions for as long as that is easy:
today Laravel 12 and 13. Laravel 14 is added in a minor release when it ships.
When keeping the oldest Laravel version becomes a burden, a new major version
requires a newer one. There are never two full lines.

The current major version gets every fix. When the next one ships, the
previous major version gets security fixes only, for 6 months and never past
the end of
[security support](https://laravel.com/docs/releases#support-policy) of the
newest Laravel version it supports. The table then gives that end as a
calendar date, which is never moved to an earlier day.

## Reporting a vulnerability

Please do not open a public issue. Use GitHub's private vulnerability reporting
("Report a vulnerability" on the Security tab of `qiick-io/laravel-outbound`).
We aim to acknowledge reports within 72 hours.

This package is a network and cryptographic boundary. Reports about the SSRF
guard (curl-style IPv4, metadata, DNS pinning, redirects), Standard Webhooks
signing or verification (raw body handling, replay windows, `hash_equals`), or
secret parsing are treated as critical.

## Security updates

A security fix ships free of charge as a separate release: a patch on every
supported line, never bundled with new features, with an entry under
**Security** in the changelog. Every fix is published in a GitHub security
advisory that carries a CVE ID, requested from GitHub before the advisory is
published, so the GitHub Advisory Database, Dependabot and `composer audit`
report it. Watch GitHub releases and security advisories for this repository,
and enable Dependabot alerts for applications that install the package.

Every release attaches a CycloneDX SBOM and a source archive with build
provenance, verifiable with `gh attestation verify`.

## Release integrity

Release tags are signed by the maintainer and show as **Verified** on GitHub.
A release whose tag is not Verified is not ours.
