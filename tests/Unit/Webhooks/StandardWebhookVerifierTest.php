<?php

declare(strict_types=1);

use Qiick\Outbound\Contracts\SeenWebhookIdStoreContract;
use Qiick\Outbound\Testing\FakeSeenWebhookIdStore;
use Qiick\Outbound\Tests\Fixtures\StandardWebhooks\OfficialVectors;
use Qiick\Outbound\Webhooks\DuplicateWebhookIdException;
use Qiick\Outbound\Webhooks\InvalidWebhookSignatureException;
use Qiick\Outbound\Webhooks\StandardWebhookSigner;
use Qiick\Outbound\Webhooks\StandardWebhookVerifier;
use Qiick\Outbound\Webhooks\WebhookException;
use Qiick\Outbound\Webhooks\WebhookIdClaim;
use Qiick\Outbound\Webhooks\WebhookIdStoreFailedException;
use Qiick\Outbound\Webhooks\WebhookSecret;

function swVerifier(
    int $tolerance = 300,
    int $maxPayload = 1_048_576,
    int $maxSigs = 8,
    int $maxSecrets = 4,
    ?SeenWebhookIdStoreContract $seenIds = null,
): StandardWebhookVerifier {
    return new StandardWebhookVerifier($seenIds ?? new FakeSeenWebhookIdStore, $tolerance, $maxPayload, $maxSigs, $maxSecrets);
}

it('verifies the official sign vector at the vector timestamp', function (): void {
    $secret = WebhookSecret::parse(OfficialVectors::SIGN_SECRET);
    $now = new DateTimeImmutable('@'.OfficialVectors::SIGN_TIMESTAMP);

    expect(fn () => swVerifier()->verify(
        OfficialVectors::SIGN_PAYLOAD,
        OfficialVectors::SIGN_MSG_ID,
        (string) OfficialVectors::SIGN_TIMESTAMP,
        OfficialVectors::SIGN_EXPECTED,
        [$secret],
        $now,
        'test-scope',
    ))->not->toThrow(WebhookException::class);
});

it('verifies a freshly signed payload within tolerance', function (): void {
    $secret = WebhookSecret::generate(32);
    $now = new DateTimeImmutable('@1700000000');
    $signed = (new StandardWebhookSigner)->sign('msg_abc', 1_700_000_000, '{"n":1}', [$secret]);

    swVerifier()->verify(
        $signed->rawBody,
        $signed->headers['webhook-id'],
        $signed->headers['webhook-timestamp'],
        $signed->headers['webhook-signature'],
        [$secret],
        $now,
        'test-scope',
    );

    expect(true)->toBeTrue();
});

it('accepts any matching signature among space-separated rotation entries', function (): void {
    $current = WebhookSecret::generate(32);
    $previous = WebhookSecret::generate(32);
    $now = new DateTimeImmutable('@1700000000');

    $withPrevious = (new StandardWebhookSigner)->sign('msg_r', 1_700_000_000, '{"r":1}', [$previous]);
    $header = 'v1,notavalidsignature==== '.$withPrevious->headers['webhook-signature'];

    // "notavalidsignature====" may fail base64 strict — use a valid base64 decoy instead
    $decoy = 'v1,'.base64_encode(str_repeat("\0", 32));
    $header = $decoy.' '.$withPrevious->headers['webhook-signature'];

    swVerifier()->verify(
        $withPrevious->rawBody,
        'msg_r',
        '1700000000',
        $header,
        [$current, $previous],
        $now,
        'test-scope',
    );

    expect(true)->toBeTrue();
});

it('ignores non-v1 versions while still matching a later v1 signature', function (): void {
    $secret = WebhookSecret::parse(OfficialVectors::SIGN_SECRET);
    $now = new DateTimeImmutable('@'.OfficialVectors::SIGN_TIMESTAMP);
    $sig = OfficialVectors::SIGN_EXPECTED;
    $header = 'v2,'.explode(',', $sig, 2)[1].' '.$sig;

    swVerifier()->verify(
        OfficialVectors::SIGN_PAYLOAD,
        OfficialVectors::SIGN_MSG_ID,
        (string) OfficialVectors::SIGN_TIMESTAMP,
        $header,
        [$secret],
        $now,
        'test-scope',
    );

    expect(true)->toBeTrue();
});

