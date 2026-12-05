# Laravel Outbound repository rules

Read before changing the package integration, public API, HTTP security, webhook signing, retry policy or mutation tests.

- The package namespace is `Qiick\Outbound\`. The auto-discovered provider is `Qiick\Outbound\Laravel\OutboundServiceProvider` and the config publish tag is `outbound-config`.
- Follow the binding 2026-11-20 design in the knowledge base at `projects/qiick/packages/laravel-outbound-design.md`. Its public API names, SSRF evaluation order and security tests are normative. Where it is silent, follow `qiick/laravel-oidc`.
- Preserve the mutation targets as they become available. They are `RemoteUrlGuard`, cURL IPv4 and `CONNECT_TO` handling, the `PinnedHttpClient` redirect loop, the Standard Webhooks signer and verifier, and `RetrySchedule`. See the [package test and mutation commands](../../README.md#development).
