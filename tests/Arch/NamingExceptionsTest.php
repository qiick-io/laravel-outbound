<?php

declare(strict_types=1);

/*
 * The ratchet for ADR 0010. The shared naming test maps role folders to
 * suffixes, but this package's namespaces are domains, so it cannot see a
 * value class or a boolean without its fleet name. Here every name follows
 * the fleet rule, uses a package role, or is one of the exceptions the ADR
 * lists. A new exception is added to the ADR and to these lists together.
 */

const NAMING_EXCEPTIONS_RECORD = 'docs/adr/0010-public-names-keep-domain-terms-for-1-0.md';

/** Role suffixes of the fleet table, plus the framework's own. */
const FLEET_ROLE_SUFFIXES = [
    'Command', 'Contract', 'Data', 'Enum', 'Event', 'Exception', 'Listener', 'Notification', 'Trait',
    'Cast', 'ServiceProvider',
];

/** Roles this package adds, as the fleet standard allows. */
const PACKAGE_ROLE_SUFFIXES = [
    'Client', 'Coordinator', 'Eraser', 'Exporter', 'Factory', 'Guard', 'Lock', 'Policy', 'Proxy', 'Randomizer',
    'Resolver', 'Rotator', 'Signer', 'Store', 'Verifier',
];

/** Classes that keep a domain term instead of a role suffix. */
const UNSUFFIXED_CLASSES = [
    'AuthorizedDestination', 'DeliveryAttempt', 'EndpointCreatorRecipients', 'ErasureReport', 'HttpRequestOptions',
    'OutboundHttpLimits', 'OutboundRequest', 'RetryAfter', 'RetryDecision', 'RetrySchedule', 'SignedWebhook',
    'UrlGuardOptions', 'WebhookIdClaim', 'WebhookMessage', 'WebhookSecret', 'WebhookSigningSet',
];

/** Public boolean properties without an is, has, can or should prefix. */
const UNPREFIXED_BOOLEAN_PROPERTIES = [
    'ErasureReport::$dryRun', 'HttpRequestOptions::$allowCrossOriginRedirects', 'HttpRequestOptions::$followRedirects',
    'UrlGuardOptions::$enforceHostAllowlist', 'UrlGuardOptions::$httpsOnly', 'VersionedEncryptedCast::$withoutObjectCaching',
];

/** Boolean config keys without an is_, has_, can_ or should_ prefix. */
const UNPREFIXED_BOOLEAN_CONFIG_KEYS = ['allow_private_hosts', 'https_only', 'load', 'schedule'];

/**
 * @return array<string, string> class short name => source, Eloquent models (bare nouns) left out
 */
function namedSourceClasses(): array
{
    $sources = [];
    $sourceFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src', FilesystemIterator::SKIP_DOTS));

    foreach ($sourceFiles as $sourceFile) {
        if (! str_contains((string) $sourceFile, '/src/Models/')) {
            $sources[$sourceFile->getBasename('.php')] = (string) file_get_contents((string) $sourceFile);
        }
    }

    ksort($sources);

    return $sources;
}

/**
 * @param  list<string>  $found
 * @param  list<string>  $recorded
 */
function expectRecordedNamingExceptions(array $found, array $recorded): void
{
    $record = (string) file_get_contents(dirname(__DIR__, 2).'/'.NAMING_EXCEPTIONS_RECORD);

    // Both directions: a new name needs an entry, and a fixed one leaves the list.
    expect($found)->toBe($recorded, 'Follow the fleet naming rule or record the exception in '.NAMING_EXCEPTIONS_RECORD.' and this test.');

    foreach ($recorded as $name) {
        expect($record)->toContain('`'.$name.'`');
    }
}

it('gives every class a role suffix or a recorded exception', function (): void {
    $suffixes = implode('|', [...FLEET_ROLE_SUFFIXES, ...PACKAGE_ROLE_SUFFIXES]);
    $unsuffixed = array_values(array_filter(
        array_keys(namedSourceClasses()),
        static fn (string $class): bool => preg_match("/(?:{$suffixes})$/", $class) !== 1,
    ));

    expectRecordedNamingExceptions($unsuffixed, UNSUFFIXED_CLASSES);

    $record = (string) file_get_contents(dirname(__DIR__, 2).'/'.NAMING_EXCEPTIONS_RECORD);

    foreach (PACKAGE_ROLE_SUFFIXES as $role) {
        expect($record)->toContain('`'.$role.'`');
    }
});

it('prefixes every public boolean property or records the exception', function (): void {
    $unprefixed = [];

    foreach (namedSourceClasses() as $class => $source) {
        preg_match_all('/public (?:readonly )?bool \$(\w+)/', $source, $properties);

        foreach ($properties[1] as $property) {
            if (preg_match('/^(?:is|has|can|should)[A-Z]/', $property) !== 1) {
                $unprefixed[] = $class.'::$'.$property;
            }
        }
    }

    sort($unprefixed);

    expectRecordedNamingExceptions($unprefixed, UNPREFIXED_BOOLEAN_PROPERTIES);
});

it('prefixes every boolean config key or records the exception', function (): void {
    $config = (string) file_get_contents(dirname(__DIR__, 2).'/config/outbound.php');
    preg_match_all('/\'(\w+)\' => (?:\$boolean\(|true\b|false\b)/', $config, $keys);

    $unprefixed = array_values(array_filter(
        $keys[1],
        static fn (string $key): bool => preg_match('/^(?:is|has|can|should)_/', $key) !== 1,
    ));
    sort($unprefixed);

    expectRecordedNamingExceptions($unprefixed, UNPREFIXED_BOOLEAN_CONFIG_KEYS);
});
