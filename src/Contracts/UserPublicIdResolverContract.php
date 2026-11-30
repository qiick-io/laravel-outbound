<?php

declare(strict_types=1);

namespace Qiick\Outbound\Contracts;

/**
 * Resolves the public id of the user who asked for a redelivery.
 *
 * The delivery keeps the internal user key, but events must never publish it.
 * A product binds its own resolver when its users live outside the default
 * users table or carry their public id under another name; the package's
 * default reads `outbound.webhooks.users_table`.
 *
 * @api
 */
interface UserPublicIdResolverContract
{
    /**
     * The user's public UUID, or null when the product has no public id for
     * them. Never an internal id.
     */
    public function publicId(int $userId): ?string;
}
