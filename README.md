<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/assets/header-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset=".github/assets/header-light.svg">
    <img alt="laravel-outbound: Safe outbound HTTP and webhooks for Laravel" src=".github/assets/header-light.svg" width="100%">
  </picture>
</p>

# qiick/laravel-outbound

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/qiick-io/laravel-outbound/badge)](https://scorecard.dev/viewer/?uri=github.com/qiick-io/laravel-outbound)
[![Packagist](https://img.shields.io/packagist/v/qiick/laravel-outbound?include_prereleases)](https://packagist.org/packages/qiick/laravel-outbound)

PHPStan at `max` and the existing CI checks cover PHP. CodeQL covers GitHub Actions and JavaScript/TypeScript.

SSRF-safe outbound HTTP and Standard Webhooks signing for qiick Laravel products.

## What it is / who it is for / not for

**What it is.** One canonical path for SSRF-safe outbound HTTP and Standard Webhooks (`whsec_` secrets, `v1` signatures, retries and disable policy).

**Who it is for.** qiick Laravel products that call operator-configured URLs or deliver webhooks.

**Who it is not for.** Not a general HTTP client without SSRF rules. Not an inbound webhook *product*; verification helpers exist so a product can receive Standard Webhooks, but the product owns the HTTP endpoint.

## Status

This package is a 1.0 release candidate. The documented public API
and published migrations freeze at the first candidate. Check the
[CHANGELOG.md](./CHANGELOG.md) and [upgrade guide](UPGRADING.md) before updating an existing install.

## Purpose

One canonical path for:

- **SSRF-safe outbound HTTP** — curl-style IPv4 reading, metadata blocking
  (including Alibaba/Oracle even when private hosts are allowed), resolve-all
  DNS checks, and `CURLOPT_CONNECT_TO` pinning (never `CURLOPT_RESOLVE` alone).
- **Standard Webhooks** — symmetric `v1` signing and verification over the
  exact raw body bytes, multi-secret rotation bounds, and pure retry schedules.

- **Webhook delivery storage** — the five delivery tables ship as package
  migrations, so every product stores endpoints, secrets, subscriptions,
  deliveries and attempts in one shape (see [Webhook tables](#webhook-tables)).
- **Webhook delivery** — fan-out to subscribed endpoints, signed attempts
  through the pinned client, the Standard Webhooks retry schedule with
  `Retry-After`, and per-endpoint concurrency (see
  [Webhook delivery](#webhook-delivery)).

The package supports a filtering egress proxy. Asymmetric Standard Webhooks
(`v2a`) is reserved for a future release.

## Threat model

Attackers who control a destination URL (webhook endpoint, IdP discovery URL,
user-supplied fetch target) must not reach:

- Known cloud metadata addresses and names, including Oracle Cloud and
  Scaleway IPv6 addresses, even when private hosts are allowed
- Loopback, private, CGNAT, link-local, ULA, unspecified and special-purpose
  networks such as documentation ranges when private hosts are disallowed
- IPv4-translated IPv6 addresses and transition prefixes (NAT64, 6to4, Teredo)
- DNS-rebinding races (pin the checked address with `CURLOPT_CONNECT_TO` on
  every hop; redirects never use transport auto-follow)
- Signature forgery on inbound Standard Webhooks (exact raw body, integer
  timestamps, tolerance window, `hash_equals`); consumers must also dedupe
  `webhook-id` within the tolerance window

`WebhookDeliveryCoordinator` enforces per-endpoint concurrency, the webhook
timeout, `Retry-After`, 410 and auto-disable after repeated failures.

The application owns endpoint authorization. Route binding by `public_id`
loads a record by identifier. Before redelivery, disabling an endpoint or
rotating a secret, the product's policy must authorize the action against the
endpoint's current `organisation_id` and any finer product scope.

Encrypted columns protect confidentiality and integrity under the application
key. A value is bound to its table, its column, the `public_id` of its row and,
for a signing secret or a delivery body, the `endpoint_id`: it does not decrypt
once one of them differs. A delivery body is sent or exported only when it
matches the digest stored at dispatch. Plaintext columns are not authenticated,
these identifiers included. Whoever can write to `webhook_endpoints` decides
where an endpoint's deliveries go, with their headers, bodies and signatures,
and which events it receives. Restrict write access to the database.

Endpoint URLs are stored in plaintext. Put credentials in encrypted
endpoint headers. The default DNS resolver uses the deployment's DNS
settings. For webhook sends and HTTP calls with an explicit
`totalDeadlineSeconds`, it shares the deadline with the transport.
The [cryptography inventory](docs/cryptography.md)
describes the algorithms and key management in use.

## Requirements

- PHP `^8.4` with `ext-curl`, `ext-intl`, and `ext-mbstring`
- `illuminate/contracts`, `illuminate/database`, `illuminate/http`,
  `illuminate/notifications` and `illuminate/support` ^12.71 or ^13.40
- `guzzlehttp/guzzle` ^7.19.1 or ^8.8.1
- SQLite, MySQL, MariaDB or PostgreSQL. The CI matrix includes MySQL 8.4,
  MariaDB 11.4 and PostgreSQL 17 through mirror.gcr.io. MySQL requires `utf8mb4_0900_bin` (8.0.17+)
  and MariaDB requires `utf8mb4_nopad_bin`.
- `proc_open` enabled and the PHP CLI available to the processes that send
  webhooks or pass `HttpRequestOptions::totalDeadlineSeconds`. The default
  resolver looks names up in a child PHP process, so the send deadline can
  stop a slow lookup. Without it, each such send is recorded as `refused`
  with `internal_error`. A web process also needs `php` on its `PATH`.

## Install

```bash
composer require qiick/laravel-outbound:^1.0@rc
php artisan vendor:publish --tag=outbound-config
php artisan migrate
```

The service provider is auto-discovered and loads the package migrations. To
keep the migration files in your application instead, read
[Webhook tables](#webhook-tables) before you migrate.

Run `php artisan outbound:check` in the deploy pipeline (fleet convention F2):
it exits `1`, one line per problem, when the webhook tables or the
configured users table are missing, when a webhook table still has the
columns of an older beta, or when the cache cannot atomically
release a webhook id claim by its owner. It also flags schedules
that still use the removed beta name `outbound:webhooks:work` or
`outbound:webhooks:prune`, with the replacement. Active private-network
and plain-HTTP exceptions appear as warnings, and so does a users table
without the `public_id` that [redelivery events](#redelivery) name the user by.
A missing `outbound:work-deliveries` schedule is a warning too: without it, or a
job of your own that calls `work()`, stored deliveries are never sent (see
[Webhook delivery](#webhook-delivery)).
Boot refuses invalid config and names the key.

In an application with Laravel Boost, run `php artisan boost:install` and select the package when prompted to install its [guidelines](resources/boost/guidelines/core.blade.php) and [skill](resources/boost/skills/qiick-outbound-dispatch-webhook/SKILL.md).

## Public API

### SSRF

```php
use Qiick\Outbound\Ssrf\RemoteUrlGuard;

$destination = app(RemoteUrlGuard::class)->authorize('https://example.test/hook');
// $destination->guzzleCurlOptions() → CURLOPT_CONNECT_TO pin only
```

`assertBrowserUrlIsSafe()` checks URL shape, host syntax, scheme and
credentials for browser redirects. It does not apply the host allowlist or the
port policy: compare the host yourself when a redirect must stay on known hosts.
Both guard entry points refuse raw ASCII control characters.

A product adds metadata or control-plane hosts of its own platform to the ones
the guard always refuses, also with private hosts allowed, by binding a
`Contracts\MetadataPolicyContract`. Bind it in a provider's `register()` or
`boot()` before first resolving `RemoteUrlGuard` or `PinnedHttpClient`.
The same applies to a custom `HostResolverContract`. The guard normalises
each entry (a lowercased name without its trailing dot, a canonical IP) and
takes the union with its own list, so a policy can never unblock a host.

With private hosts allowed, the guard still refuses the metadata list, but
other link-local addresses (`169.254.0.0/16`, `fe80::/10`) are reachable like
any private host. If your platform serves anything sensitive on link-local
addresses besides the listed metadata endpoints, add those hosts through a
`MetadataPolicyContract`, or keep private hosts disallowed.

```php
$this->app->instance(MetadataPolicyContract::class, new class implements MetadataPolicyContract
{
    public function additionalMetadataHosts(): array
    {
        return ['metadata.platform.internal', '10.255.0.1'];
    }
});
```

### Pinned HTTP client

```php
use Qiick\Outbound\Http\HttpRequestOptions;
use Qiick\Outbound\Http\OutboundRequest;
use Qiick\Outbound\Http\PinnedHttpClient;

$client = app(PinnedHttpClient::class);
$response = $client->send(
    'POST',
    'https://example.test/hook',
    function (OutboundRequest $request): void {
        $request->asJson(['event' => 'created'])->accept('application/json');
    },
    new HttpRequestOptions(followRedirects: true, maxRedirects: 3),
);
```

The configure callable receives a package-owned {@see OutboundRequest} only
(headers, query on the authorised URL, raw/json/form/multipart body, Accept /
Content-Type). It never sees Laravel's `PendingRequest`, so it cannot change
the URI, timeouts, proxy, pin, redirects, verify, or stream. Transport settings
are re-applied by wrapping the curl handler.

A timeout or size you do not name in the options, or a call without options,
uses the container's `outbound.http.timeout_seconds`,
`connect_timeout_seconds` and `max_response_bytes`. A call may choose other
values up to `max_timeout_seconds`, `max_connect_timeout_seconds` and
`max_response_bytes`; a higher one throws `InvalidArgumentException` before
anything is sent. Redirects require both
`followRedirects: true` and an explicit, positive `maxRedirects`.

Transport never auto-follows. When redirect following is on, each `Location` is
resolved, SSRF-checked, and re-pinned. Cross-origin redirects are off by
default; when opted in, only 301/302/303 are allowed (body dropped) — cross-origin
307/308 are always refused, and only Accept / Accept-Language / User-Agent /
Content-Type (when a body is kept) are forwarded. Caller query values apply to
the first hop only. `OutboundRequest` refuses Host / X-Host / X-Original-Host and routing headers (`X-Forwarded-*`, `Forwarded`, `X-Original-URL`, `X-Rewrite-URL`). The
client uses a private HTTP factory so shared `Http::globalOptions(['handler'])`
cannot bypass the pin. Of the factory's `curl` options only TCP tuning
(`CURLOPT_TCP_NODELAY`, `CURLOPT_TCP_KEEPALIVE`, `CURLOPT_TCP_KEEPIDLE`,
`CURLOPT_TCP_KEEPINTVL`) is kept; the client's redirect, protocol, pinning,
timeout, proxy and TLS settings always win. Environment proxies are disabled so they cannot bypass
CONNECT_TO. The container client takes its timeout caps, response size limit
and total redirect deadline from `outbound.http.*` config. Calls can only
narrow those limits.

A transport failure throws `OutboundHttpException` with a fixed message and
`transportErrorKind()`: `timeout` (curl or the chain deadline), `tls`, `dns`
or `connection`, read from the curl errno. Neither the message nor the
exception chain names the host, the pinned address or the URL. Refusals the
client makes itself (response size, redirect rules) have no kind.

**Egress proxy.** Set `outbound.http.egress_proxy` (`OUTBOUND_EGRESS_PROXY`,
for example `http://user:secret@egress.internal:3128`) to route every request
from the container client through a filtering forward proxy, as Standard
Webhooks "Server side request forgery (SSRF)" recommends. This is a deployment
setting. Null sends directly. The supported Guzzle releases keep the
`HTTP(S)_PROXY` and `NO_PROXY` environment variables out of both paths. Any
value other than an HTTP(S) proxy URL, null or an empty string stops the boot.

- The guard still authorises and pins every destination, so the proxy adds a
  network-layer control without replacing the application one. curl is
  forced into tunnel mode, also for plain `http://`: the proxy receives
  `CONNECT <guard-approved address>:<port>`, never a URL or a host name to
  resolve, so it cannot be steered to an internal address the guard refused.
  A refused destination never reaches the proxy.
- Only `http://` and `https://` proxies with a host and nothing after the
  port are accepted, checked at boot; a SOCKS proxy could resolve names
  itself. The proxy's own address is trusted infrastructure, not checked by
  the guard. Name the port: without one, libcurl uses 1080 for an `http://`
  proxy and 443 for an `https://` one.
- `EgressProxy` keeps the credentials out of string casts, dumps (`dump()`,
  `dd()`, `var_export()`), serialization, exception messages and exception
  traces; a proxy refusal surfaces as a transport error with the fixed
  messages above.


### Isolated policies and testing

Use `OutboundHttpStackData::make($hostResolver, limits: $limits)` for an
isolated guard and client. The default requires HTTPS and refuses private
addresses. Set `allowPrivateHosts` and `httpsOnly` explicitly when the
integration has a different trusted deployment policy.

Pass `metadataPolicy: $metadataPolicy` to add metadata hosts and addresses
to the package's built-in refusals for this stack. The guard and client
share the resulting policy.

The isolated client sends directly with package request defaults and the
supplied limits. Use the container client for deployment HTTP settings and
blocked-request events. See the [public API](docs/public-api.md#isolated-stacks-and-test-fixtures)
for configuring an isolated metadata policy and installing a test fixture.

`Http::fake()` and `Http::globalOptions()` on the shared facade factory do **not**
reach `PinnedHttpClient` when the service provider binds a private factory. Each
transfer also strips a request-level `handler` from factory global options so a
poisoned factory cannot bypass CONNECT_TO on Guzzle 7. In tests, pass
`Qiick\Outbound\Testing\FakeOutboundHttpFactory::fake([...])` as the
`httpFactory` argument to `OutboundHttpStackData::make()`.

A new test database is recorded as converted. A test that needs a legacy
encrypted row to be accepted deletes the row in
`webhook_encryption_conversions` first. Do this only in tests.

### Standard Webhooks

```php
use Qiick\Outbound\Webhooks\StandardWebhookSigner;
use Qiick\Outbound\Webhooks\StandardWebhookVerifier;
use Qiick\Outbound\Webhooks\WebhookSecret;

$secret = WebhookSecret::parse('whsec_…'); // 24–64 raw bytes after base64
$signer = app(StandardWebhookSigner::class);
$signed = $signer->sign($msgId, $unixSeconds, $rawBody, [$secret]);

$verifier = app(StandardWebhookVerifier::class); // cache-backed webhook-id dedupe
$claim = $verifier->verify(
    $rawBody,
    $signed->headers['webhook-id'],
    $signed->headers['webhook-timestamp'],
    $signed->headers['webhook-signature'],
    [$secret],
    new DateTimeImmutable('now'),
    // Required: identifies the secret or endpoint, never shared by tenants.
    dedupeScope: 'orders-webhook',
);
```

Signing uses exact raw body bytes (`msg_id.timestamp.body`). Multi-secret
rotation emits space-separated `v1,<base64>` signatures. Verification fails
closed on non-integer timestamps, skew outside the tolerance window (both
directions), oversize payloads, too many signatures/secrets, and uses
`hash_equals` against every candidate (no early return). Timestamp tolerance
alone is **not** replay protection: after a signature match the verifier
atomically `claim`s `(scope, webhook-id)` until `timestamp + tolerance + 1`
(covers sender skew and holds through the last accepted second). The
seen-id store supports Laravel **database and Redis** owner-checked locks,
with keys under the versioned prefix `outbound:whid:v1:`.
With the database driver, apply Laravel's cache and cache-lock migrations.
Array locks are available in tests. `outbound:check` reports an unsupported
driver. Resolving the default `SeenWebhookIdStoreContract` with that driver throws
`UnsupportedWebhookIdCacheStoreException`. Catch the typed duplicate,
storage and invalid-signature exceptions in the receiver.

`verify()` requires a dedupe store and returns the `WebhookIdClaim` it won. A
consumer whose processing fails after that gives it back with
`SeenWebhookIdStoreContract::release($claim)`, so the sender's retry or redelivery
(same `webhook-id`) is processed instead of being dropped as a duplicate.
Release compares the owner token and deletes in one storage operation.
A replacement owner keeps its lock if the previous owner releases after
expiry. A store failure throws `WebhookIdStoreFailedException`.

The signer, verifier and `WebhookMessage` require a non-empty `webhook-id`
of at most 191 bytes (the stored `event_id`) of visible ASCII characters
(0x21–0x7E), excluding the `.` field separator. `WebhookMessage` requires the
event type to be at most 191 bytes of
dot-separated segments of letters, digits and underscores (`invoice.paid`,
Standard Webhooks "Event types").

Two events carry no secret and no body: `WebhookSignedEvent` (webhook id,
timestamp, signature count, body length) after each signing, and
`OutboundRequestBlockedEvent` (host and the guard's reason, never the path
or query) when the container-resolved `PinnedHttpClient` refuses a
destination, for alerting on attempts to reach internal addresses.

Both are dispatched synchronously, before the refusal is thrown or the
signature returned, so their listeners must not throw: make them
`ShouldQueue` or catch inside. A listener that throws replaces the
`UnsafeUrlException` or `WebhookException` a direct caller expects (the request still
fails closed and nothing is sent), and in the delivery coordinator the
attempt is recorded as `internal_error` instead of its real outcome. The
host in `OutboundRequestBlockedEvent` comes from `parse_url()`, not from the
guard's own parse: rely on it for alerting, not for decisions.

`WebhookSecret::parse()` requires the `whsec_` prefix. Persist a secret
reference or store the canonical `whsec_` string from `serialized()` in a
secrets store. Request builders and objects holding wire credentials also
refuse PHP serialization. Explicit access to signing keys, request snapshots
and wire properties is for the signing and transport paths.

`HttpRequestOptions`, `AuthorizedDestination`, `SignedWebhook` and
`WebhookIdClaim` keep their public wire properties. Native `var_dump()`,
`print_r()` and JSON omit those sensitive properties. The Laravel service
provider registers Symfony VarDumper casters for `dump()` and `dd()`.
`var_export()`, array casts, `get_object_vars()` and reflection still read
the public values. Use the redacted JSON representation or log specific
operational fields.

Webhook models hide secret-bearing columns, including endpoint URLs, from
their default array and JSON output and redact them in native and Symfony
dumps. PHP serialization refuses a model containing those attributes. For
queued jobs, use Laravel's model identifiers or pass the model's public id
and reload it. Direct model introspection, including `var_export($model)`,
`(array) $model` and `getAttributes()`, reads raw Eloquent state. Laravel's
SQL bindings, HTTP transport events and middleware also carry raw data.
Keep this diagnostic data out of logs and error reports. Use identifiers,
status and `displayHost()` for endpoint log context.

Official vectors: `tests/Fixtures/StandardWebhooks/` (standard-webhooks
`@ 3d65b1824b6697f05a5a4584e7062bd23512fc8e`).

### Secret rotation

An endpoint signs with its **signing set**: the primary secret plus the
non-revoked secrets whose `expires_at` is still in the future, primary first,
at most `outbound.webhooks.max_secrets` (4). `SecretRotator` keeps exactly one
primary per endpoint, under a row lock on the endpoint:

```php
use Qiick\Outbound\Webhooks\SecretRotator;
use Qiick\Outbound\Contracts\WebhookSecretResolverContract;

$rotator = app(SecretRotator::class);

$secret = $rotator->issue($endpoint);             // first primary
$secret = $rotator->rotate($endpoint);            // old primary signs 24 h more
$secret = $rotator->rotate($endpoint, graceSeconds: 0); // leaked: old key stops now
$rotator->revoke($oldSecret);                     // a grace secret stops now

$secret->secret; // the whsec_ string: show it once, never again

$signingSet = app(WebhookSecretResolverContract::class)->signingSetFor($endpoint);
$signer->sign($msgId, $unixSeconds, $rawBody, $signingSet->secrets());
$signingSet->secretPublicIds(); // record which secrets signed, never their bytes
```

`max_secrets` is a hard limit of 1–4: a larger value is refused when the
application boots. An issue or a rotation that would push the set past it is
refused: revoke an old secret first. The primary cannot be revoked; rotate
with a zero grace period instead. `rotate()` accepts any non-negative grace
period: check a period that comes from a request against your own maximum. A deleted endpoint gets no new secret, but
its old secrets can still be revoked. Grace periods are measured in UTC: the
package models store and read every date as UTC whatever `app.timezone` is,
so a daylight-saving change never stretches or cuts one. The resolver fails closed when an endpoint has no active
primary or more than one. Only `v1` rows with a valid `whsec_` secret sign. The `v2a` scheme is reserved. A product that keeps its secrets elsewhere binds its own `WebhookSecretResolverContract`.

### Webhook delivery

```php
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;
use Qiick\Outbound\Webhooks\WebhookMessage;

app(WebhookDeliveryCoordinator::class)->dispatch(
    new WebhookMessage('msg_'.Str::ulid(), 'invoice.paid', now()->toDateTimeImmutable(), ['invoice' => $invoice->public_id]),
    scope: (string) $project->id, // exactly what the product's scope column stores; omit for instance scope
    subjectPublicId: $customer->public_id, // the person the event is about, if any (see Erasure)
);

// routes/console.php
Schedule::command('outbound:work-deliveries --limit=200 --max-seconds=60')
    ->everyFiveSeconds()
    ->withoutOverlapping(5)
    ->runInBackground();

// Optional second worker: never sends to slow-lane endpoints (see below).
Schedule::command('outbound:work-deliveries --limit=200 --max-seconds=60 --skip-slow')
    ->everyFiveSeconds()
    ->withoutOverlapping(5)
    ->runInBackground();
```

`dispatch()` stores one pending delivery per active endpoint subscribed to the
type (or to `*`), with the exact body every attempt signs. It throws
`WebhookException` before storing a body above `outbound.webhooks.max_payload_bytes`.
Dispatching the same message again creates nothing. `outbound:work-deliveries` takes up to `--limit`
(50) due deliveries, and with `--max-seconds` starts no attempt once that
long has passed; it leases each delivery on its own right before its send, signs
each attempt with the endpoint's signing set
and a fresh `webhook-timestamp`, and POSTs it through `PinnedHttpClient`
only: SSRF guard, pinned address, no proxy but the configured egress proxy, never a redirect. Retries are
driven by `next_attempt_at`, so the first retry is as punctual as the
schedule above, and a retry 24 h away survives a queue loss.

Each schedule entry uses `withoutOverlapping()` to run one worker of its
kind, also across servers when the scheduler hosts share a cache; the two
command lines have separate locks. The
worker shares its time between units: the organisation of an endpoint, else
its value of `outbound.webhooks.scope_column`, else the user in its
`created_by`, else one unit shared by all endpoints with none of them.
Before each send, it picks the unit
that has used the least worker time, with ties going to the oldest due
delivery. Every attempt counts toward that time, which the
`webhook_worker_time` table adds up per ten-minute window across runs and
workers, so a unit whose sends were slow waits behind the others in later
runs too. A run takes due deliveries in batches of one per free slot and
takes the next batch as soon as a unit that has used less time has run out
of candidates, until the budget, `--limit` (the maximum attempts per run) or
the due work runs out.

When several units have due work in a run bounded by `--max-seconds`, each
send may use a sixth of the budget (10 s of the 60 s above), capped by the
webhook timeout and at least the connect timeout (within the budget), and no
send starts with less than that left: the run ends a little early instead of
cutting a send short. A run with one unit lets its last send finish, so it can
overrun the budget by one send. For the full 15-second timeout in shared runs,
use `--max-seconds=90` or more.

Endpoints that answer slowly are kept from holding the worker:

- **Pause:** a timed-out endpoint (or one whose address took 2 s or more to
  resolve) is not tried again for 30 s, doubling with each strike up to
  32 min. Its deliveries stay due and keep their attempts; the other
  endpoints of its unit go on. Re-enabling the endpoint clears its standing,
  and a manual redelivery ends the pause.
- **Slow lane:** an attempt that took 2 s or more, whatever its outcome,
  strikes the endpoint; strikes lapse one an hour, and a fast answer does not
  clear them. An endpoint with a strike, or with no success yet, is in the
  slow lane. While other work is due, healthy work goes first for four times
  as long as the previous slow-lane send took, so slow-lane sends take at
  most about a fifth of the worker's time, across workers and runs. With no
  other work due, the slow lane runs freely.
- **`--skip-slow`:** the worker sends nothing to slow-lane endpoints. Run it
  as a second worker (above) so an event for an endpoint in good standing
  does not wait behind a slow send.

A unit that answers slowly still gets turns, only fewer, and every unit gets
an equal share when all of them have more due work than the worker can send.
Sends are one at a time, so on a single worker a new event can still wait up
to one share (10 s under `--max-seconds=60`) behind a slow send, for example
the first slow answer of an endpoint in good standing. The `--skip-slow`
worker or a shorter `outbound.webhooks.timeout_seconds` lowers that wait.
Set `organisation_id`, a scope value or `created_by` on every endpoint:
endpoints with none of them share one unit, so their deliveries take turns
by due time between themselves rather than by a share each. Deployments where a single account can
manage many organisations should account for their combined delivery load
when setting worker capacity, for example by running more workers or a
shorter `outbound.webhooks.timeout_seconds`.

- **Timeout:** `outbound.webhooks.timeout_seconds` (15 s, Standard Webhooks
  "Request timeouts") covers address resolution and transport. Application
  code can set a shorter `timeout_seconds` on an endpoint. The HTTP
  maximum and chain deadline still apply.
  The model refuses an endpoint timeout below 1 with an
  `InvalidArgumentException`; a stored one falls back to the webhook timeout.
  Other outbound calls keep `http.timeout_seconds` (5 s).
- **Failures:** every non-2xx answer (3xx included: redirects are never
  followed), timeout and connection error is retried on the schedule: the
  endpoint's `retry_preset` or the configured one, with `max_attempts` (10 for
  `standard`: 75 h 35 min) bounded by `outbound.webhooks.max_attempts` and
  snapshotted at dispatch. A guard or signer refusal
  is recorded as `refused` and retried the same way, and so is an endpoint row
  the request cannot be built from (`internal_error`). 410 Gone stops the
  delivery at once (`exhausted`, `gone`) and disables the endpoint (see
  [Auto-disable](#auto-disable)).
- **Retry-After** (429, 502, 503, 504): jitter is applied to the schedule
  first, then the retry waits at least the header's delay from receipt of the
  response, plus up to min(jitter, delay / 2). A delay above
  `retry_after_cap_seconds` (24 h by
  default, at most 30 days) stops automatic retries with
  `retry_after_exceeds_cap`. Attempts record delays beyond 30 days as
  2,592,001 seconds to indicate they exceeded the limit. The public
  `RetryAfter::parse()` helper still returns at most 30 days. Only the first
  `Retry-After` counts. The worker accepts all three HTTP-date formats.
- **Concurrency and fairness:** at most the endpoint's `max_concurrency`
  (`default_max_concurrency`, 2) attempts in flight per endpoint, across
  workers and within `outbound.webhooks.max_concurrency`. Each delivery is
  leased atomically before its send for the chain deadline plus a minute.
  Once another worker takes over an expired lease, the previous worker's
  result cannot change that delivery. A crash before the sender
  records the receiver's response can still cause another attempt with the same
  webhook ID. Each batch uses the free slots at each endpoint. An endpoint with all
  slots leased, with concurrency set to zero, or paused after a timeout
  leaves room for other endpoints.
- **Throttle:** an endpoint's `rate_limit_per_minute`
  (null or 0: no limit; set by the product's code, not mass-assignable)
  caps the attempts started for it in a fixed one-minute window; a delivery
  over the limit stays due and goes out in a later run. After a 429, 502, 503
  or 504, or after two consecutive timeouts, the endpoint's concurrency is
  halved (at least 1) until its next success. Both are decided under the same endpoint row lock as the
  concurrency, so parallel workers agree.
- **HTTPS:** `outbound.ssrf.https_only` defaults to `true`. An endpoint can
  require HTTPS even if the deployment allows HTTP.
- **Private hosts:** `ssrf.allow_private_hosts` is the ceiling, and an
  endpoint reaches private hosts only when its `allow_private_hosts` is
  `true` too. The column is never null and defaults to `false`, so turning
  the global setting on opens no endpoint by itself; it is not
  mass-assignable.
- **Records:** each attempt row keeps the status, HTTP status, error code
  (`http_status`, `gone`, `timeout`, `tls`, `dns`, `connection`, `transport`
  for a client refusal without a transport kind such as a response over
  `max_response_bytes`, `ssrf_refused`, `signing`, `request_refused`,
  `internal_error`), sanitised message, the secrets that
  signed, duration, `Retry-After`, and only the `content-type`,
  `retry-after`, `x-request-id` and `date` response headers, as valid UTF-8
  without control characters, at most 255 characters each. The receiver's
  `X-Request-Id` is stored in `receiver_request_id` (`string(128)`, token
  characters `A-Z a-z 0-9 . _ : -` only): it is sanitised to that alphabet,
  then stored whole or null; it is never silently truncated. The response body
  is never stored.
  If the database still refuses the receiver's text, the attempt is stored
  without it: a delivered webhook is never sent again because of it. The
  endpoint's failure streak (`consecutive_failures`, `failing_since`,
  `last_success_at`) moves with every attempt.

### Auto-disable

On by default: an endpoint that answers **410 Gone** is
disabled at once; otherwise it is disabled after **5 days without a
successful attempt and at least 10 failed attempts in a row**. Five days is
longer than one full 75 h schedule, so at least one delivery has used every
retry first. Bind `Contracts\WebhookEndpointDisableSettingsContract` to supply
defaults from the product's settings. The contract's thresholds must be
at least 1. An endpoint's `auto_disable` overrides the default when set.
Like `created_by`, the attribute requires an explicit product-side write
after authorisation.
Only the receiver's failures count (an HTTP error or a transport error): a
refusal on the package's side (signing, the SSRF guard, an internal error)
leaves the streak as it is. A success another worker records while a
disable is being decided cancels it.

A disabled endpoint gets no new deliveries and its pending ones wait. Each
disable fires `WebhookEndpointDisabledEvent` (public id, reason, time) once,
so a product can add its own channels. The package also emails the
endpoint's `created_by` user, loaded with `auth.providers.users.model`
(`WebhookEndpointDisabledNotification`, queued), for automatic disables only.
The default does not check that the creator still has access to the endpoint:
a product whose users can leave an organisation binds the contract below.
To choose recipients, bind a
`Contracts\WebhookEndpointNoticeRecipientsContract` whose `recipientsFor()`
returns the notifiables, users or `Notification::route('mail', ...)`; an
empty list sends nothing. The mail is in English only: to send it in another
language, return an empty list and send your own notification from the event.
The mail
carries no text a tenant wrote: a free-form name could hold a bare URL that
mail clients turn into a link. It names the endpoint by its host (a valid
host name or IP literal, else "an unknown host"; `WebhookEndpoint::displayHost()`
gives the same to a product's own notices) and its public id, never
its URL, and its only link is the product's own endpoint page,
`outbound.webhooks.auto_disable.endpoint_url` with `{endpoint}` replaced by
the public id (no link when unset).

```php
$coordinator = app(WebhookDeliveryCoordinator::class);

$coordinator->disableEndpoint($endpoint); // reason "manual", no email
$coordinator->enableEndpoint($endpoint);  // clean failure streak; pending deliveries resume
```

`enableEndpoint()` is the only supported way back: setting `is_active` by
hand leaves `disabled_at`, `disabled_reason` and the failure streak behind.

A delivered webhook (a 2xx) fires `WebhookDeliveredEvent` once the attempt
is stored and committed: the delivery's public id, the webhook id
(`event_id`), the endpoint's public id, the attempt number and the time, so a
product records the outcome without querying the tables. A transaction the
product wraps around the run that rolls back announces nothing.

An attempt that leaves a delivery exhausted (every attempt used, a
`Retry-After` above the cap, or 410 Gone) fires `WebhookDeliveryFailedEvent`
once, after the attempt is stored: the delivery's and the endpoint's public
ids, the event type, the reason, the attempt count and the time.
A body pruned while its delivery was still pending exhausts it
without an attempt and without the event.

**Every event of the package is dispatched synchronously** (the
`WebhookDeliveredEvent` after the commit), so no listener may throw: make it
`ShouldQueue` or catch inside. A listener that throws on a delivery event
is reported through the exception handler after the attempt is stored, and
the run carries on; on `WebhookSignedEvent` and `OutboundRequestBlockedEvent`
see above. Events carry public ids, never a secret or a body;
`WebhookRedeliveryRequestedEvent::$triggeredBy` is the asking user's public id
(or null), never the internal bigint left in the delivery columns.

An attempt records the status, duration, transport error kind,
`receiver_request_id` (128 characters at most) and allowlisted response headers
(each capped at 255 characters). Receiver bodies and excerpts are excluded from
the attempt record because they may contain receiver or customer data, and
relaying a raw response would turn a blind SSRF into a readable one.

### Redelivery

```php
$coordinator = app(WebhookDeliveryCoordinator::class);

$coordinator->redeliver($delivery, triggeredBy: auth()->id());
$coordinator->redeliverRange($endpoint, $from, $until, [WebhookDeliveryStatusEnum::Exhausted], auth()->id()); // "Redeliver failed since…"
```

The methods still take the user's internal id for the delivery and attempt
columns; the event publishes their public id instead. The package reads
`public_id` from `outbound.webhooks.users_table`, checking for the column once
per process. Laravel's default users table has no such column: the event's
`triggeredBy` is then null and `outbound:check` warns. Add the column, or bind
`UserPublicIdResolverContract` when a product keeps public ids somewhere else.

A redelivery is sent by the next `outbound:work-deliveries` run with the **same
`webhook-id`** (the delivery's event id), a fresh `webhook-timestamp` and fresh
signatures (Standard Webhooks "Webhook metadata" keeps the id across
retries). A consumer that already processed it deduplicates it. A
consumer that verifies with this package and fails after claiming the id
drops the redelivery as a duplicate until the claim expires;
unless it gives the claim back with `SeenWebhookIdStoreContract::release()`. The attempt records `trigger = manual|bulk` and `triggered_by`.

- A settled delivery (delivered, exhausted, refused, cancelled) gets exactly
  one more attempt: if it fails, it is exhausted again. A pending one is
  sent now and keeps its schedule.
- `redeliverRange()` takes the endpoint's deliveries created in
  [`$from`, `$until`) with the given statuses; deliveries whose body has been
  pruned are skipped. A large range does not starve other endpoints.
- Both refuse a disabled or deleted endpoint (enable it first) and a
  cancelled delivery: the product withdrew it, for good. A pruned body
  differs: `redeliver()` refuses its one delivery, while `redeliverRange()`
  skips pruned deliveries and schedules the rest, so one old delivery does not
  block a range. Both fire `WebhookRedeliveryRequestedEvent` (endpoint public
  id, count, trigger, asking user's public id) for a product's audit log.
- Asking twice before the worker runs sends the delivery once, for the latest
  request. A request made while the delivery is being sent is kept, even from
  the same user (each request is counted): that attempt is recorded as it
  went, then the delivery is sent again.
- A redelivery goes to the endpoint's **current** URL (through the SSRF guard)
  with the current signing secrets, whatever the subscriptions are now:
  allow it only to users who may edit the endpoint. Redelivering a pending
  delivery sends it now, before any `Retry-After` the receiver asked for.
- `exhausted_reason` is cleared when a redelivery is scheduled; `delivered_at`
  keeps the time of the last successful delivery until a new one replaces it.

### Body retention

The package schedules `outbound:prune-deliveries` daily, on one server and
without overlapping (fleet convention F9). Set `outbound.webhooks.schedule`
(`OUTBOUND_WEBHOOK_SCHEDULE`) to `false` to schedule it yourself.
`onOneServer()` needs a cache all scheduler hosts share (database, Redis,
Memcached or DynamoDB): with a node-local file cache, two hosts both run it,
which is harmless (each block is its own transaction) but doubles the work.
`--dry-run` reports what it would clear and delete and changes nothing.

A delivery's body is the exact payload every attempt signs, encrypted at rest
(versioned encrypted cast). It is kept until `payload_expires_at`: 30 days after
dispatch by default (`outbound.webhooks.payload_retention_days`, from 1 to
30, the boot fails outside; the fleet erasure standard caps it). A delivery
about a person named at dispatch (`subjectPublicId`) keeps it until its
longest possible retry plan ends, plus an hour, if that is later, capped at 30 days after dispatch. A delivery
without a named subject uses the configured retention. The plan counts each
retry at its delay plus the most jitter, or at the `Retry-After` cap when
honoured. Prune exhausts a pending delivery at body expiry (`payload_expired`).

`outbound:prune-deliveries` then clears the body and keeps `payload_hash` and
`payload_bytes`, so the delivery log still proves what was sent. It also
deletes settled deliveries created `outbound.webhooks.delivery_retention_days`
ago (90, at least the payload retention), with their attempts, once their
body has expired too; pending ones are kept. It works in blocks of 500, each in its own short transaction.

The prune never removes an endpoint. A soft-deleted one keeps its URL, headers
and signing secrets however long ago it was deleted, until you call
`purgeEndpoint()` (see "Deleting an endpoint" under [Webhook tables](#webhook-tables)).

- A body that has expired, pruned or not, cannot be redelivered.
- A pending delivery whose body expires (an endpoint disabled for weeks) is
  exhausted (`payload_expired`); one a worker is sending keeps its body until
  its lease ends.

### Erasure

```php
use Qiick\Outbound\Erasure\OutboundEraser;

$report = app(OutboundEraser::class)->erase(
    userId: (string) $user->id,
    userPublicId: $user->public_id,
    mode: OutboundEraser::DELETE, // or ANONYMISE: outbound does the same in both
    publicIds: $principalAndApiKeyPublicIds,
    identifiers: [$user->email, $user->name],
    dryRun: false,
);
```

`OutboundEraser` is the package's step of the qiick fleet erasure standard
([erasure standard](docs/agents/erasure.md)); a product calls it only through its erasure
orchestrator, after collecting the Art. 19 recipients (the endpoints of the
person's delivered deliveries). Endpoints and the delivery log are the
organisation's, so nothing is deleted. In one transaction it:

- cancels every pending delivery whose `subject_public_id` is the person's
  public id or one of `$publicIds` (compared in lower case, as `dispatch()`
  stores it), and drops the payload, its hash, metadata and the reference of every
  delivery about them, delivered ones included (the erasure report is the
  evidence that remains);
- clears metadata and receiver diagnostics (`response_headers` and `receiver_request_id`)
  on every attempt of those deliveries, whoever
  triggered it;
- nulls `created_by`, `next_attempt_triggered_by` and `triggered_by` where
  they point at the person (a non-numeric `$userId` matches none of them).

A worker that claimed a delivery before the cancel reads the row again after
DNS, right before the transport, and sends nothing when the delivery was
cancelled or its body expired (an expired body is never claimed either). An
attempt on the wire records the asker the claim stored in
`claimed_triggered_by`, which the eraser nulls too, so an unlinked asker is
never written back. Known limit: a cancel committed after that last read,
while the request is being written, does not stop it; a request on the wire
cannot be recalled, and its attempt is not recorded. A deadlock is
rethrown as `WebhookDeliveryConcurrencyException`, other database errors as
a `RuntimeException`, both without the query's bindings.

It returns an `ErasureReport` with counts only and, after the commit,
dispatches `Events\SubjectErasedEvent`; a dry run writes and dispatches
nothing. With `organisationId`, only that organisation's rows change: its
endpoints (`organisation_id`), the deliveries whose organisation snapshot is
it, and those deliveries' attempts; the export narrows the same way.

A delivery is attributable only if the product passed `subjectPublicId` to
`dispatch()`. A delivery queued without it keeps its encrypted payload for
the payload retention only (30 days at most, whatever its retry plan), then
only the hash: pass it for every event about a person.

Personal-data export uses `OutboundExporter`, the read-only counterpart of the
eraser:

```php
use Qiick\Outbound\Export\OutboundExporter;

$export = app(OutboundExporter::class)->export(
    userId: (string) $user->id,
    userPublicId: $user->public_id,
    publicIds: $principalAndApiKeyPublicIds,
    organisationId: $organisation?->public_id,
);
```

It mirrors the eraser's stores and selection and returns a JSON-encodable array
keyed by store with the conservative `basis: 'observed'` and `rows`. A mixed
store adds a scalar row-level `basis` (`provided` or `observed`) that overrides
the store floor: `webhook_endpoints` marks the endpoint reference `observed`
and person-configured headers and webhook secrets `provided`. A row about the
person as subject is exported in full. A record they only created or acted on
for somebody else is reference-only: `type`, `public_id`, `action` and `at`,
with no other person's data. Person-configured secrets appear only as presence
rows with `value: null` and `secret: true`; internal signing material and
receiver response headers, the receiver's request id (`receiver_request_id`)
and the pinned address are omitted, and no secret value is exported. The
export reads no cache and has no cleanup side effects. A product calls it from
its export orchestrator next to the eraser.

`export()` holds every row in memory, about 3 KB per delivery with a small
body. For a person with tens of thousands of deliveries, use `stream()`: it
takes the same arguments and returns the same stores, but each `rows` is a
generator that reads the database in blocks. Write each row out as it comes. A
failed read throws after earlier rows were handed out, so discard the partial
file.

```php
foreach (app(OutboundExporter::class)->stream((string) $user->id, $user->public_id) as $storeName => $store) {
    foreach ($store['rows'] as $row) {
        fwrite($file, json_encode(['store' => $storeName, 'basis' => $store['basis'], ...$row], JSON_THROW_ON_ERROR)."\n");
    }
}
```

### Retry schedule and delivery records

```php
use Qiick\Outbound\Retry\RetrySchedule;
use Qiick\Outbound\Retry\SystemRandomizer;

$delays = match (config('outbound.webhooks.retry_preset')) {
    'short' => RetrySchedule::shortDelays(),
    default => RetrySchedule::standardDelays(),
};
// Each delay is measured from the previous attempt, not from the first send.
$wait = RetrySchedule::withJitter(
    $delays[0],
    (int) config('outbound.webhooks.retry_jitter_seconds'),
    new SystemRandomizer,
);
```

Prefer `standard` delays (5s, 5m, 30m, 2h, 5h, 10h, 14h, 20h, 24h — about
**75.6 hours** end-to-end); each entry is the wait **from the previous attempt**.
Bound `short` (`[10, 30, 60]`) to a migration window. Jitter is capped
(configured and ±floor(delay/2)) so a positive delay is never immediate.
For package-owned delivery records, query the delivery's `attempts` relation
to read its `WebhookDeliveryAttempt` rows.

## Webhook tables

The package owns seven tables with fixed, standard names (the names are not
configurable):

| Table | One row per |
| --- | --- |
| `webhook_endpoints` | destination URL, with its policy overrides and failure streak |
| `webhook_endpoint_secrets` | signing secret (up to 4 during a rotation), encrypted at rest |
| `webhook_subscriptions` | endpoint and event type (`*` for every type) |
| `webhook_deliveries` | endpoint and event, with the retry state and the encrypted body |
| `webhook_delivery_attempts` | HTTP attempt, append-only |
| `webhook_encryption_conversions` | encryption format this database has finished converting to |
| `webhook_worker_time` | organisation, scope value or endpoint, with the delivery worker's time account |

They are mandatory, so the service provider loads the migrations itself:
`php artisan migrate` creates them. A product that wants the files in its own
`database/migrations` publishes them and turns loading off:

```bash
php artisan vendor:publish --tag=outbound-migrations
OUTBOUND_MIGRATIONS_LOAD=false
```

> **Do both or neither.** Publishing with loading still on registers each
> table twice: `migrate` then fails on the second `create` with "table already
> exists". Set `OUTBOUND_MIGRATIONS_LOAD=false` in every environment (and in
> `.env.example`) in the same change that commits the published files.

Eloquent models live in `Qiick\Outbound\Models` (`WebhookEndpoint`,
`WebhookEndpointSecret`, `WebhookSubscription`, `WebhookDelivery`,
`WebhookDeliveryAttempt`). Each has a UUID v7 `public_id`, which is its route
key and the only id that leaves the database; the bigint `id`, foreign keys,
`secret`, `payload` and the endpoint's custom `headers` (often a token) are
hidden from arrays and JSON. Those three are encrypted in a versioned
envelope (see "Encryption at rest and key rotation" below). `payload_hash`
(`sha256:<hex>`, the unkeyed digest of the body, to deduplicate and verify
with `WebhookDelivery::payloadMatches()`) is hidden too. A failed `WebhookDelivery::save()`
throws `WebhookDeliveryStorageException` (`DuplicateWebhookDeliveryException`
for a unique key) with only the SQLSTATE, and a deadlock or serialization
failure throws `WebhookDeliveryConcurrencyException` (a `DeadlockException`,
so `DB::transaction(..., attempts: n)` still retries it), never Laravel's
exception with its bindings. Query recorders (Telescope, Debugbar, Flare with
query bindings, `DB::listen` loggers) still see the hash of every write: a
short, guessable body can be found from it. `created_by` and `triggered_by` reference
`outbound.webhooks.users_table` (`users`) with null-on-delete, as `foreignId`
columns: the users table must have an unsigned **bigint** `id` (Laravel's
default). A product with UUID or ULID user ids sets
`OUTBOUND_WEBHOOK_USERS_TABLE` empty: the columns stay, nullable and without
a foreign key, and the product leaves them null.

**Organisation.** `webhook_endpoints.organisation_id` is the fleet's standard
tenant column: a lowercase UUID, null for an instance-level endpoint, with no
foreign key (the product owns its organisations table). Set it in product code
(`$endpoint->forceFill(['organisation_id' => $organisation->public_id])`); it is
never mass-assignable. `dispatch(..., organisationId: $organisation->public_id)`
reaches only that organisation's endpoints, and a dispatch without one reaches
only instance-level endpoints, so an event never fans out across organisations.
Each delivery stores the endpoint's organisation as a snapshot in
`webhook_deliveries.organisation_id`, so it stays in its organisation when the
endpoint moves or is deleted; erasure and export by organisation read it
(decision `docs/decisions/2026-12-01-organisation-id.md`).

**Scope column.** For a scope of its own inside an organisation (a project), a
product adds its own foreign key to `webhook_endpoints` with its own
migration, indexed with `is_active`, and names it in
`outbound.webhooks.scope_column`:

```php
Schema::table('webhook_endpoints', function (Blueprint $table): void {
    $table->foreignId('project_id')->nullable()->after('public_id')->constrained()->restrictOnDelete();
    $table->index(['project_id', 'is_active']);
});
// .env: OUTBOUND_WEBHOOK_SCOPE_COLUMN=project_id
```

`dispatch(scope: ...)` takes the value this column stores: the integer key for
the `foreignId` above, the public id for a `foreignUuid`. A numeric column
with a scope that is not an integer throws `InvalidArgumentException` on every
database, because MySQL and MariaDB would compare only the leading digits of
the text and reach another project's endpoints. `outbound:check` says when the
column is numeric. In a text column, MySQL and MariaDB ignore case with their
default collations: use a binary collation if two of your scopes can differ by
case alone.

Keep `restrictOnDelete()`. An endpoint's secrets and deliveries block its
deletion, so `cascadeOnDelete()` would fail as soon as one exists.
`nullOnDelete()` would turn a project's endpoints into instance-level ones.

The scope column is never mass-assignable, since it decides the tenant: set
it in the product's own code (`$endpoint->forceFill(['project_id' => $project->id])`),
never from request input. Null (the default) means one instance-wide scope. A product may add other
columns the same way; the package reads only the scope column.

**Deleting an endpoint.** `$endpoint->delete()` is a soft delete: it stops the
deliveries and keeps the history, the URL, the encrypted headers and the
signing secrets, with no end date. To remove all of it, call
`app(WebhookDeliveryCoordinator::class)->purgeEndpoint($endpoint)`. It deletes
the endpoint with its deliveries, attempts, secrets and subscriptions, and
cannot be undone. `$endpoint->forceDelete()` fails while a secret or a delivery
exists.

Before you delete a parent that endpoints reference through a column of your
own, purge its endpoints, soft-deleted ones included:

```php
WebhookEndpoint::withTrashed()->where('project_id', $project->id)
    ->eachById(fn (WebhookEndpoint $endpoint) => $coordinator->purgeEndpoint($endpoint));
$project->delete();
```

The tables have no generic `schema_version` column: `payload_version` on
endpoints and deliveries, and `scheme` on secrets, are the version fields, and
no consumer reads a generic row-format value. Every date column is `dateTime`
(including `created_at`, `updated_at` and `deleted_at`), written in UTC;
`created_at` and `updated_at` are explicit non-null columns with no database
default, `deleted_at` stays nullable for soft deletes, and `attempted_at`
keeps milliseconds.

### Encryption at rest and key rotation

Every stored secret names its own format, so a key rotation or an algorithm
change needs no table migration and old rows keep reading during the move:

| Column | Stored as |
| --- | --- |
| `webhook_endpoint_secrets.secret`, `webhook_endpoints.headers`, `webhook_deliveries.payload` | `v2:<cipher>:<key id>:<Laravel payload>` |
| `webhook_deliveries.payload_hash` | `sha256:<hex>` (`VARCHAR(160)`) |

`v2` is the envelope version, `<cipher>` the `app.cipher` the row was written
with, and `<key id>` a 16-hex one-way fingerprint of the `APP_KEY` that wrote
it. Reads pick the key from `APP_KEY` and `APP_PREVIOUS_KEYS` by that id and
the cipher from the row, so both a key rotation and an `app.cipher` change
leave old rows readable. The payload is encrypted under a key derived from that
`APP_KEY` with HKDF for the table, the column, the row's `public_id` and, in
`webhook_endpoint_secrets` and `webhook_deliveries`, its `endpoint_id`. Load
these columns whenever you select an encrypted one, and write encrypted columns
through the models: a ciphertext copied to a row with another `public_id` or
endpoint does not decrypt there.

The `v1` envelope of `1.0.0-rc.1` to `rc.5` and the bare Laravel payload before
it are not tied to a row. They are refused (`DecryptException`) unless
`outbound.encryption.should_accept_legacy` is on, which is meant only for the
[upgrade](UPGRADING.md#encrypted-columns). The first `outbound:reencrypt` that
leaves no such row and passes `outbound:check` records that in
`webhook_encryption_conversions`, in the same transaction. From then on they are
refused whatever the switch says. A new database is recorded as complete by the
migration. `outbound:check` fails while such rows are stored and refused, and
also when the switch is still on with no such row left. In between, while the
upgrade runs, it warns.

A bare 64-hex `payload_hash` is a SHA-256. An unknown
envelope version, cipher or digest algorithm, or a key id that no configured
key matches, fails closed (`DecryptException` / `UnexpectedValueException`).

**Rotating `APP_KEY`:**

1. Move the old key into `APP_PREVIOUS_KEYS` and set the new `APP_KEY`;
   deploy. New writes use the new key, old rows still read.
2. `php artisan outbound:reencrypt --dry-run` counts the rows still under an
   old key or cipher; `php artisan outbound:reencrypt`
   rewrites them (only a row still holding the value it read, so a concurrent
   write is never overwritten). It decrypts every row, current ones included,
   and exits `1` and names the table and column, never a value, when a row
   cannot be decrypted, is in a refused legacy format, holds a body that does
   not match its `payload_hash`, or holds a legacy value that is no valid
   secret or header map. A delivery whose body no longer decrypts
   is refused and reported to the exception handler, never sent.
3. Once a second dry run reports `0` everywhere, drop the old key from
   `APP_PREVIOUS_KEYS`. A database backup taken before step 2 still needs the
   old key to be restored: keep it with the backup.

**Changing `app.cipher`:** change the cipher (with a key of the length it needs)
and run `outbound:reencrypt`. When the key changes too, keep the old key in
`APP_PREVIOUS_KEYS` if it has the length the new cipher needs; for a change of
key size (AES-256 to AES-128 or back), Laravel refuses it there, so put it in
`OUTBOUND_PREVIOUS_KEYS` (comma-separated, `base64:` as in `APP_KEY`) instead,
which only this package reads, until `outbound:reencrypt` reports no stale
rows.

**A new envelope or digest version** is added as a reader first, released,
and only then made the writer, so a rollback still reads every row. The
replay claims of `CacheSeenWebhookIdStore` (`outbound:whid:v1:` + SHA-256 of
scope and webhook id) are a cache with no key to rotate: a new key format must
claim under both namespaces for one signature tolerance window, or wait that
long after draining receivers, so a webhook id claimed under the old key can
never be claimed again under the new one.

Reset the webhook tables when moving a disposable beta database to the RC
schema. See [UPGRADING.md](UPGRADING.md) for the reset, organisation attribution
and the steps for products that publish migrations. The migrations freeze at the
first release candidate.

## Configuration

| Config key | Env | Default |
| --- | --- | --- |
| `outbound.migrations.load` | `OUTBOUND_MIGRATIONS_LOAD` | `true` |
| `outbound.encryption.previous_keys` | `OUTBOUND_PREVIOUS_KEYS` | `null` |
| `outbound.encryption.should_accept_legacy` | `OUTBOUND_ACCEPT_LEGACY_ENCRYPTION` | `false` (upgrade only) |
| `outbound.ssrf.allow_private_hosts` | `OUTBOUND_ALLOW_PRIVATE_HOSTS` | `false` |
| `outbound.ssrf.https_only` | `OUTBOUND_HTTPS_ONLY` | `true` |
| `outbound.http.timeout_seconds` | `OUTBOUND_TIMEOUT_SECONDS` | `5` |
| `outbound.http.connect_timeout_seconds` | `OUTBOUND_CONNECT_TIMEOUT_SECONDS` | `3` |
| `outbound.http.max_timeout_seconds` | `OUTBOUND_MAX_TIMEOUT_SECONDS` | `60` |
| `outbound.http.max_connect_timeout_seconds` | `OUTBOUND_MAX_CONNECT_TIMEOUT_SECONDS` | `30` |
| `outbound.http.total_deadline_seconds` | `OUTBOUND_TOTAL_DEADLINE_SECONDS` | `30` |
| `outbound.http.max_response_bytes` | `OUTBOUND_MAX_RESPONSE_BYTES` | `1048576` |
| `outbound.http.egress_proxy` | `OUTBOUND_EGRESS_PROXY` | `null` |
| `outbound.webhooks.replay_tolerance_seconds` | `OUTBOUND_WEBHOOK_TOLERANCE_SECONDS` | `300` (1–3600 seconds) |
| `outbound.webhooks.max_payload_bytes` | `OUTBOUND_WEBHOOK_MAX_PAYLOAD_BYTES` | `1048576` |
| `outbound.webhooks.max_signatures` | `OUTBOUND_WEBHOOK_MAX_SIGNATURES` | `8` |
| `outbound.webhooks.max_secrets` | `OUTBOUND_WEBHOOK_MAX_SECRETS` | `4` |
| `outbound.webhooks.secret_rotation_grace_seconds` | `OUTBOUND_WEBHOOK_SECRET_ROTATION_GRACE_SECONDS` | `86400` |
| `outbound.webhooks.retry_preset` | — | `standard` |
| `outbound.webhooks.retry_jitter_seconds` | — | `30` |
| `outbound.webhooks.timeout_seconds` | — | `15` |
| `outbound.webhooks.retry_after_cap_seconds` | `OUTBOUND_WEBHOOK_RETRY_AFTER_CAP_SECONDS` | `86400` |
| `outbound.webhooks.default_max_concurrency` | — | `2` |
| `outbound.webhooks.max_attempts` | `OUTBOUND_WEBHOOK_MAX_ATTEMPTS` | `10` (1–255) |
| `outbound.webhooks.max_concurrency` | `OUTBOUND_WEBHOOK_MAX_CONCURRENCY` | `10` (1–65535) |
| `outbound.webhooks.payload_retention_days` | `OUTBOUND_WEBHOOK_PAYLOAD_RETENTION_DAYS` | `30` |
| `outbound.webhooks.delivery_retention_days` | `OUTBOUND_WEBHOOK_DELIVERY_RETENTION_DAYS` | `90` |
| `outbound.webhooks.schedule` | `OUTBOUND_WEBHOOK_SCHEDULE` | `true` |
| `outbound.webhooks.auto_disable.endpoint_url` | `OUTBOUND_WEBHOOK_AUTO_DISABLE_ENDPOINT_URL` | `null` |
| `outbound.webhooks.scope_column` | `OUTBOUND_WEBHOOK_SCOPE_COLUMN` | `null` |
| `outbound.webhooks.users_table` | `OUTBOUND_WEBHOOK_USERS_TABLE` | `users` |

See the [environment standard](docs/public-api.md#environment-standard-and-deployment-exceptions)
for the permitted deployment trust exceptions.

## Documentation

- [Public API](./docs/public-api.md)
- [Security checklist](./docs/security-checklist.md)
- [Cryptography inventory](./docs/cryptography.md)
- [Dependency register](./docs/dependencies.md)
- [Upgrade guide](./UPGRADING.md)

## Development

```bash
composer update
composer test      # Pest
composer lint      # Pint
composer analyse   # PHPStan level max
```

Mutation (CI): `bash scripts/mutate-per-class.sh` — every listed class must
score ≥95% without `--covered-only`, and `src/` has no `@pest-mutate-ignore`.
A constant's line has no coverage, so values mutation testing must check live
in methods.

The suite runs on in-memory SQLite by default; CI also runs it on PostgreSQL,
MySQL and MariaDB. Point it at a server with the usual `DB_*` variables
(`DB_CONNECTION=pgsql DB_DATABASE=laravel_outbound vendor/bin/pest`).

Tests are deterministic: no live network. DNS and HTTP use injectable fakes;
clock and randomizer are fixed in tests.

## Licence

MIT. See [LICENSE](LICENSE).

## Security

See [SECURITY.md](SECURITY.md). Use GitHub private vulnerability reporting; do
not open a public issue for security findings.