it('refuses timestamps outside tolerance in both directions', function (int $skew): void {
    $secret = WebhookSecret::parse(OfficialVectors::SIGN_SECRET);
    $ts = OfficialVectors::SIGN_TIMESTAMP;
    $now = new DateTimeImmutable('@'.($ts + $skew));

    expect(fn () => swVerifier(tolerance: 300)->verify(
        OfficialVectors::SIGN_PAYLOAD,
        OfficialVectors::SIGN_MSG_ID,
        (string) $ts,
        OfficialVectors::SIGN_EXPECTED,
        [$secret],
        $now,
        'test-scope',
    ))->toThrow(WebhookException::class);
})->with([
    'too old' => 301,
    'too new' => -301,
]);

it('accepts timestamps at the exact tolerance boundary', function (int $skew): void {
    $secret = WebhookSecret::parse(OfficialVectors::SIGN_SECRET);
    $ts = OfficialVectors::SIGN_TIMESTAMP;
    $now = new DateTimeImmutable('@'.($ts + $skew));

    swVerifier(tolerance: 300)->verify(
        OfficialVectors::SIGN_PAYLOAD,
        OfficialVectors::SIGN_MSG_ID,
        (string) $ts,
        OfficialVectors::SIGN_EXPECTED,
        [$secret],
        $now,
        'test-scope',
    );

    expect(true)->toBeTrue();
})->with([
    'old boundary' => 300,
    'new boundary' => -300,
]);

it('refuses non-integer timestamps', function (string $timestamp): void {
    $secret = WebhookSecret::generate(24);
    $now = new DateTimeImmutable('@1700000000');

    expect(fn () => swVerifier()->verify('{}', 'msg_1', $timestamp, 'v1,'.base64_encode('x'), [$secret], $now, 'test-scope'))
        ->toThrow(WebhookException::class, 'Webhook timestamp must be an integer unix second.');
})->with(['abc', '1.5', '-1', '1e3', ' 1', '']);

it('refuses an oversize payload before comparing signatures', function (): void {
    $secret = WebhookSecret::generate(24);
    $now = new DateTimeImmutable('@1');

    expect(fn () => swVerifier(maxPayload: 4)->verify('12345', 'msg_1', '1', 'v1,'.base64_encode('x'), [$secret], $now, 'test-scope'))
        ->toThrow(WebhookException::class);
});

it('refuses more signature tokens than maxSignatures', function (): void {
    $secret = WebhookSecret::generate(24);
    $now = new DateTimeImmutable('@1700000000');
    $token = 'v1,'.base64_encode(str_repeat('a', 32));
    $header = implode(' ', array_fill(0, 3, $token));

    expect(fn () => swVerifier(maxSigs: 2)->verify('{}', 'msg_1', '1700000000', $header, [$secret], $now, 'test-scope'))
        ->toThrow(WebhookException::class, 'Too many webhook signatures.');
});

it('refuses empty and oversized secret lists', function (): void {
    $now = new DateTimeImmutable('@1');
    $secrets = [WebhookSecret::generate(24), WebhookSecret::generate(24), WebhookSecret::generate(24)];

    expect(fn () => swVerifier()->verify('{}', 'msg_1', '1', 'v1,'.base64_encode('x'), [], $now, 'test-scope'))
        ->toThrow(WebhookException::class, 'At least one webhook secret is required.')
        ->and(fn () => swVerifier(maxSecrets: 2)->verify('{}', 'msg_1', '1', 'v1,'.base64_encode('x'), $secrets, $now, 'test-scope'))
        ->toThrow(WebhookException::class, 'Too many webhook secrets.');
});

it('accepts exactly maxSecrets secrets when one of them matches', function (): void {
    $matching = WebhookSecret::generate(24);
    $others = [WebhookSecret::generate(24), WebhookSecret::generate(24), WebhookSecret::generate(24)];
    $now = new DateTimeImmutable('@1700000000');
    $signed = (new StandardWebhookSigner)->sign('msg_max', 1_700_000_000, '{"m":1}', [$matching]);

    swVerifier(maxSecrets: 4)->verify(
        $signed->rawBody,
        'msg_max',
        '1700000000',
        $signed->headers['webhook-signature'],
        [...$others, $matching],
        $now,
        'test-scope',
    );

    expect(true)->toBeTrue();
});

