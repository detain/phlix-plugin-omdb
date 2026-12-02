<?php

/**
 * Manifest parity guard for the OMDb settings trio.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Metadata\Omdb\Tests;

use Phlix\Plugins\Metadata\Omdb\OmdbSettings;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * [phlix-omdb-033] The three surfaces that describe the same settings table —
 * the plugin.json manifest, the OmdbSettings boundary class, and the README
 * "## Settings" table — currently agree verbatim, but the agreement is held
 * only by discipline: the README states the copy law in prose ("plugin.json
 * is the canonical source ... mirror the change here") and nothing machine-
 * enforces it. This test is the enforcement half. Each assertion compares at
 * least two surfaces at once, so any edit to one member of the trio must be
 * mirrored in the others in the same commit or the suite reddens.
 *
 * min_server_version justification, folded from [phlix-omdb-008] (S-omdb-18
 * evidence): the manifest pins phlix_min_server_version at 1.2.0 on purpose.
 * The plugin functionally needs only 1.2.x, and the host-side
 * SourceRateLimiter belt it leans on for cross-instance pacing lives only in
 * unreleased phlix-server code (measured 2026-12-01: v1.0.0 and v1.2.0-v1.2.3
 * all predate its addition). The pin may therefore be raised ONLY to the
 * first server tag that actually ships that belt; the literal pin below is
 * the tripwire (the release-section wording is banked for S-omdb-24).
 */
final class OmdbManifestParityTest extends TestCase
{
    /** Manifest metadata keys every settings entry must carry. */
    private const REQUIRED_ENTRY_KEYS = ['type', 'default', 'required', 'tier', 'label', 'description'];

    /** The one public OmdbSettings property that is drift disclosure, not a setting. */
    private const NON_SETTING_PROPERTY = 'rejectedKeys';

    public function test_the_three_surfaces_agree_on_the_exact_setting_set_and_order(): void
    {
        $manifestKeys = array_keys($this->manifestSettings());

        $this->assertSame(
            $manifestKeys,
            $this->codeSettingKeys(),
            'The plugin.json settings table and OmdbSettings\' public properties drifted: '
            . 'a setting must exist on both sides under the same snake_case name, in the same order.'
        );
        $this->assertSame(
            $manifestKeys,
            array_keys($this->readmeSettingRows()),
            'The plugin.json settings table and the README "## Settings" rows drifted: '
            . 'a setting must exist on both sides under the same name, in the same order.'
        );
    }

    public function test_every_manifest_setting_is_type_checked_by_name_at_the_code_boundary(): void
    {
        // Poison every manifest key with a value no boundary arm accepts.
        // OmdbSettings::fromArray() reports every key it recognizes (and
        // mistypes) in rejectedKeys — so the report IS the code-side census of
        // manifest-managed keys, by exact wire name and check order.
        $poison = array_fill_keys(array_keys($this->manifestSettings()), ['not-a-valid-value']);

        $this->assertSame(
            array_keys($this->manifestSettings()),
            OmdbSettings::fromArray($poison)->rejectedKeys,
            'A manifest setting is not type-checked by its exact name at the '
            . 'OmdbSettings::fromArray() boundary (or a code-side key appeared that '
            . 'plugin.json does not declare).'
        );
    }

    public function test_defaults_are_identical_across_manifest_code_and_readme(): void
    {
        $fromEmpty = OmdbSettings::fromArray([]);
        $readmeRows = $this->readmeSettingRows();
        $constructorDefaults = $this->constructorDefaults();

        foreach ($this->manifestSettings() as $key => $entry) {
            $property = $this->camel($key);

            $this->assertArrayHasKey(
                $property,
                $constructorDefaults,
                "OmdbSettings::__construct() lost the {$property} parameter (or gave it no default) — the manifest default has nothing to bind to."
            );
            $this->assertSame(
                $entry['default'],
                $constructorDefaults[$property],
                "Constructor default for {$key} does not match the plugin.json default."
            );
            $this->assertSame(
                $entry['default'],
                $fromEmpty->$property,
                "fromArray() fallback default for {$key} does not match the plugin.json default."
            );
            $this->assertSame(
                $this->renderDefault($entry['default']),
                $readmeRows[$key]['default'],
                "README Default cell for {$key} does not mirror the plugin.json default."
            );
        }
    }

