<?php

declare(strict_types=1);

namespace Qiick\Outbound\Data;

/**
 * Internal page size for collection reads that can grow with user data.
 *
 * Tests bind a small size so every paged query, including inner ones, crosses
 * a page boundary. Production keeps the default. This is not public config.
 *
 * @internal
 */
final readonly class CollectionPageSizeData
{
    public function __construct(public int $rows = 500) {}
}
