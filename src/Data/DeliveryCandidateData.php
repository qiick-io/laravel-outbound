<?php

declare(strict_types=1);

namespace Qiick\Outbound\Data;

/** A due delivery and its scheduling keys, captured before the worker takes its lease. @internal */
final readonly class DeliveryCandidateData
{
    public function __construct(
        public int $deliveryId,
        public int $endpointId,
        /** The unit the worker meters time by: organisation, scope value or endpoint. */
        public string $fairnessKey,
        public int $nextAttemptAt,
    ) {}
}