it('refuses a wrong signature and a v2-only header with the correct digest', function (): void {
    $secret = WebhookSecret::parse(OfficialVectors::SIGN_SECRET);
    $now = new DateTimeImmutable('@'.OfficialVectors::SIGN_TIMESTAMP);
    $digest = explode(',', OfficialVectors::SIGN_EXPECTED, 2)[1];

    expect(fn () => swVerifier()->verify(
        OfficialVectors::SIGN_PAYLOAD,
        OfficialVectors::SIGN_MSG_ID,
        (string) OfficialVectors::SIGN_TIMESTAMP,
        'v1,'.base64_encode(str_repeat('z', 32)),
        [$secret],
        $now,
        'test-scope',
    ))->toThrow(InvalidWebhookSignatureException::class, 'No matching webhook signature found.')
        ->and(fn () => swVerifier()->verify(
            OfficialVectors::SIGN_PAYLOAD,
            OfficialVectors::SIGN_MSG_ID,
            (string) OfficialVectors::SIGN_TIMESTAMP,
            'v2,'.$digest,
            [$secret],
            $now,
            'test-scope',
        ))->toThrow(InvalidWebhookSignatureException::class, 'No matching webhook signature found.');
});

it('refuses malformed signature tokens', function (string $header, string $message): void {
    $secret = WebhookSecret::generate(24);
    $now = new DateTimeImmutable('@1');

    expect(fn () => swVerifier()->verify('{}', 'msg_1', '1', $header, [$secret], $now, 'test-scope'))
        ->toThrow(WebhookException::class, $message);
})->with([
    'no comma' => ['v1only', 'Webhook signature header is malformed.'],
    'empty v1 sig' => ['v1,', 'Webhook signature header is malformed.'],
    'empty version' => [',abc', 'Webhook signature header is malformed.'],
    'bad base64' => ['v1,!!!', 'Webhook signature header is malformed.'],
    'blank header' => ['   ', 'Webhook signature header must not be empty.'],
]);

it('refuses verification when the raw body differs by a single byte', function (): void {
    $secret = WebhookSecret::parse(OfficialVectors::SIGN_SECRET);
    $now = new DateTimeImmutable('@'.OfficialVectors::SIGN_TIMESTAMP);

    expect(fn () => swVerifier()->verify(
        OfficialVectors::SIGN_PAYLOAD.' ',
        OfficialVectors::SIGN_MSG_ID,
        (string) OfficialVectors::SIGN_TIMESTAMP,
        OfficialVectors::SIGN_EXPECTED,
        [$secret],
        $now,
        'test-scope',
    ))->toThrow(InvalidWebhookSignatureException::class, 'No matching webhook signature found.');
});

it('exposes duplicate, store-failure and signature-miss as WebhookException subclasses for BC', function (): void {
    expect(new DuplicateWebhookIdException('Webhook id has already been processed.'))
        ->toBeInstanceOf(WebhookException::class)
        ->and(new WebhookIdStoreFailedException('Webhook id dedupe store failed.'))
        ->toBeInstanceOf(WebhookException::class)
        ->and(new InvalidWebhookSignatureException('No matching webhook signature found.'))
        ->toBeInstanceOf(WebhookException::class);
});

it('uses hash_equals semantics — a matching signature still wins among decoys', function (): void {
    $secret = WebhookSecret::parse(OfficialVectors::SIGN_SECRET);
    $now = new DateTimeImmutable('@'.OfficialVectors::SIGN_TIMESTAMP);
    $decoy = 'v1,'.base64_encode(random_bytes(32));
    $header = $decoy.' '.OfficialVectors::SIGN_EXPECTED.' '.$decoy;

    swVerifier()->verify(
        OfficialVectors::SIGN_PAYLOAD,
        OfficialVectors::SIGN_MSG_ID,
        (string) OfficialVectors::SIGN_TIMESTAMP,
        $header,
        [$secret],
        $now,
        'test-scope',
    );

    expect(true)->toBeTrue();
});

it('allows exactly maxSignatures tokens and exact payload size', function (): void {
    $secret = WebhookSecret::generate(24);
    $now = new DateTimeImmutable('@1700000000');
    $body = str_repeat('y', 8);
    $signed = (new StandardWebhookSigner(maxPayloadBytes: 8))->sign('msg_b', 1_700_000_000, $body, [$secret]);

    $decoy = 'v1,'.base64_encode(str_repeat('z', 32));
    $header = $decoy.' '.$decoy.' '.$signed->headers['webhook-signature'];

    swVerifier(maxPayload: 8, maxSigs: 3)->verify(
        $body,
        'msg_b',
        '1700000000',
        $header,
        [$secret],
        $now,
        'test-scope',
    );

    expect(true)->toBeTrue();
});

