<?php

declare(strict_types=1);

namespace Qiick\Outbound\Data;

/** A due delivery and its scheduling keys, captured before the worker takes its lease. @internal */
final readonly class DeliveryCandidateData
{
    public function __construct(
        public int $deliveryId,
        public int $endpointId,
        /** The unit the worker meters time by: organisation, scope value, creator or `unowned`. */
        public string $fairnessKey,
        public int $nextAttemptAt,
        /** Whether the endpoint is in the slow lane (a recent strike, or no success yet). */
        public bool $isSlow,
    ) {}
}
