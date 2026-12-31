### Fixed

- **Webhook delivery fairness.** A timed-out endpoint is paused with backoff (30 s, doubling to 32 min) instead of being tried again every run. Endpoints with a recent slow attempt, or no success yet, go to a slow lane that is paced behind healthy work. Worker time accounts now add up across parallel workers instead of overwriting each other. Endpoints without an organisation, scope value or creator share one fairness unit. The worker reads the due deliveries of a unit's further endpoints in one query.

### Added

- **`outbound:work-deliveries --skip-slow`.** A worker that never sends to slow-lane endpoints, for a second schedule entry beside the main worker.

### Upgrade notes

- Run `php artisan migrate` before restarting the delivery workers: a new migration adds `webhook_endpoints.slow_strikes` and `webhook_endpoints.paused_until`. See [UPGRADING.md](UPGRADING.md#unreleased).
