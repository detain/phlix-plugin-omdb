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

    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message, $context];
    }
}
