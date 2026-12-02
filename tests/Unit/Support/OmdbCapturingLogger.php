<?php

/**
 * PSR-3 collector for asserting on the API's log surfaces.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Metadata\Omdb\Tests\Support;

use Psr\Log\AbstractLogger;

/**
 * Records the level, message, and context array of every call passed to it,
 * so tests can assert both that no secret substring reaches a log sink and
 * which severity channel a diagnostic used.
 */
final class OmdbCapturingLogger extends AbstractLogger
{
    /** @var list<array{string, string, array<string, mixed>}> */
    public array $records = [];

    /**
     * @param mixed                $level   PSR-3 loose level; src call sites pass
     *                                        string LogLevel constants.
     * @param string|\Stringable   $message Matches the psr/log 3 parent native type;
     *                                        kept in a docblock so the same class
     *                                        stays loadable under psr/log ^1|^2.
     */
    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [is_scalar($level) ? (string) $level : '', (string) $message, $context];
    }
}
