### Added

- **Delete an endpoint for good.** `WebhookDeliveryCoordinator::purgeEndpoint()` removes an endpoint with its deliveries, attempts, secrets and subscriptions. Until now a soft-deleted endpoint kept its URL, headers and secrets, and `forceDelete()` failed on their foreign keys. Call it before you delete a project or organisation that owns endpoints.
