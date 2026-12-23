<?php

/**
 * Server-belt census staleness guard.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Metadata\Omdb\Tests;

use Phlix\Plugins\Metadata\Omdb\OmdbApi;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * [phlix-omdb-047] The load-bearing fact behind phlix_min_server_version 1.2.0
 * — "no released phlix-server tag carries the SourceRateLimiter belt, and the
 * 2026-07-21+ enrichment chain that consults this plugin is master-only, so
 * released tags through v1.2.3 never call it" [phlix-omdb-003] — is a
 * measurement, not a law: it was taken against the tag list as of
 * OmdbApi::MIN_SERVER_BELT_CENSUS_DATE and silently ages the moment the first
 * belt/chain-carrying tag ships. The signature-parity guard binds stubs to
 * contracts; nothing here bound the census to a date. When it flips, four
 * surfaces flip together — plugin.json:4, the OmdbApi class docblock, the
 * README disclosure row and this constant — and the estate idiom for a
 * stale-able claim is a dated RE-VERIFY tripwire (as in the GHSA allowlists).
 *
 * ## How it guards
 *
 * - The constant must exist, be a valid `Y-m-d`, and never sit in the future
 *   (a census dated ahead of today would freeze the tripwire shut).
 * - The README must carry the matching "(as of <census date>)" stamp, so the
 *   human-facing disclosure and the machine-facing const cannot drift apart:
 *   re-running the census means moving both in the same commit.
 * - Past its shelf life the staleness arm SKIPS loudly with a RE-VERIFY
 *   message naming every surface to re-measure — a skip is the honest report
 *   (this suite cannot reach the server's tag list offline), and CI surfaces
 *   skipped tests, so a stale census cannot hide as a pass.
 */
final class OmdbServerBeltCensusTest extends TestCase
{
    /** Census claims older than this many days must be re-measured against the server tag list. */
    private const CENSUS_SHELF_LIFE_DAYS = 90;

    public function test_census_constant_is_a_valid_non_future_date(): void
    {
        $census = (new ReflectionClass(OmdbApi::class))->getConstant('MIN_SERVER_BELT_CENSUS_DATE');
        $this->assertIsString(
            $census,
            'OmdbApi::MIN_SERVER_BELT_CENSUS_DATE is missing or not a string — the belt/chain census '
            . '(the fact behind phlix_min_server_version 1.2.0) lost its dated tripwire. [phlix-omdb-047]'
        );
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}$/',
            $census,
            "MIN_SERVER_BELT_CENSUS_DATE '{$census}' is not a Y-m-d date."
        );
        $this->assertNotFalse(
            \DateTimeImmutable::createFromFormat('!Y-m-d', $census),
            "MIN_SERVER_BELT_CENSUS_DATE '{$census}' is not a real calendar date."
        );
        $this->assertLessThanOrEqual(
            gmdate('Y-m-d'),
            $census,
            "MIN_SERVER_BELT_CENSUS_DATE '{$census}' is in the future — a census may only date a measurement "
            . 'already taken, never a planned one, or the staleness tripwire freezes shut.'
        );
    }

    public function test_readme_disclosure_carries_the_matching_dated_census_stamp(): void
    {
        $census = $this->censusDate();

        $raw = file_get_contents(dirname(__DIR__, 2) . '/README.md');
        $this->assertIsString($raw, 'README.md must be readable from the repo root.');
        $this->assertStringContainsString(
            '(as of ' . $census . ')',
            $raw,
            "The README no longer stamps the belt/chain census with the OmdbApi::MIN_SERVER_BELT_CENSUS_DATE "
            . "date ({$census}) — the dated disclosure and the machine-facing const must move in the same "
            . 'commit, or the census date drifts between surfaces. [phlix-omdb-047, phlix-omdb-003]'
        );
    }

    public function test_census_is_within_its_shelf_life(): void
    {
        $census = $this->censusDate();
        $censusTs = strtotime($census . ' 00:00:00 UTC');
        $this->assertNotFalse($censusTs, "census date '{$census}' did not resolve to a timestamp.");

        $ageDays = intdiv(time() - $censusTs, 86_400);
        if ($ageDays > self::CENSUS_SHELF_LIFE_DAYS) {
            $this->markTestSkipped(
                "RE-VERIFY: the phlix-server belt/chain census ({$census}) is {$ageDays} days old — past its "
                . self::CENSUS_SHELF_LIFE_DAYS . "-day shelf life. Re-measure `git merge-base --is-ancestor` on "
                . 'the SourceRateLimiter and 2026-07-21+ enrichment-chain commits against the CURRENT released '
                . 'phlix-server tags, then move OmdbApi::MIN_SERVER_BELT_CENSUS_DATE, the OmdbApi class '
                . 'docblock, the README "(as of ...)" stamps and the phlix_min_server_version pin in plugin.json '
                . 'together. If a chain-carrying tag has shipped, the released-tag disclosure is stale and the '
                . 'pin raise rides S-omdb-030. [phlix-omdb-047]'
            );
        }

        $this->assertGreaterThanOrEqual(0, $ageDays, 'non-future census dates are pinned by the first arm.');
    }

    /**
     * The census constant, narrowed to string for the arms above.
     */
    private function censusDate(): string
    {
        $census = (new ReflectionClass(OmdbApi::class))->getConstant('MIN_SERVER_BELT_CENSUS_DATE');
        $this->assertIsString($census, 'OmdbApi::MIN_SERVER_BELT_CENSUS_DATE must be a string date.');

        return $census;
    }
}