it('refuses a completely empty signature header string', function (): void {
    $secret = WebhookSecret::generate(24);
    $now = new DateTimeImmutable('@1');

    expect(fn () => swVerifier()->verify('{}', 'msg_1', '1', '', [$secret], $now, 'test-scope'))
        ->toThrow(WebhookException::class, 'Webhook signature header must not be empty.');
});

it('refuses a non-WebhookSecret entry during verify', function (): void {
    $now = new DateTimeImmutable('@1');

    expect(fn () => swVerifier()->verify('{}', 'msg_1', '1', 'v1,'.base64_encode('x'), ['nope'], $now, 'test-scope'))
        ->toThrow(WebhookException::class);
});

it('accepts a padded signature header with surrounding whitespace', function (): void {
    $secret = WebhookSecret::parse(OfficialVectors::SIGN_SECRET);
    $now = new DateTimeImmutable('@'.OfficialVectors::SIGN_TIMESTAMP);
    $header = '  '.OfficialVectors::SIGN_EXPECTED.'  ';

    swVerifier()->verify(
        OfficialVectors::SIGN_PAYLOAD,
        OfficialVectors::SIGN_MSG_ID,
        (string) OfficialVectors::SIGN_TIMESTAMP,
        $header,
        [$secret],
        $now,
        'test-scope',
    );

    expect(true)->toBeTrue();
});

it('refuses an empty webhook id', function (): void {
    $secret = WebhookSecret::generate(24);
    $now = new DateTimeImmutable('@1');

    expect(fn () => swVerifier()->verify('{}', '', '1', 'v1,'.base64_encode('x'), [$secret], $now, 'test-scope'))
        ->toThrow(WebhookException::class, 'Webhook id must not be empty.');
});

it('refuses a webhook id over 191 bytes before any signature work, and accepts 191', function (): void {
    $secret = WebhookSecret::generate(24);
    $now = new DateTimeImmutable('@1');
    $signed = (new StandardWebhookSigner)->sign(str_repeat('a', 191), 1, '{}', [$secret]);

    expect(fn () => swVerifier()->verify('{}', str_repeat('a', 192), '1', 'v1,'.base64_encode('x'), [$secret], $now, 'test-scope'))
        ->toThrow(WebhookException::class, 'Webhook id must be at most 191 bytes.')
        ->and(swVerifier()->verify('{}', str_repeat('a', 191), '1', $signed->headers['webhook-signature'], [$secret], $now, 'test-scope'))
        ->toBeInstanceOf(WebhookIdClaim::class);
});

it('refuses a malformed base64 token even when a later signature is valid', function (): void {
    $secret = WebhookSecret::parse(OfficialVectors::SIGN_SECRET);
    $now = new DateTimeImmutable('@'.OfficialVectors::SIGN_TIMESTAMP);
    $header = 'v1,@@@ '.OfficialVectors::SIGN_EXPECTED;

    expect(fn () => swVerifier()->verify(
        OfficialVectors::SIGN_PAYLOAD,
        OfficialVectors::SIGN_MSG_ID,
        (string) OfficialVectors::SIGN_TIMESTAMP,
        $header,
        [$secret],
        $now,
        'test-scope',
    ))->toThrow(WebhookException::class, 'Webhook signature header is malformed.');
});

it('refuses a repeated webhook-id via atomic claim after a successful verify', function (): void {
    $secret = WebhookSecret::parse(OfficialVectors::SIGN_SECRET);
    $now = new DateTimeImmutable('@'.OfficialVectors::SIGN_TIMESTAMP);
    $seen = new FakeSeenWebhookIdStore(static fn (): int => OfficialVectors::SIGN_TIMESTAMP);
    $verifier = swVerifier(seenIds: $seen);

    $verifier->verify(
        OfficialVectors::SIGN_PAYLOAD,
        OfficialVectors::SIGN_MSG_ID,
        (string) OfficialVectors::SIGN_TIMESTAMP,
        OfficialVectors::SIGN_EXPECTED,
        [$secret],
        $now,
        'endpoint-a',
    );

    expect(fn () => $verifier->verify(
        OfficialVectors::SIGN_PAYLOAD,
        OfficialVectors::SIGN_MSG_ID,
        (string) OfficialVectors::SIGN_TIMESTAMP,
        OfficialVectors::SIGN_EXPECTED,
        [$secret],
        $now,
        'endpoint-a',
    ))->toThrow(DuplicateWebhookIdException::class, 'Webhook id has already been processed.');
});

