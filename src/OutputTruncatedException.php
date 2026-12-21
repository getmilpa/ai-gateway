<?php

/**
 * This file is part of Milpa AI Gateway.
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

namespace Milpa\AiGateway;

/**
 * The provider exhausted output tokens; no call from that incomplete message may execute.
 *
 * `retried` is true when the loop already gave the call its one shortened retry and that retry was cut too
 * (greenhouse decisions/0542). Otherwise the loop can identify the final one-based step
 * that left no retry available. A bare provider exception knows neither fact (0661).
 */
final class OutputTruncatedException extends \RuntimeException
{
    /** The limit is the request's value, not a claim about the provider's token usage. */
    public function __construct(
        public readonly string $provider,
        public readonly int $maxTokens,
        public readonly string $stopReason = 'length',
        public readonly bool $retried = false,
        public readonly ?int $lastStep = null,
    ) {
        parent::__construct("{$provider} response was truncated ({$stopReason}; requested output limit: {$maxTokens})"
            . ($retried ? ' after one shortened retry' : ($lastStep === null ? '' : " at the final step {$lastStep}/{$lastStep}"))
            . '; no tool calls from this incomplete response were executed.');
    }
}
