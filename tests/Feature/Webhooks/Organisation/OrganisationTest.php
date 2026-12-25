<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;
use Qiick\Outbound\Erasure\OutboundEraser;
use Qiick\Outbound\Export\OutboundExporter;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Webhooks\WebhookMessage;

/*
 * The fleet's standard tenant column
 * (docs/decisions/2026-12-01-organisation-id.md): endpoints carry organisation_id, dispatch never crosses organisations,
 * a delivery keeps its organisation as a snapshot, and erasure and export
 * narrow to one organisation.
 */

const OUTBOUND_ORGANISATION = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';

const OUTBOUND_OTHER_ORGANISATION = 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff';

function organisationEndpoint(?string $organisationId, ?int $createdBy = null): WebhookEndpoint
{
    $endpoint = (new WebhookEndpoint)->forceFill([
        'url' => 'https://hooks.example.com/'.($organisationId ?? 'instance'),
        'organisation_id' => $organisationId,
        'created_by' => $createdBy,
    ]);
    $endpoint->save();
    $endpoint->subscriptions()->create(['event_type' => 'person.updated']);

    return $endpoint;
}

function dispatchToOrganisation(string $messageId, ?string $organisationId, ?string $subjectPublicId = null): void
{
    app(WebhookDeliveryCoordinator::class)->dispatch(
        new WebhookMessage($messageId, 'person.updated', new DateTimeImmutable, ['email' => 'person@example.com']),
        subjectPublicId: $subjectPublicId,
        organisationId: $organisationId,
    );
}

it('stores the organisation lowercase and refuses one that is not a UUID', function (): void {
    $endpoint = organisationEndpoint(strtoupper(OUTBOUND_ORGANISATION));

    expect($endpoint->refresh()->organisation_id)->toBe(OUTBOUND_ORGANISATION)
        ->and(fn () => $endpoint->forceFill(['organisation_id' => 'project-7']))
        ->toThrow(InvalidArgumentException::class, 'A webhook endpoint organisation must be a UUID.')
        ->and($endpoint->isFillable('organisation_id'))->toBeFalse();
});

it('delivers only to the endpoints of the organisation, and null only to instance-level ones', function (): void {
    $organisationEndpoint = organisationEndpoint(OUTBOUND_ORGANISATION);
    $otherEndpoint = organisationEndpoint(OUTBOUND_OTHER_ORGANISATION);
    $instanceEndpoint = organisationEndpoint(null);

    dispatchToOrganisation('msg_org', strtoupper(OUTBOUND_ORGANISATION));
    dispatchToOrganisation('msg_instance', null);

    expect(WebhookDelivery::query()->where('event_id', 'msg_org')->pluck('endpoint_id')->all())->toBe([$organisationEndpoint->id])
        ->and(WebhookDelivery::query()->where('event_id', 'msg_instance')->pluck('endpoint_id')->all())->toBe([$instanceEndpoint->id])
        ->and(WebhookDelivery::query()->where('endpoint_id', $otherEndpoint->id)->count())->toBe(0)
        ->and(fn () => dispatchToOrganisation('msg_invalid', 'project-7'))->toThrow(InvalidArgumentException::class, 'The organisation id must be a UUID.');
});

it('keeps the delivery in its organisation when the endpoint moves', function (): void {
    $endpoint = organisationEndpoint(OUTBOUND_ORGANISATION);
    dispatchToOrganisation('msg_1', OUTBOUND_ORGANISATION);

    $endpoint->forceFill(['organisation_id' => OUTBOUND_OTHER_ORGANISATION])->save();

    expect(WebhookDelivery::query()->sole()->organisation_id)->toBe(OUTBOUND_ORGANISATION);
});

it('erases and exports only the rows of the organisation it is given', function (): void {
    $userId = (int) DB::table('users')->insertGetId(['name' => 'Person', 'email' => 'person-'.Str::random(8).'@example.com', 'password' => 'x']);
    $userPublicId = (string) Str::uuid();
    $erasedEndpoint = organisationEndpoint(OUTBOUND_ORGANISATION, $userId);
    $keptEndpoint = organisationEndpoint(OUTBOUND_OTHER_ORGANISATION, $userId);
    dispatchToOrganisation('msg_erased', OUTBOUND_ORGANISATION, $userPublicId);
    dispatchToOrganisation('msg_kept', OUTBOUND_OTHER_ORGANISATION, $userPublicId);

    foreach (WebhookDelivery::query()->get() as $delivery) {
        $delivery->attempts()->make()->forceFill([
            'attempt' => 1, 'trigger' => 'manual', 'triggered_by' => $userId, 'status' => 'failed',
            'webhook_timestamp' => time(), 'signature_schemes' => 'v1', 'attempted_at' => now(),
        ])->save();
    }

    $export = app(OutboundExporter::class)->export((string) $userId, $userPublicId, organisationId: strtoupper(OUTBOUND_ORGANISATION));
    $report = app(OutboundEraser::class)->erase((string) $userId, $userPublicId, OutboundEraser::ANONYMISE, organisationId: strtoupper(OUTBOUND_ORGANISATION));

    $erasedDelivery = WebhookDelivery::query()->where('event_id', 'msg_erased')->sole();
    $keptDelivery = WebhookDelivery::query()->where('event_id', 'msg_kept')->sole();

    expect(array_column($export['webhook_endpoints']['rows'], 'public_id'))->toContain($erasedEndpoint->public_id)->not->toContain($keptEndpoint->public_id)
        ->and($export['webhook_deliveries']['rows'])->toHaveCount(1)
        ->and($export['webhook_delivery_attempts']['rows'])->toHaveCount(1)
        ->and($report->stores['webhook_endpoints']['anonymised'])->toBe(1)
        ->and($report->stores['webhook_deliveries']['anonymised'])->toBe(1)
        ->and($report->stores['webhook_delivery_attempts']['anonymised'])->toBe(1)
        ->and($erasedEndpoint->refresh()->created_by)->toBeNull()
        ->and($keptEndpoint->refresh()->created_by)->toBe($userId)
        ->and($erasedDelivery->payload)->toBeNull()
        ->and($keptDelivery->payload)->not->toBeNull()
        ->and($erasedDelivery->attempts()->sole()->triggered_by)->toBeNull()
        ->and($keptDelivery->attempts()->sole()->triggered_by)->toBe($userId);
});