    public function test_manifest_types_bind_to_the_omdb_settings_property_types(): void
    {
        foreach ($this->manifestSettings() as $key => $entry) {
            $propertyType = (string) (new ReflectionProperty(OmdbSettings::class, $this->camel($key)))->getType();

            $type = $entry['type'] ?? null;
            if (!is_string($type)) {
                $this->fail("manifest setting {$key} type must be a string.");
            }

            match ($type) {
                'boolean' => $this->assertSame('bool', $propertyType, "manifest type boolean must bind a bool property ({$key})"),
                'integer' => $this->assertSame('int', $propertyType, "manifest type integer must bind an int property ({$key})"),
                'string' => $this->assertSame(
                    $entry['default'] === null ? '?string' : 'string',
                    $propertyType,
                    "manifest type string must bind a string property, nullable exactly when its default is null ({$key})"
                ),
                default => $this->fail(
                    "manifest type '{$type}' for {$key} has no bind rule in this guard — "
                    . 'extend the guard deliberately when the vocabulary grows.'
                ),
            };
        }
    }

    public function test_readme_table_mirrors_the_manifest_column_for_column(): void
    {
        $readmeRows = $this->readmeSettingRows();

        foreach ($this->manifestSettings() as $key => $entry) {
            $row = $readmeRows[$key];

            $this->assertSame($entry['label'], $row['label'], "README Label cell for {$key} is not the manifest label verbatim.");
            $this->assertSame($entry['description'], $row['description'], "README Description cell for {$key} is not the manifest description verbatim.");
            $this->assertSame($entry['type'], $row['type'], "README Type cell for {$key} does not mirror the manifest type.");
            $this->assertSame($entry['tier'], $row['tier'], "README Tier cell for {$key} does not mirror the manifest tier.");
            $this->assertSame(
                $entry['required'] === true ? 'Yes' : 'No',
                $row['required'],
                "README Required cell for {$key} does not mirror the manifest required flag."
            );
            $this->assertSame(
                ($entry['secret'] ?? false) === true ? 'Yes' : 'No',
                $row['secret'],
                "README Secret cell for {$key} does not mirror the manifest secret flag (absent means No)."
            );
        }

        // The api_key link advertised in the manifest must be reachable in the
        // README prose that tells operators where to get a key.
        $readme = $this->readmeContents();
        $link = $this->manifestSettings()['api_key']['link'] ?? null;
        if ($link !== null) {
            if (!is_string($link)) {
                $this->fail('the api_key link declared in plugin.json must be a string.');
            }
            $this->assertStringContainsString(
                $link,
                $readme,
                'The README no longer carries the api_key link URL declared in plugin.json.'
            );
        }
    }

