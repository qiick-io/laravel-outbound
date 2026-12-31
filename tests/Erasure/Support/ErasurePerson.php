<?php

declare(strict_types=1);

namespace Qiick\Standards\Erasure\Support;

use Illuminate\Support\Str;

/**
 * One data subject seeded by a package's erasure fixture.
 *
 * Every value is fresh and distinctive, so the suite can search the package's
 * stores for it after an erasure without false positives (a short user id is
 * only compared for equality, never as a substring).
 *
 * The eraser receives only the search keys of the fleet erasure contract
 * (knowledge/decisions/2026-12-26-fleet-erasure-contract): the verified email
 * and the recorded IP address as `identifiers`, the UUIDs as public ids. The
 * username and display name are seeded into the person's rows, which the
 * eraser finds by their stored links, but are never passed to it.
 */
final readonly class ErasurePerson
{
    /**
     * @param  list<string>  $publicIds  principal ids and API key public ids
     * @param  list<string>  $identifiers  seeded identity values: verified email, username and display name; only the email is a search key (see searchKeys())
     * @param  list<string>  $otherPersonalValues  further seeded personal values: recorded IP address, user agent
     * @param  ?string  $verifiedEmail  the verified email when it differs from the seeded one (see withUnverifiedEmailSeeded())
     */
    public function __construct(
        public string $userId,
        public string $userPublicId,
        public array $publicIds,
        public array $identifiers,
        public array $otherPersonalValues,
        public ?string $verifiedEmail = null,
    ) {}

    /**
     * A person with fresh UUIDs and identifiers for the given user key. The
     * fixture creates the user row itself when its package needs one.
     */
    public static function fresh(string $userId, int $principalCount = 1, int $apiKeyCount = 1): self
    {
        $marker = Str::lower(Str::random(10));
        $publicIds = [];

        for ($index = 0; $index < $principalCount + $apiKeyCount; $index++) {
            $publicIds[] = (string) Str::uuid();
        }

        return new self(
            userId: $userId,
            userPublicId: (string) Str::uuid(),
            publicIds: $publicIds,
            identifiers: ["erasure-{$marker}@example.test", "erasure_{$marker}", "Erasure Subject {$marker}"],
            otherPersonalValues: ['203.0.113.'.random_int(10, 250), "ErasureProbe/{$marker}"],
        );
    }

    /**
     * The same person, whose rows hold an unverified address (a pending email
     * change) instead of the verified one. The verified address stays the
     * search key, and is seeded nowhere.
     */
    public function withUnverifiedEmailSeeded(): self
    {
        [$verifiedEmail, $username, $displayName] = $this->identifiers;
        $unverifiedEmail = Str::replaceFirst('@', '.unverified@', $verifiedEmail);

        return new self($this->userId, $this->userPublicId, $this->publicIds, [$unverifiedEmail, $username, $displayName], $this->otherPersonalValues, $verifiedEmail);
    }

    /**
     * A colleague whose rows hold the given person's seeded email, username
     * and display name: values the contract never uses as search keys when
     * that email is unverified, so the colleague's rows must survive the
     * person's erasure unchanged.
     */
    public function colleagueSharingNamesWith(self $person): self
    {
        return new self($this->userId, $this->userPublicId, $this->publicIds, $person->identifiers, $this->otherPersonalValues);
    }

    /**
     * What the eraser receives as `identifiers`: the verified email and the
     * recorded IP address, never a name, username or unverified email.
     *
     * @return list<string>
     */
    public function searchKeys(): array
    {
        return [$this->verifiedEmail ?? $this->identifiers[0], $this->otherPersonalValues[0]];
    }

    /**
     * The values an eraser may search for: the public UUIDs and the search
     * keys. Outside the person's personal columns, free text may keep a name,
     * so only these count there, matched as whole tokens.
     *
     * @return list<string>
     */
    public function searchMarkers(): array
    {
        return [$this->userPublicId, ...$this->publicIds, ...$this->searchKeys()];
    }

    /**
     * The values that identify this person and must leave every personal column.
     *
     * @return list<string>
     */
    public function searchableValues(): array
    {
        return [$this->userPublicId, ...$this->publicIds, ...$this->identifiers, ...$this->otherPersonalValues];
    }

    /**
     * The named arguments of `<Package>Eraser::erase()` for this person.
     *
     * @return array{userId: string, userPublicId: string, mode: string, publicIds: list<string>, identifiers: list<string>, organisationId: ?string, dryRun: bool}
     */
    public function arguments(string $mode, ?string $organisationId = null, bool $isDryRun = false): array
    {
        return [
            'userId' => $this->userId,
            'userPublicId' => $this->userPublicId,
            'mode' => $mode,
            'publicIds' => $this->publicIds,
            'identifiers' => $this->searchKeys(),
            'organisationId' => $organisationId,
            'dryRun' => $isDryRun,
        ];
    }
}
