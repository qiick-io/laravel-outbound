<?php

declare(strict_types=1);

namespace Qiick\Outbound\Listeners;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Notifications\Dispatcher as NotificationDispatcher;
use Qiick\Outbound\Contracts\WebhookEndpointNoticeRecipientsContract;
use Qiick\Outbound\Enums\WebhookEndpointDisabledReasonEnum;
use Qiick\Outbound\Events\WebhookEndpointDisabledEvent;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Notifications\WebhookEndpointDisabledNotification;

/**
 * Emails the endpoint's notice recipients when the package disabled it:
 * the user who created it, or whoever the product's
 * {@see WebhookEndpointNoticeRecipientsContract} names.
 *
 * Only automatic disables (410 Gone, the failure streak): a manual disable
 * was someone's own decision. Nothing is sent without recipients. A product can listen
 * to {@see WebhookEndpointDisabledEvent} for its own channels.
 *
 * @internal
 */
final class NotifyWebhookEndpointOwnerListener
{
    public function __construct(
        private readonly ConfigRepository $config,
        private readonly WebhookEndpointNoticeRecipientsContract $recipients,
        private readonly NotificationDispatcher $notifications,
    ) {}

    public function handle(WebhookEndpointDisabledEvent $event): void
    {
        if ($event->reason === WebhookEndpointDisabledReasonEnum::Manual) {
            return;
        }

        $endpoint = WebhookEndpoint::withTrashed()->where('public_id', $event->endpointPublicId)->first();

        if ($endpoint === null) {
            return;
        }

        $recipients = [...$this->recipients->recipientsFor($endpoint)];

        if ($recipients === []) {
            return;
        }

        $endpointPageUrl = $this->config->get('outbound.webhooks.auto_disable.endpoint_url');

        $this->notifications->send($recipients, new WebhookEndpointDisabledNotification(
            $endpoint->public_id,
            $endpoint->displayHost(),
            $event->reason,
            $event->disabledAt,
            is_string($endpointPageUrl) && $endpointPageUrl !== '' ? str_replace('{endpoint}', rawurlencode($endpoint->public_id), $endpointPageUrl) : null,
        ));
    }
}
