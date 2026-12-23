# Security Policy

## Supported versions

| Version | Security fixes | Supported until |
| --- | --- | --- |
| `1.x` (first stable line, from `1.0.0`) | Yes, as a patch release. | Set at the 1.0.0 release. |
| Latest pre-release and `develop` | Fixed in the next candidate or stable release. | None: not a supported line. |
| `0.x` | No: upgrade to the latest release. | Ended. |

The end date of a major line is published here as a calendar date when the
line ships and is never shortened (Cyber Resilience Act Art. 13(8)).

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
