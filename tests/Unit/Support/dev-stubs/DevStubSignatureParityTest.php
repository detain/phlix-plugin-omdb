<?php

/**
 * Dev-stub signature-parity guard for the three shared contracts.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Metadata\Omdb\Tests\Support;

use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * [phlix-omdb-037] The plugin's dev-stubs/ directory carries one stub per
 * shared contract the plugin implements — LifecycleInterface,
 * ConfigurableInterface (Phlix\Shared\Plugin) and MetadataSourceInterface
 * (Phlix\Shared\Metadata) — and both the stub headers and tests/bootstrap.php
 * promise they mirror the canonical SIGNATURES. Until this test that promise
 * was prose only: if detain/phlix-shared grew a method (the lock moved from
 * the 0.54 to the 0.58/0.59 generation at S-omdb-14 and can keep moving),
 * the stubs would silently under-specify the contract, and a run in the
 * exotic classpath state the stubs exist for (shared absent) would never
 * tell anyone the belt went stale.
 *
 * ## How it guards (mutation-convicted, both sides)
 *
 * - The comparison runs against the LOADED contract: ReflectionClass hands
 *   over the file the autoloader actually resolved, and the diff target is
 *   that file. The parsed real method set is additionally cross-checked
 *   against the reflected declaring-method names, so a gutted scanner cannot
 *   turn the diff arms into a silent empty pass.
 * - Drift on EITHER side reddens: equality of namespace, interface name,
 *   the full parsed method-signature map (parameters, defaults, return
 *   types) and the parsed public-const map. Adding, removing or reshaping a
 *   member on one side only fails the matching arm.
 * - The baseline arm pins that every stub really parses to its declared
 *   contract shape, so the stub side has its own anti-vacuity floor that even
 *   works when the diff target is unavailable.
 * - The skip cannot hide as a pass: tests/bootstrap.php records which
 *   guards actually fired (PHLIX_OMDB_TESTS_DEV_STUB_CONTRACTS). When a
 *   contract was served by its stub there is no real interface to diff
 *   against, and that arm SKIPS loudly, naming the coordinates it needed.
 *   In a normal `composer install` checkout (and in CI) shared is a runtime
 *   requirement, the record is empty, and every arm runs.
 *
 * Formatting/docblock differences are not drift — the signature
 * normalization collapses whitespace and ignores comments, comparing shapes,
 * not bytes of prose. The stubs deliberately reword their headers.
 *
 * @see tests/bootstrap.php                      the belt + resolution record
 * @see dev-stubs/                               the byte-lockstep targets
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
final class DevStubSignatureParityTest extends TestCase
{
    /**
     * The three contracts, keyed by the FQCN the plugin's src/ implements.
     * 'methods' is the anti-vacuity baseline set (sorted) each side must
     * really parse to — the shape of the shared interfaces at the pinned
     * generations (v0.54.0 and v0.59.0 verified identical for these files).
     *
     * @var array<class-string, array{stub: string, namespace: string, interface: string, methods: list<string>}>
     */
    private const CONTRACTS = [
        \Phlix\Shared\Plugin\LifecycleInterface::class => [
            'stub' => __DIR__ . '/../../../../dev-stubs/LifecycleInterface.php',
            'namespace' => 'Phlix\Shared\Plugin',
            'interface' => 'LifecycleInterface',
            'methods' => ['onDisable', 'onEnable', 'subscribedEvents'],
        ],
        \Phlix\Shared\Plugin\ConfigurableInterface::class => [
            'stub' => __DIR__ . '/../../../../dev-stubs/ConfigurableInterface.php',
            'namespace' => 'Phlix\Shared\Plugin',
            'interface' => 'ConfigurableInterface',
            'methods' => ['configure'],
        ],
        \Phlix\Shared\Metadata\MetadataSourceInterface::class => [
            'stub' => __DIR__ . '/../../../../dev-stubs/MetadataSourceInterface.php',
            'namespace' => 'Phlix\Shared\Metadata',
            'interface' => 'MetadataSourceInterface',
            'methods' => ['getDetails', 'getImages', 'search', 'sourceName', 'supportedMediaTypes'],
        ],
    ];

    /**
     * The belt record is mandatory infrastructure: without it the guard
     * could not tell "shared really absent" from "shared loaded but stub
     * compared with itself", which is the vacuous pass this whole test
     * exists to prevent. Fail loud, never skip, if it is missing.
     */
    public function testBootstrapRecordsStubVersusRealResolution(): void
    {
        if (!defined('PHLIX_OMDB_TESTS_DEV_STUB_CONTRACTS')) {
            self::fail(
                'tests/bootstrap.php did not define PHLIX_OMDB_TESTS_DEV_STUB_CONTRACTS — the '
                . 'dev-stub belt ran without recording which contracts it served, so this guard '
                . 'cannot prove it is diffing real interfaces. Restore the record in tests/bootstrap.php.'
            );
        }

        /** @var mixed $belt */
        $belt = constant('PHLIX_OMDB_TESTS_DEV_STUB_CONTRACTS');
        self::assertIsArray($belt, 'PHLIX_OMDB_TESTS_DEV_STUB_CONTRACTS must be the FQCN => stub-path map.');

        $unknown = array_diff(array_keys($belt), array_keys(self::CONTRACTS));
        self::assertSame(
            [],
            $unknown,
            'the belt recorded contracts this guard does not cover: ' . implode(', ', $unknown)
            . ' — extend CONTRACTS (a fourth shared contract needs a fourth stub and a fourth diff arm).'
        );

        foreach ($belt as $fqcn => $path) {
            self::assertIsString($path);
            self::assertFileExists($path, "belt recorded {$fqcn} as served by {$path}, which is not readable");
        }
    }

    /**
     * Anti-vacuity baseline on the always-available side: every stub file,
     * parsed by the same scanner the diff arms use, must really yield its
     * declared FQCN and the pinned method set. Runs even when the diff arms
     * skip (belt state), so a stripped scanner never survives as silence.
     */
    public function testEveryStubFileDeclaresTheBaselineContractShape(): void
    {
        foreach (self::CONTRACTS as $fqcn => $meta) {
            $parsed = $this->parseInterface($meta['stub']);

            self::assertSame(
                $meta['namespace'],
                $parsed['namespace'],
                "stub for {$fqcn} declares a different namespace — its FQCN is itself the contract"
            );
            self::assertSame(
                $meta['interface'],
                $parsed['interface'],
                "stub for {$fqcn} declares a different interface name — its FQCN is itself the contract"
            );

            $found = array_keys($parsed['methods']);
            sort($found);
            self::assertSame(
                $meta['methods'],
                $found,
                "parse of {$meta['stub']} did not yield the expected method set ("
                . implode(', ', $meta['methods']) . '; found: ' . implode(', ', $found) . ')'
                . ' — a scanner regression here would turn every diff arm into a vacuous empty pass.'
            );
        }
    }

    public function testLifecycleStubSignatureParityWithLoadedContract(): void
    {
        $this->assertStubMatchesLoadedContract(\Phlix\Shared\Plugin\LifecycleInterface::class);
    }

    public function testConfigurableStubSignatureParityWithLoadedContract(): void
    {
        $this->assertStubMatchesLoadedContract(\Phlix\Shared\Plugin\ConfigurableInterface::class);
    }

    public function testMetadataSourceStubSignatureParityWithLoadedContract(): void
    {
        $this->assertStubMatchesLoadedContract(\Phlix\Shared\Metadata\MetadataSourceInterface::class);
    }

    /**
     * @param class-string $fqcn
     */
    private function assertStubMatchesLoadedContract(string $fqcn): void
    {
        $meta = self::CONTRACTS[$fqcn];

        /** @var array<class-string, string> $belt */
        $belt = constant('PHLIX_OMDB_TESTS_DEV_STUB_CONTRACTS');
        if (isset($belt[$fqcn])) {
            self::markTestSkipped(
                'DEV-STUB PARITY TRIPWIRE INERT: ' . $fqcn . ' was served by its dev-stub belt ('
                . $belt[$fqcn] . '), not by detain/phlix-shared, so no real interface exists to diff '
                . 'against. This IS the exotic classpath state the stub exists for — the skip is the '
                . 'honest report, and the baseline arm keeps the stub itself pinned. Run this suite '
                . 'against an installed detain/phlix-shared (it is a runtime require; a plain '
                . '`composer install` checkout and CI both satisfy this).'
            );
        }

        $reflection = new ReflectionClass($fqcn);
        $realFile = $reflection->getFileName();
        self::assertIsString(
            $realFile,
            "{$fqcn} loaded but reports no source file — cannot diff it against {$meta['stub']}."
        );
        if (realpath($realFile) === realpath($meta['stub'])) {
            self::markTestSkipped(
                'DEV-STUB PARITY TRIPWIRE INERT: the autoloader resolved ' . $fqcn . ' from its own '
                . 'dev-stub file even though the belt record says shared served it — refusing to diff '
                . 'a stub against itself. Check the classpath ordering.'
            );
        }

        $real = $this->parseInterface($realFile);
        $stub = $this->parseInterface($meta['stub']);

        // The loaded real contract must still be the FQCN the plugin implements.
        self::assertSame(
            $meta['namespace'],
            $real['namespace'],
            'namespace of the loaded contract moved — re-cite ' . $realFile . ' and the stub'
        );
        self::assertSame(
            $meta['interface'],
            $real['interface'],
            'name of the loaded contract changed — the stub FQCN is itself the contract'
        );

        // Second oracle: the scanner and reflection must agree about the REAL side.
        $reflected = [];
        foreach ($reflection->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() === $fqcn) {
                $reflected[] = $method->getName();
            }
        }
        sort($reflected);
        $parsedReal = array_keys($real['methods']);
        sort($parsedReal);
        self::assertSame(
            $reflected,
            $parsedReal,
            'the token scanner did not find exactly the methods reflection declares on ' . $fqcn
            . ' — a scanner bug here would silently empty the diff arms (real: '
            . implode(', ', $reflected) . ' / parsed: ' . implode(', ', $parsedReal) . ').'
        );

        // Full-shape diff, both directions.
        $missing = array_diff_key($real['methods'], $stub['methods']);
        $extra = array_diff_key($stub['methods'], $real['methods']);
        self::assertSame(
            [],
            $missing,
            'the loaded detain/phlix-shared contract declares method(s) the dev-stub lacks: '
            . implode(', ', array_keys($missing)) . ' — update ' . $meta['stub']
            . ' to match ' . $realFile . ' (shared grew the contract; the belt would silently '
            . 'under-specify it otherwise).'
        );
        self::assertSame(
            [],
            $extra,
            'the dev-stub declares method(s) the loaded contract no longer has: '
            . implode(', ', array_keys($extra)) . ' — stale stub (' . $meta['stub'] . ').'
        );

        $stubMethods = $stub['methods'];
        foreach ($real['methods'] as $name => $signature) {
            self::assertSame(
                $signature,
                $stubMethods[$name] ?? '(missing)',
                "signature drift on {$name}(): the loaded contract says {$signature} but "
                . $meta['stub'] . ' says ' . ($stubMethods[$name] ?? '(missing)')
            );
        }

        // Constants: none of the three contracts carries a public const today
        // (v0.54.0 and v0.59.0 verified); a future addition must be mirrored
        // in the stub exactly like a method would. Vacuity of this arm is
        // covered by the method baselines sharing the same parse.
        $missingConst = array_diff_key($real['constants'], $stub['constants']);
        $extraConst = array_diff_key($stub['constants'], $real['constants']);
        self::assertSame(
            [],
            $missingConst,
            'the loaded contract declares constant(s) the dev-stub lacks: '
            . implode(', ', array_keys($missingConst)) . ' — mirror them into ' . $meta['stub']
        );
        self::assertSame([], $extraConst, 'the dev-stub declares stale constant(s): ' . implode(', ', array_keys($extraConst)));
        foreach ($real['constants'] as $name => $value) {
            self::assertSame($value, $stub['constants'][$name], "constant value drift on {$name} in " . $meta['stub']);
        }
    }

    /**
     * Tokenize an interface file into its FQCN parts, method signature map, and
     * constant value map. Comments are ignored; whitespace is collapsed.
     * Ported from the sibling-program guard (phlix-plugin-myanimelist
     * HostInterfaceStubDriftTest), which mutation-convicted this scanner.
     *
     * @return array{namespace: string, interface: string, methods: array<string,string>, constants: array<string,string>}
     */
    private function parseInterface(string $file): array
    {
        $tokens = token_get_all((string) file_get_contents($file));
        $namespace = '';
        $interface = '';
        $methods = [];
        $constants = [];

        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                continue;
            }

            if ($token[0] === T_NAMESPACE) {
                $namespace = $this->readName($tokens, $i);
            } elseif ($token[0] === T_INTERFACE) {
                $interface = $this->readName($tokens, $i);
            } elseif ($token[0] === T_CONST) {
                $name = $this->readName($tokens, $i);
                $constants[$name] = $this->normalizeSpan($this->collectUntil($tokens, $i, ';'));
            } elseif ($token[0] === T_FUNCTION) {
                $name = $this->readName($tokens, $i);
                $params = $this->normalizeSpan($this->collectParenthesized($tokens, $i));
                $returnType = $this->normalizeSpan($this->collectReturnType($tokens, $i));
                $methods[$name] = $params . '=>' . $returnType;
            }
        }

        return compact('namespace', 'interface', 'methods', 'constants');
    }

    /**
     * Consume the (optionally qualified) name starting after the token at
     * $start; stops at the first token that is not part of a name.
     *
     * @param array<int, string|array{0:int,1:string,2:int}> $tokens
     */
    private function readName(array $tokens, int $start): string
    {
        $name = '';
        $count = count($tokens);
        for ($j = $start + 1; $j < $count; $j++) {
            $token = $tokens[$j];
            if (is_array($token)) {
                if (in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    $name .= $token[1];
                    continue;
                }
                if ($name === '' && $token[0] === T_WHITESPACE) {
                    continue; // leading whitespace before the name
                }
                break;
            }
            break;
        }

        return $name;
    }

    /**
     * Raw token texts after $start up to (exclusive) the first top-level
     * occurrence of $stop, skipping comments, tracking bracket depth.
     *
     * @param array<int, string|array{0:int,1:string,2:int}> $tokens
     * @return list<string>
     */
    private function collectUntil(array $tokens, int $start, string $stop): array
    {
        $out = [];
        $depth = 0;
        $count = count($tokens);
        for ($j = $start + 1; $j < $count; $j++) {
            $token = $tokens[$j];
            $text = is_array($token) ? $token[1] : $token;
            if ($depth === 0 && $text === $stop) {
                break;
            }
            if ($text === '(' || $text === '[' || $text === '{') {
                $depth++;
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                $depth--;
            }
            if (is_array($token) && in_array($token[0], [T_DOC_COMMENT, T_COMMENT], true)) {
                continue;
            }
            $out[] = $text;
        }

        return $out;
    }

    /**
     * The '(' ... ')' parameter group (inclusive) of the function whose
     * T_FUNCTION token sits at $start, balancing nested parentheses.
     *
     * @param array<int, string|array{0:int,1:string,2:int}> $tokens
     * @return list<string>
     */
    private function collectParenthesized(array $tokens, int $start): array
    {
        $count = count($tokens);
        $out = [];
        $depth = 0;
        $started = false;
        for ($j = $start + 1; $j < $count; $j++) {
            $token = $tokens[$j];
            $text = is_array($token) ? $token[1] : $token;
            if (!is_array($token) && $depth === 0 && !$started && $text !== '(') {
                break; // reached something that is not the parameter list
            }
            if ($text === '(') {
                $depth++;
                $started = true;
            } elseif ($text === ')') {
                $depth--;
            }
            if (is_array($token) && in_array($token[0], [T_DOC_COMMENT, T_COMMENT], true)) {
                continue;
            }
            $out[] = $text;
            if ($started && $depth === 0) {
                break; // closed the parameter list
            }
        }

        if (!$started || $depth !== 0) {
            $this->fail('No balanced parameter list found after a T_FUNCTION token — parser/shape regression.');
        }

        return $out;
    }

    /**
     * The return type of the function whose T_FUNCTION token sits at
     * $functionStart: everything between the ':' that follows its parameter
     * list and the terminating ';' (interfaces have no bodies). Empty list when
     * the method carries no return type.
     *
     * @param array<int, string|array{0:int,1:string,2:int}> $tokens
     * @return list<string>
     */
    private function collectReturnType(array $tokens, int $functionStart): array
    {
        $count = count($tokens);
        $depth = 0;
        for ($j = $functionStart + 1; $j < $count; $j++) {
            $token = $tokens[$j];
            $text = is_array($token) ? $token[1] : $token;
            if (!is_array($token) && $text === '(') {
                $depth++;
            } elseif (!is_array($token) && $text === ')') {
                $depth--;
                if ($depth === 0) {
                    for ($k = $j + 1; $k < $count; $k++) {
                        $inner = $tokens[$k];
                        $innerText = is_array($inner) ? $inner[1] : $inner;
                        if (is_array($inner) && in_array($inner[0], [T_WHITESPACE, T_DOC_COMMENT, T_COMMENT], true)) {
                            continue;
                        }
                        if (!is_array($inner) && $innerText === ':') {
                            return $this->collectUntil($tokens, $k, ';');
                        }
                        return []; // no return type on this declaration
                    }
                    return [];
                }
            }
        }

        return [];
    }

    /**
     * @param list<string> $parts
     */
    private function normalizeSpan(array $parts): string
    {
        return preg_replace('/\s+/', '', implode('', $parts)) ?? '';
    }
}
