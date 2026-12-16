## Qiick Laravel Outbound

SSRF-guarded outbound HTTP and signed webhook delivery with durable retries. Install with `composer require 'qiick/laravel-outbound:^1.0.0-rc.1@RC'`, publish `outbound-config`, migrate, and run `php artisan outbound:check`.

- Send to untrusted destinations through `Qiick\Outbound\Http\PinnedHttpClient`. Preserve DNS pinning and disable redirects for webhook deliveries.
- Keep HTTPS required and private hosts denied. A private webhook needs both the deployment and endpoint opt-ins. Never grant them from request input.
- Dispatch through `Qiick\Outbound\Delivery\WebhookDeliveryCoordinator` and let the delivery worker sign the stored body for each attempt.
- Pass the authorised organisation UUID where applicable. Keep signing secrets and sensitive payload data out of logs and user-facing delivery history.