it('keeps a claimed id until timestamp + tolerance under sender clock skew', function (): void {
    // Sender clock is 250s ahead; TTL must be timestamp+tolerance-now (= 550), not merely tolerance (300).
    $tolerance = 300;
    $nowUnix = 1_700_000_000;
    $timestamp = $nowUnix + 250;
    $secret = WebhookSecret::generate(24);
    $signed = (new StandardWebhookSigner)->sign('msg_skew', $timestamp, '{"s":1}', [$secret]);

    $clock = new class($nowUnix)
    {
        public function __construct(public int $now) {}
    };
    $seen = new FakeSeenWebhookIdStore(fn (): int => $clock->now);
    $verifier = swVerifier(tolerance: $tolerance, seenIds: $seen);

    $verifier->verify(
        $signed->rawBody,
        'msg_skew',
        (string) $timestamp,
        $signed->headers['webhook-signature'],
        [$secret],
        new DateTimeImmutable('@'.$nowUnix),
        'tenant-1',
    );

    // Advance past `tolerance` but still within timestamp+tolerance from original now.
    $clock->now = $nowUnix + 400;

    expect(fn () => $verifier->verify(
        $signed->rawBody,
        'msg_skew',
        (string) $timestamp,
        $signed->headers['webhook-signature'],
        [$secret],
        new DateTimeImmutable('@'.($nowUnix + 400)),
        'tenant-1',
    ))->toThrow(DuplicateWebhookIdException::class, 'Webhook id has already been processed.');
});

it('claims with TTL equal to timestamp + tolerance - now + 1', function (): void {
    $tolerance = 300;
    $nowUnix = 1_700_000_000;
    $timestampAhead = $nowUnix + 250; // TTL = 551
    $timestampEdge = $nowUnix - $tolerance; // TTL = 1

    $recorded = [];
    $store = new class($recorded) implements SeenWebhookIdStoreContract
    {
        public function release(WebhookIdClaim $claim): void {}

        /** @param list<int> $ttls */
        public function __construct(private array &$ttls) {}

        public function claim(WebhookIdClaim $claim, int $ttlSeconds): bool
        {
            $this->ttls[] = $ttlSeconds;

            return true;
        }
    };

    $secret = WebhookSecret::generate(24);
    $verifier = swVerifier(tolerance: $tolerance, seenIds: $store);

    $ahead = (new StandardWebhookSigner)->sign('msg_a', $timestampAhead, '{}', [$secret]);
    $verifier->verify($ahead->rawBody, 'msg_a', (string) $timestampAhead, $ahead->headers['webhook-signature'], [$secret], new DateTimeImmutable('@'.$nowUnix), 's');

    $edge = (new StandardWebhookSigner)->sign('msg_e', $timestampEdge, '{}', [$secret]);
    $verifier->verify($edge->rawBody, 'msg_e', (string) $timestampEdge, $edge->headers['webhook-signature'], [$secret], new DateTimeImmutable('@'.$nowUnix), 's');

    expect($recorded)->toBe([551, 1]);
});

it('refuses a replay on the exact second the timestamp window still accepts', function (): void {
    // Probe-confirmed off-by-one: sender +200s, replay at now+500 still passes
    // delta<=tolerance; without TTL+1 the claim expires that same second.
    $tolerance = 300;
    $t0 = 1_700_000_000;
    $timestamp = $t0 + 200;
    $secret = WebhookSecret::generate(24);
    $signed = (new StandardWebhookSigner)->sign('msg_boundary', $timestamp, '{"b":1}', [$secret]);

    $clock = new class($t0)
    {
        public function __construct(public int $now) {}
    };
    $seen = new FakeSeenWebhookIdStore(fn (): int => $clock->now);
    $verifier = swVerifier(tolerance: $tolerance, seenIds: $seen);

    $verifier->verify(
        $signed->rawBody,
        'msg_boundary',
        (string) $timestamp,
        $signed->headers['webhook-signature'],
        [$secret],
        new DateTimeImmutable('@'.$t0),
        'endpoint-boundary',
    );

    $clock->now = $t0 + 500; // delta to timestamp = 300 — still accepted by skew check

    expect(abs(($t0 + 500) - $timestamp))->toBe($tolerance)
        ->and(fn () => $verifier->verify(
            $signed->rawBody,
            'msg_boundary',
            (string) $timestamp,
            $signed->headers['webhook-signature'],
            [$secret],
            new DateTimeImmutable('@'.($t0 + 500)),
            'endpoint-boundary',
        ))->toThrow(DuplicateWebhookIdException::class, 'Webhook id has already been processed.');
});

