---
name: qiick-outbound-dispatch-webhook
description: Dispatch a signed outbound webhook with Qiick Laravel Outbound.
---

# Dispatch a signed outbound webhook

1. Use the product's authorised endpoint management flow to subscribe the intended endpoint to the event type. Keep HTTPS and private-network protections enabled.
2. Build a `\Qiick\Outbound\Webhooks\WebhookMessage` with a stable event ID, event type, immutable timestamp and payload. Reuse that ID if product code retries the same dispatch.
3. Resolve `\Qiick\Outbound\Delivery\WebhookDeliveryCoordinator` and call `dispatch($message, scope: $scope, organisationId: $organisationUuid)`. Supply the product's scope and organisation only where applicable (the scope is exactly the value the scope column stores, so an integer key for an integer column), plus `subjectPublicId` when the event is about a person.
4. Run the documented `outbound:work-deliveries` schedule. Verify an event creates one pending row for each eligible endpoint and duplicate dispatch creates none. With fake network dependencies, check that an unapproved destination is refused and a signed attempt uses the stored body.