    public function test_cache_ttl_documented_default_and_clamp_are_enforced_by_the_code(): void
    {
        $entry = $this->manifestSettings()['cache_ttl_seconds'];
        $description = $entry['description'] ?? null;
        if (!is_string($description)) {
            $this->fail('the cache_ttl_seconds description must be a string.');
        }

        // The README mirrors the manifest description verbatim (previous test),
        // and the Features bullet re-uses the clamp days figure — bind both to
        // the numbers parsed out of the canonical description below.
        $readme = $this->readmeContents();

        $this->assertMatchesRegularExpression(
            '/0 disables the cache\./',
            $description,
            'The cache_ttl_seconds description no longer documents the 0=disabled path.'
        );
        $this->assertSame(0, OmdbSettings::fromArray(['cache_ttl_seconds' => 0])->cacheTtlSeconds);

        $this->assertMatchesRegularExpression(
            '/negative values disable the cache\./',
            $description,
            'The cache_ttl_seconds description no longer documents the negative=disabled path.'
        );
        $this->assertSame(0, OmdbSettings::fromArray(['cache_ttl_seconds' => -1])->cacheTtlSeconds);

        $matched = preg_match(
            '/Values above ([\d,]+) \((\d+) days\) are lowered to ([\d,]+)/',
            $description,
            $clamp
        );
        $this->assertSame(1, $matched, 'The cache_ttl_seconds description no longer documents its clamp boundary — update this guard deliberately.');
        $upper = (int) str_replace(',', '', $clamp[1]);
        $days = (int) $clamp[2];
        $lowerTo = (int) str_replace(',', '', $clamp[3]);

        $this->assertSame($upper, $lowerTo, 'The clamp is documented as lowering to a value other than its own boundary.');
        $this->assertSame($days * 86_400, $upper, "The clamp boundary is documented as {$days} days but is not {$days} days of seconds.");
        $this->assertStringContainsString(
            "capped at {$days} days",
            $readme,
            "The README Features bullet no longer states the cache cap as {$days} days (derived from plugin.json)."
        );

        $settings = OmdbSettings::fromArray(['cache_ttl_seconds' => $upper + 1]);
        $this->assertSame($upper, $settings->cacheTtlSeconds, 'A TTL above the documented clamp is not lowered to the documented value.');
        $this->assertSame([], $settings->rejectedKeys, 'A numeric over-range TTL must clamp quietly, not surface as type drift.');
        $this->assertSame(
            $upper,
            OmdbSettings::fromArray(['cache_ttl_seconds' => $upper])->cacheTtlSeconds,
            'A TTL exactly on the documented clamp boundary must pass through unchanged.'
        );

        $matched = preg_match('/default ([\d,]+)/', $description, $default);
        $this->assertSame(1, $matched, 'The cache_ttl_seconds description no longer states its numeric default.');
        $this->assertSame(
            (int) str_replace(',', '', $default[1]),
            $entry['default'],
            'The default stated in the cache_ttl_seconds description differs from the manifest default.'
        );
    }

    public function test_minimum_server_version_is_pinned_with_justification(): void
    {
        $manifest = $this->manifest();

        $this->assertArrayHasKey('phlix_min_server_version', $manifest);
        $this->assertSame(
            '1.2.0',
            $manifest['phlix_min_server_version'],
            'phlix_min_server_version moved. Per [phlix-omdb-008]/S-omdb-18 it may only be '
            . 'raised to the FIRST phlix-server tag that actually ships the SourceRateLimiter '
            . 'belt (measured 2026-12-01: no released tag carries it); update the class '
            . 'docblock justification and the S-omdb-24 release note in the same commit.'
        );
    }

    // ------------------------------------------------------------------
    // Trio-reading helpers
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function manifest(): array
    {
        $raw = file_get_contents($this->repoPath('plugin.json'));
        $this->assertIsString($raw, 'plugin.json must be readable from the repo root.');

        $manifest = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest, 'plugin.json must decode to an object.');

