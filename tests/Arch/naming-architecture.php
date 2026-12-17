<?php

declare(strict_types=1);

/**
 * This repo's settings for the shared `NamingArchitectureTest.php` (qiick standards).
 *
 * Written once by the sync, never overwritten or checked: it is this repo's own.
 * Package-only rules (the Laravel namespace) are in `PackageArchitectureTest.php`.
 */
return [
    'namespace' => 'Qiick\Outbound',

    // Every interface carries the Contract suffix, so no scaffolding needs an
    // exception to the shared naming rules.
    'ignoring' => [],

    // The namespaces are domains (Webhooks, Http, Retry), not role folders,
    // so no namespace maps to one suffix. The public names that keep a domain
    // term instead of a fleet role suffix are recorded in ADR 0010 and
    // ratcheted by NamingExceptionsTest.php.
    'suffixes' => [],

    'controllerPublicMethods' => [],
];
