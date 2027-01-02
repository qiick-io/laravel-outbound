<?php

declare(strict_types=1);

namespace Qiick\Outbound\Data;

use InvalidArgumentException;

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
    /**
     * @param  positive-int  $rows
     */
    public function __construct(public int $rows = 500)
    {
        if ($rows < 1) {
            throw new InvalidArgumentException('Collection page size must be at least one row.');
        }
    }
}
