<?php

declare(strict_types=1);

namespace Qiick\Outbound\Delivery;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Qiick\Outbound\Contracts\UserPublicIdResolverContract;

/**
 * Reads `public_id` from the users table named by the package config.
 *
 * The schema check costs a round trip on each engine, so the result is kept
 * for the life of the singleton: a process never asks twice whether a table
 * has a public id. A different configured table is checked once on its own.
 *
 * @internal
 */
final class DatabaseUserPublicIdResolver implements UserPublicIdResolverContract
{
    /** @var array<string, bool> table name => whether it has a public_id column */
    private array $publicIdColumns = [];

    public function __construct(
        private readonly ConfigRepository $config,
        private readonly ConnectionResolverInterface $connections,
    ) {}

    public function publicId(int $userId): ?string
    {
        $usersTable = $this->config->get('outbound.webhooks.users_table');
        $usersTable = is_string($usersTable) && $usersTable !== '' ? $usersTable : 'users';

        $connection = $this->connections->connection();

        if (! $connection instanceof Connection) {
            return null;
        }

        if (! array_key_exists($usersTable, $this->publicIdColumns)) {
            $this->publicIdColumns[$usersTable] = $connection->getSchemaBuilder()
                ->hasColumn($usersTable, 'public_id');
        }

        if ($this->publicIdColumns[$usersTable] !== true) {
            return null;
        }

        $publicId = $connection->table($usersTable)
            ->where('id', $userId)
            ->value('public_id');

        return is_string($publicId) ? $publicId : null;
    }
}