it('isolates claims by dedupe scope', function (): void {
    $secret = WebhookSecret::parse(OfficialVectors::SIGN_SECRET);
    $now = new DateTimeImmutable('@'.OfficialVectors::SIGN_TIMESTAMP);
    $seen = new FakeSeenWebhookIdStore(static fn (): int => OfficialVectors::SIGN_TIMESTAMP);
    $verifier = swVerifier(seenIds: $seen);

    $verifier->verify(
        OfficialVectors::SIGN_PAYLOAD,
        OfficialVectors::SIGN_MSG_ID,
        (string) OfficialVectors::SIGN_TIMESTAMP,
        OfficialVectors::SIGN_EXPECTED,
        [$secret],
        $now,
        'tenant-a',
    );

    $verifier->verify(
        OfficialVectors::SIGN_PAYLOAD,
        OfficialVectors::SIGN_MSG_ID,
        (string) OfficialVectors::SIGN_TIMESTAMP,
        OfficialVectors::SIGN_EXPECTED,
        [$secret],
        $now,
        'tenant-b',
    );

    expect(true)->toBeTrue();
});

it('fails closed when the seen-id store cannot record a claim', function (): void {
    $secret = WebhookSecret::parse(OfficialVectors::SIGN_SECRET);
    $now = new DateTimeImmutable('@'.OfficialVectors::SIGN_TIMESTAMP);
    $seen = (new FakeSeenWebhookIdStore(static fn (): int => OfficialVectors::SIGN_TIMESTAMP))->failNextWrite();
    $verifier = swVerifier(seenIds: $seen);

    expect(fn () => $verifier->verify(
        OfficialVectors::SIGN_PAYLOAD,
        OfficialVectors::SIGN_MSG_ID,
        (string) OfficialVectors::SIGN_TIMESTAMP,
        OfficialVectors::SIGN_EXPECTED,
        [$secret],
        $now,
        'endpoint-a',
    ))->toThrow(WebhookIdStoreFailedException::class, 'Webhook id dedupe store failed.');
});

it('does not claim a webhook-id when signature verification fails', function (): void {
    $secret = WebhookSecret::parse(OfficialVectors::SIGN_SECRET);
    $now = new DateTimeImmutable('@'.OfficialVectors::SIGN_TIMESTAMP);
    $seen = new FakeSeenWebhookIdStore(static fn (): int => OfficialVectors::SIGN_TIMESTAMP);
    $verifier = swVerifier(seenIds: $seen);

    expect(fn () => $verifier->verify(
        OfficialVectors::SIGN_PAYLOAD,
        OfficialVectors::SIGN_MSG_ID,
        (string) OfficialVectors::SIGN_TIMESTAMP,
        'v1,'.base64_encode(str_repeat('z', 32)),
        [$secret],
        $now,
        'endpoint-a',
    ))->toThrow(InvalidWebhookSignatureException::class, 'No matching webhook signature found.');

    $verifier->verify(
        OfficialVectors::SIGN_PAYLOAD,
        OfficialVectors::SIGN_MSG_ID,
        (string) OfficialVectors::SIGN_TIMESTAMP,
        OfficialVectors::SIGN_EXPECTED,
        [$secret],
        $now,
        'endpoint-a',
    );

    expect(true)->toBeTrue();
});

it('refuses an empty dedupe scope', function (): void {
    $secret = WebhookSecret::generate(24);
    $now = new DateTimeImmutable('@1');

    expect(fn () => swVerifier()->verify('{}', 'msg_1', '1', 'v1,'.base64_encode('x'), [$secret], $now, ''))
        ->toThrow(WebhookException::class, 'Webhook dedupe scope must not be empty.');
});