        return $manifest;
    }

    /** @return array<string, array<array-key, mixed>> */
    private function manifestSettings(): array
    {
        $manifest = $this->manifest();
        $this->assertArrayHasKey('settings', $manifest, 'plugin.json lost its settings table.');
        $this->assertIsArray($manifest['settings']);

        $settings = [];
        foreach ($manifest['settings'] as $key => $entry) {
            if (!is_string($key)) {
                $this->fail('manifest settings keys must be strings.');
            }
            $this->assertIsArray($entry, "Manifest setting {$key} must be an object.");
            foreach (self::REQUIRED_ENTRY_KEYS as $meta) {
                $this->assertArrayHasKey($meta, $entry, "Manifest setting {$key} lost its {$meta} metadata.");
            }
            $this->assertIsBool($entry['required'], "Manifest setting {$key} required flag must be a real boolean.");
            if (array_key_exists('secret', $entry)) {
                $this->assertIsBool($entry['secret'], "Manifest setting {$key} secret flag must be a real boolean.");
            }
            $settings[$key] = $entry;
        }

        return $settings;
    }

    /**
     * Parse the README "## Settings" markdown table.
     *
     * @return array<string, array<string, string>> keyed by setting name
     */
    private function readmeSettingRows(): array
    {
        $lines = file($this->repoPath('README.md'));
        $this->assertIsArray($lines, 'README.md must be readable from the repo root.');

        $rows = [];
        $inSection = false;
        foreach ($lines as $line) {
            $line = rtrim($line, "\n");
            if (preg_match('/^## Settings\b/', $line) === 1) {
                $inSection = true;
                continue;
            }
            if (!$inSection) {
                continue;
            }
            if (preg_match('/^## /', $line) === 1) {
                break;
            }
            if (preg_match('/^\|/', $line) !== 1) {
                continue;
            }

            $parts = explode('|', $line);
            $this->assertCount(10, $parts, "README settings table row must have exactly 8 cells (no stray pipes): {$line}");
            $cells = array_map(static fn (string $cell): string => trim($cell), array_slice($parts, 1, 8));

            if ($cells[0] === 'Setting') {
                continue;
            }
            if (preg_match('/^:?-+:?$/', $cells[1]) === 1) {
                continue;
            }

            $key = trim($cells[0], '` ');
            $this->assertArrayNotHasKey($key, $rows, "README settings table lists {$key} twice.");
            $rows[$key] = [
                'label' => $cells[1],
                'type' => trim($cells[2], '` '),
                'required' => trim($cells[3], '* '),
                'secret' => trim($cells[4], '* '),
                'tier' => trim($cells[5], '` '),
                'default' => trim($cells[6], '` '),
                'description' => $cells[7],
            ];
        }

        $this->assertNotEmpty($rows, 'The README "## Settings" table was not found — this guard binds it; restore or update it deliberately.');

        return $rows;
    }

    private function readmeContents(): string
    {
        $raw = file_get_contents($this->repoPath('README.md'));
        $this->assertIsString($raw, 'README.md must be readable from the repo root.');

        return $raw;
    }

    /**
     * The snake_case names OmdbSettings exposes as settings, in declaration
     * order — everything public except the rejectedKeys drift disclosure.
     *
     * @return list<string>
     */
    private function codeSettingKeys(): array
    {
        $keys = [];
        foreach ((new ReflectionClass(OmdbSettings::class))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->getName() === self::NON_SETTING_PROPERTY) {
                continue;
            }
            $keys[] = $this->snake($property->getName());
        }

        return $keys;
    }

    /**
     * The constructor-parameter defaults, keyed by parameter name. Promoted
     * readonly properties carry their default on the parameter, not the
     * property, in PHP 8.3 — ReflectionProperty::getDefaultValue() returns
     * null for a literal-false promoted default, so the constructor is the
     * authoritative read for "the documented default".
     *
     * @return array<string, mixed>
     */
    private function constructorDefaults(): array
    {
        $defaults = [];
        foreach ((new ReflectionMethod(OmdbSettings::class, '__construct'))->getParameters() as $param) {
            if ($param->getName() === self::NON_SETTING_PROPERTY) {
                continue;
            }
            if (!$param->isDefaultValueAvailable()) {
                continue;
            }
            $defaults[$param->getName()] = $param->getDefaultValue();
        }

        return $defaults;
    }

    private function camel(string $key): string
    {
        return lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $key))));
    }

    private function snake(string $property): string
    {
        $snake = preg_replace('/(?<!^)[A-Z]/', '_$0', $property);
        $this->assertIsString($snake);

        return strtolower($snake);
    }

    /**
     * Render a manifest default the way the README table writes it.
     */
    private function renderDefault(mixed $default): string
    {
        if ($default === null) {
            return 'null';
        }
        if ($default === true) {
            return 'true';
        }
        if ($default === false) {
            return 'false';
        }
        if (is_int($default)) {
            return (string) $default;
        }

        $this->fail('A manifest default of type ' . get_debug_type($default) . ' has no README rendering rule here — extend the guard deliberately.');
    }

    private function repoPath(string $relative): string
    {
        return dirname(__DIR__, 2) . '/' . $relative;
    }
}
