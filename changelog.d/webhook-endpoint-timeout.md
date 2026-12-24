### Fixed

- **Webhook endpoint timeout.** `WebhookEndpoint` refuses a `timeout_seconds` below 1 with an `InvalidArgumentException`. Before, the value was stored and every send to the endpoint was refused. An endpoint that already stores such a value now uses `outbound.webhooks.timeout_seconds`.