it('refuses webhook ids with control characters', function (): void {
    $secret = WebhookSecret::generate(24);
    $now = new DateTimeImmutable('@1');

    expect(fn () => swVerifier()->verify('{}', "msg\nid", '1', 'v1,'.base64_encode('x'), [$secret], $now, 'test-scope'))
        ->toThrow(WebhookException::class, 'Webhook id must contain only visible ASCII characters without spaces.');
});

/*
 * The defaults themselves: the helper above always passes every limit.
 */

it('accepts by default a timestamp 300 s off, 1 MiB, 8 signatures and 4 secrets, and refuses one more of each', function (): void {
    $verifier = new StandardWebhookVerifier(new FakeSeenWebhookIdStore);
    $secrets = [WebhookSecret::generate(), WebhookSecret::generate(), WebhookSecret::generate(), WebhookSecret::generate()];
    $now = 1_700_000_000;
    $signedAt = fn (int $timestamp, string $body) => (new StandardWebhookSigner(2_000_000))->sign('msg_'.$timestamp, $timestamp, $body, $secrets);
    $verify = fn (string $body, int $timestamp, string $header, array $verifySecrets) => $verifier->verify($body, 'msg_'.$timestamp, (string) $timestamp, $header, $verifySecrets, new DateTimeImmutable('@'.$now), 'test-scope');
    $padding = str_repeat(' v1,'.base64_encode(str_repeat('x', 32)), 4);

    $oldest = $signedAt($now - 300, '{}');
    $largest = $signedAt($now, str_repeat('a', 1_048_576));

    expect($verify('{}', $now - 300, $oldest->headers['webhook-signature'].$padding, $secrets))->toBeInstanceOf(WebhookIdClaim::class)
        ->and($verify($largest->rawBody, $now, $largest->headers['webhook-signature'], $secrets))->toBeInstanceOf(WebhookIdClaim::class)
        ->and(fn () => $verify('{}', $now - 301, $signedAt($now - 301, '{}')->headers['webhook-signature'], $secrets))->toThrow(WebhookException::class, 'Webhook timestamp is outside the replay tolerance window.')
        ->and(fn () => $verify(str_repeat('a', 1_048_577), $now, 'v1,x', $secrets))->toThrow(WebhookException::class, 'Webhook payload exceeds the configured size limit.')
        ->and(fn () => $verify('{}', $now, $oldest->headers['webhook-signature'].$padding.' v1,eA==', $secrets))->toThrow(WebhookException::class, 'Too many webhook signatures.')
        ->and(fn () => $verify('{}', $now, 'v1,x', [...$secrets, WebhookSecret::generate()]))->toThrow(WebhookException::class, 'Too many webhook secrets.');
});

it('skips a signature of an unknown scheme even when it holds commas', function (): void {
    $secret = WebhookSecret::generate();
    $signed = (new StandardWebhookSigner)->sign('msg_1', 1_700_000_000, '{}', [$secret]);

    expect(swVerifier()->verify('{}', 'msg_1', '1700000000', 'v9,a,b '.$signed->headers['webhook-signature'], [$secret], new DateTimeImmutable('@1700000000'), 'test-scope'))->toBeInstanceOf(WebhookIdClaim::class);
});

it('wraps a store that fails with anything but a WebhookException', function (): void {
    $failingStore = new class implements SeenWebhookIdStoreContract
    {
        public function claim(WebhookIdClaim $claim, int $ttlSeconds): bool
        {
            throw new RuntimeException('cache down');
        }

        public function release(WebhookIdClaim $claim): void {}
    };
    $secret = WebhookSecret::generate();
    $signed = (new StandardWebhookSigner)->sign('msg_1', 1_700_000_000, '{}', [$secret]);

    try {
        swVerifier(seenIds: $failingStore)->verify('{}', 'msg_1', '1700000000', $signed->headers['webhook-signature'], [$secret], new DateTimeImmutable('@1700000000'), 'test-scope');
        $exception = null;
    } catch (WebhookIdStoreFailedException $caughtException) {
        $exception = $caughtException;
    }

    expect($exception?->getMessage())->toBe('Webhook id dedupe store failed.')
        ->and($exception?->getCode())->toBe(0)
        ->and($exception?->getPrevious()?->getMessage())->toBe('cache down');
});
