# Security Policy

## Supported versions

| Version | Security fixes | Support end |
| --- | --- | --- |
| `1.0.0-rc.1` and `develop` | Yes, in the next candidate or stable release. | The maintainer sets the 1.0 support date when stable ships. |
| `0.x` | No. | Ended. |

## Reporting a vulnerability

Please do not open a public issue. Use GitHub's private vulnerability reporting
("Report a vulnerability" on the Security tab of `qiick-io/laravel-outbound`).
We aim to acknowledge reports within 72 hours.

This package is a network and cryptographic boundary. Reports about the SSRF
guard (curl-style IPv4, metadata, DNS pinning, redirects), Standard Webhooks
signing or verification (raw body handling, replay windows, `hash_equals`), or
secret parsing are treated as critical.

## Security updates

Security fixes ship free of charge in separate releases on supported lines.
Each published security advisory carries a CVE ID and its fix appears in the
changelog under **Security**. Watch GitHub releases and security advisories
for this repository, and enable Dependabot alerts for applications that
install the package.
