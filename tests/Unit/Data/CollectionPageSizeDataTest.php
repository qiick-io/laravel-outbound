<?php

declare(strict_types=1);

use Qiick\Outbound\Data\CollectionPageSizeData;

it('defaults the internal collection page to 500 rows', function (): void {
    expect((new CollectionPageSizeData)->rows)->toBe(500)
        ->and(app(CollectionPageSizeData::class)->rows)->toBe(500);
});
