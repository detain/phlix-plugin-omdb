<?php

/**
 * Test bootstrap for the plugin PHPUnit suite.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

/**
 * Test bootstrap for the plugin's own PHPUnit suite.
 *
 * The shared contracts this plugin implements — LifecycleInterface,
 * ConfigurableInterface (Phlix\Shared\Plugin) and MetadataSourceInterface
 * (Phlix\Shared\Metadata) — ship in `detain/phlix-shared`, which
 * composer.json requires at RUNTIME.
 * In a normal `composer install && vendor/bin/phpunit` checkout they are
 * therefore already autoloaded from vendor/ and the stub branches below
 * never fire; inside an installed plugin (`var/plugins/phlix-plugin-omdb/`)
 * they may additionally be resolved by the host application's autoloader.
 * The dev-stubs exist only as a belt for exotic classpath states
 * (phlix-shared genuinely absent): one stub per shared contract the plugin
 * implements — all three, each behind its own interface_exists() guard —
 * mirroring the canonical SIGNATURES, so the suite runs green either way.
 *
 * [S-omdb-15] Which side actually served each contract is recorded in
 * PHLIX_OMDB_TESTS_DEV_STUB_CONTRACTS below (FQCN => stub path, only for the
 * guards that fired). tests/Unit/Support/dev-stubs/DevStubSignatureParityTest.php
 * consumes that record: when the real detain/phlix-shared interface served,
 * it diffs the loaded contract against the stub file so upstream method
 * drift reddens HERE instead of letting the stub silently under-specify;
 * when the belt fired, the diff target is unavailable and the guard skips
 * loudly, naming itself. Prose-only lockstep is no longer the design.
 */

require __DIR__ . '/../vendor/autoload.php';

/** @var array<class-string, string> contracts whose dev-stub belt fired (empty in a normal install) */
$phlixOmdbDevStubContracts = [];

if (!interface_exists(\Phlix\Shared\Plugin\LifecycleInterface::class)) {
    require __DIR__ . '/../dev-stubs/LifecycleInterface.php';
    $phlixOmdbDevStubContracts[\Phlix\Shared\Plugin\LifecycleInterface::class] =
        __DIR__ . '/../dev-stubs/LifecycleInterface.php';
}

if (!interface_exists(\Phlix\Shared\Plugin\ConfigurableInterface::class)) {
    require __DIR__ . '/../dev-stubs/ConfigurableInterface.php';
    $phlixOmdbDevStubContracts[\Phlix\Shared\Plugin\ConfigurableInterface::class] =
        __DIR__ . '/../dev-stubs/ConfigurableInterface.php';
}

if (!interface_exists(\Phlix\Shared\Metadata\MetadataSourceInterface::class)) {
    require __DIR__ . '/../dev-stubs/MetadataSourceInterface.php';
    $phlixOmdbDevStubContracts[\Phlix\Shared\Metadata\MetadataSourceInterface::class] =
        __DIR__ . '/../dev-stubs/MetadataSourceInterface.php';
}

define('PHLIX_OMDB_TESTS_DEV_STUB_CONTRACTS', $phlixOmdbDevStubContracts);
