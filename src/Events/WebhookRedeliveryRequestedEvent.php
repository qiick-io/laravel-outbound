<?php

declare(strict_types=1);

namespace Qiick\Outbound\Events;

use Carbon\CarbonImmutable;
use Qiick\Outbound\Enums\WebhookAttemptTriggerEnum;
use Qiick\Outbound\Enums\WebhookDeliveryStatusEnum;

/**
 * A user asked for deliveries to be sent again: one (`manual`) or a range
 * (`bulk`). Fired once per request, after the deliveries are scheduled, with
 * public values only, so no payload, secret or internal user id reaches a
 * listener, enough for a product's audit log to rebuild the request: the
 * delivery for `manual`, the range and statuses for `bulk`.
 *
 * @api
 */
final readonly class WebhookRedeliveryRequestedEvent
{
    /**
     * @param  string|null  $triggeredBy  the public id of the user who asked
     * @param  string|null  $deliveryPublicId  the delivery, for `manual`
     * @param  CarbonImmutable|null  $from  the range's start, for `bulk`
     * @param  CarbonImmutable|null  $until  the range's end (excluded), for `bulk`
     * @param  list<WebhookDeliveryStatusEnum>  $statuses  the statuses asked for, for `bulk`
     */
    public function __construct(
        public string $endpointPublicId,
        public int $deliveryCount,
        public WebhookAttemptTriggerEnum $trigger,
        public ?string $triggeredBy,
        public ?string $deliveryPublicId = null,
        public ?CarbonImmutable $from = null,
        public ?CarbonImmutable $until = null,
        public array $statuses = [],
    ) {}
}
