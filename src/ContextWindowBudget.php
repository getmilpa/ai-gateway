<?php

/**
 * This file is part of Milpa AI Gateway — the dual-provider LLM client and agentic
 * tool-use runtime for the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/ai-gateway
 */

declare(strict_types=1);

namespace Milpa\AiGateway;

use Psr\Log\LoggerInterface;

/**
 * Per-leg context-window accounting, provider-calibrated token estimation, tool-result
 * bounding, projection elision, and bounded exceed-context overflow healing for
 * {@see AgentOrchestrator}.
 */
final class ContextWindowBudget
{
    /** Ceiling for a single tool result returned into the model window. */
    public const MAX_TOOL_RESULT_CHARS = 8000;

    /** Default fraction of the declared context window one outgoing call may occupy. */
    private const LEG_BUDGET_FRACTION = 0.75;

    /** Output limit requested and reserved when the caller declares none. */
    public const DEFAULT_OUTPUT_TOKENS = 4096;

    /** Newest tool results that never elide (the model's working set). */
    private const KEEP_RECENT_RESULTS = 4;

    /** Characters an elision must save. Rewriting a result makes the provider read again everything after it. */
    private const MIN_ELISION_SAVINGS_CHARS = 256;

    /** Share of the leg budget a new batch of elisions goes down to, so the next steps fit without another one. */
    private const ELISION_HEADROOM_FRACTION = 0.85;

    /** Chars-per-token heuristic shared with the rest of the family. */
    private const ESTIMATED_CHARS_PER_TOKEN = 4;

    /** Maximum exceed-context healing retries per call before surfacing the error verbatim. */
    private const MAX_CONTEXT_HEALS = 2;

    /** Safety margin applied above the provider's measured overage when shrinking the leg budget. */
    private const CONTEXT_HEAL_SAFETY_MARGIN = 0.15;

    /** Fallback shrink fraction when an exceed-context 400 omits numeric token counts. */
    private const CONTEXT_HEAL_FALLBACK_SHRINK_FRACTION = 0.25;

    private int $learnedLegBudgetTokens = 0;
    private float $providerTokensPerEstimate = 1.0;
    private bool $rulerCalibrated = false;

    /** Position of the newest result elided in the last request of this leg, or -1 when that one travelled whole. */
    private int $elidedThroughIndex = -1;

    public function __construct(
        private readonly LlmService $llm,
        private readonly int $contextTokens = 0,
        private readonly ?int $outputTokens = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        if ($outputTokens !== null && ($outputTokens < 1 || ($contextTokens > 0 && $outputTokens >= $contextTokens))) {
            throw new \InvalidArgumentException('outputTokens must be positive and smaller than a known context window.');
        }
    }

    /** Reset leg-sticky calibration, learned budget and elision mark at the start of each new leg. */
    public function resetLeg(): void
    {
        $this->learnedLegBudgetTokens = 0;
        $this->providerTokensPerEstimate = 1.0;
        $this->rulerCalibrated = false;
        $this->elidedThroughIndex = -1;
    }

    /** Declared context window in tokens, or 0 when unbounded. */
    public function contextTokens(): int
    {
        return $this->contextTokens;
    }

    /** Explicitly declared output limit, or null when using the default. */
    public function declaredOutputTokens(): ?int
    {
        return $this->outputTokens;
    }

    /**
     * Bound a single tool result to what may return to the model window in one turn,
     * keeping multibyte boundaries intact and annotating any elided tail honestly.
     */
    public function boundToolResult(string $output): string
    {
        $budget = $this->toolResultBudget();

        if (mb_strlen($output, 'UTF-8') <= $budget) {
            return $output;
        }

        $elided = mb_strlen($output, 'UTF-8') - $budget;

        return mb_substr($output, 0, $budget, 'UTF-8')
            . "\n…[tool result truncated: {$elided} characters elided to fit the model window;"
            . ' the full result is in the session log]';
    }

    /**
     * Maximum characters one tool result may contribute to the window, derived from
     * the declared context window and capped at {@see self::MAX_TOOL_RESULT_CHARS}.
     */
    public function toolResultBudget(): int
    {
        if ($this->contextTokens <= 0) {
            return self::MAX_TOOL_RESULT_CHARS;
        }

        $legTokens = $this->contextTokens * self::LEG_BUDGET_FRACTION;
        $perResultTokens = $legTokens / self::KEEP_RECENT_RESULTS;
        $derived = (int) floor($perResultTokens * self::ESTIMATED_CHARS_PER_TOKEN);

        if ($derived < intdiv(self::MAX_TOOL_RESULT_CHARS, 4)) {
            return self::MAX_TOOL_RESULT_CHARS;
        }

        return min(self::MAX_TOOL_RESULT_CHARS, $derived);
    }

    /**
     * Output limit requested on every call and reserved in the input budget.
     */
    public function reservedOutputTokens(): int
    {
        if ($this->outputTokens !== null) {
            return $this->outputTokens;
        }
        if ($this->contextTokens <= 0) {
            return self::DEFAULT_OUTPUT_TOKENS;
        }

        return max(1, min(self::DEFAULT_OUTPUT_TOKENS, $this->contextTokens - (int) floor($this->contextTokens * self::LEG_BUDGET_FRACTION)));
    }

    /**
     * Whether an over-budget request is refused before egress: always under a declared
     * output limit, and under the default one once the provider has calibrated the ruler.
     */
    public function refusesBeforeEgress(): bool
    {
        return $this->outputTokens !== null || $this->rulerCalibrated;
    }

    /**
     * Return a receipt when the estimated input leaves no room for the output budget,
     * or null when the request fits or the context window is unknown.
     *
     * @param list<array<string, mixed>> $tools
     * @param list<array<string, mixed>> $messages
     *
     * @return array{estimatedInputTokens: int, contextTokens: int, outputTokens: int, inputLimitTokens: int}|null
     */
    public function exceededInputBudget(array $tools, array $messages): ?array
    {
        if ($this->contextTokens <= 0) {
            return null;
        }
        $estimate = $this->requestTokens($messages, $tools);
        $limit = $this->contextTokens - $this->reservedOutputTokens();

        return $estimate > $limit ? [
            'estimatedInputTokens' => $estimate,
            'contextTokens' => $this->contextTokens,
            'outputTokens' => $this->reservedOutputTokens(),
            'inputLimitTokens' => $limit,
        ] : null;
    }

    /**
     * Bound one outgoing per-call projection to the leg budget by eliding the oldest
     * leg-internal tool results while always preserving the newest working set.
     *
     * A request over budget first repeats the elisions the leg already sent, so it extends the
     * previous one and the provider's prompt cache holds. Only when that is not enough does a new
     * batch go down to {@see self::ELISION_HEADROOM_FRACTION} of the budget. A request that fits
     * travels whole: elision is a projection, never history.
     *
     * @param list<array<string, mixed>> $projection
     * @param list<array<string, mixed>> $tools
     *
     * @return list<array<string, mixed>>
     */
    public function boundProjection(array $projection, array $tools, int $step): array
    {
        if ($this->contextTokens <= 0) {
            return $projection;
        }

        $budget = $this->legBudget();
        $toolsTokens = $this->estimateToolsTokens($tools);
        if ($this->requestTokens($projection, $tools) <= $budget) {
            // The provider now holds the whole history, so the next batch has nothing to repeat.
            $this->elidedThroughIndex = -1;

            return $projection;
        }

        $elidedTools = [];
        $pending = [];
        foreach (self::elisionsWorthMaking($projection) as $index => $elision) {
            if ($index > $this->elidedThroughIndex) {
                $pending[$index] = $elision;
                continue;
            }
            $projection[$index]['content'] = $elision['stub'];
            $elidedTools[] = $elision['tool'];
        }

        if ($this->requestTokens($projection, $tools) > $budget) {
            $target = max(1, (int) floor($budget * self::ELISION_HEADROOM_FRACTION));
            foreach ($pending as $index => $elision) {
                if ($this->requestTokens($projection, $tools) <= $target) {
                    break;
                }
                $projection[$index]['content'] = $elision['stub'];
                $elidedTools[] = $elision['tool'];
                $this->elidedThroughIndex = $index;
            }
        }

        if ($elidedTools !== []) {
            $this->log(sprintf(
                'Step %d: intra-leg budget (%d of %d tokens, tools riding at ~%d) elided %d tool result(s): %s',
                $step,
                $budget,
                $this->contextTokens,
                $toolsTokens,
                \count($elidedTools),
                implode(', ', $elidedTools),
            ));
        }

        return $projection;
    }

    /**
     * The stub of every result that may elide, by its position: all but the newest working set, and
     * only where the stub saves more than {@see self::MIN_ELISION_SAVINGS_CHARS}.
     *
     * @param list<array<string, mixed>> $projection
     *
     * @return array<int, array{tool: string, stub: string}>
     */
    private static function elisionsWorthMaking(array $projection): array
    {
        $results = array_filter(
            $projection,
            static fn (array $message): bool => ($message['role'] ?? '') === 'tool' && \is_string($message['content'] ?? null),
        );

        $elisions = [];
        foreach (\array_slice($results, 0, -self::KEEP_RECENT_RESULTS, true) as $index => $message) {
            $tool = (string) ($message['name'] ?? 'the tool');
            $stub = "[elided to fit the model window — re-invoke {$tool} for the full value]";
            if (mb_strlen($message['content'], 'UTF-8') > mb_strlen($stub, 'UTF-8') + self::MIN_ELISION_SAVINGS_CHARS) {
                $elisions[$index] = ['tool' => $tool, 'stub' => $stub];
            }
        }

        return $elisions;
    }

    /**
     * Calibrate the provider-tokens-per-estimate ruler from the provider's last reported
     * prompt token count.
     *
     * @param list<array<string, mixed>> $projection
     * @param list<array<string, mixed>> $tools
     */
    public function calibrateFromLastUsage(array $projection, array $tools): void
    {
        $this->calibrate($this->llm->lastUsage()['prompt_tokens'] ?? null, $projection, $tools);
    }

    /**
     * Learn the provider's ruler from one prompt token count it reported; only tightens.
     *
     * @param list<array<string, mixed>> $projection
     * @param list<array<string, mixed>> $tools
     */
    public function calibrate(?int $providerTokens, array $projection, array $tools): void
    {
        if ($providerTokens === null || $providerTokens <= 0) {
            return;
        }
        $estimate = $this->estimateProjectionTokens($projection) + $this->estimateToolsTokens($tools);
        if ($estimate <= 0) {
            return;
        }
        $ratio = $providerTokens / $estimate;
        $this->rulerCalibrated = true;
        if ($ratio > $this->providerTokensPerEstimate) {
            $this->providerTokensPerEstimate = $ratio;
        }
    }

    /**
     * Output limit for a single truncation retry: up to twice the reserve when the window
     * leaves room, never below the reserve itself.
     *
     * @param list<array<string, mixed>> $tools
     * @param list<array<string, mixed>> $messages
     */
    public function truncationRetryOutputTokens(array $tools, array $messages): int
    {
        $reserve = $this->reservedOutputTokens();
        if ($this->contextTokens <= 0) {
            return $reserve;
        }
        $room = $this->contextTokens - $this->requestTokens($messages, $tools);
        $room -= (int) ceil($room * self::CONTEXT_HEAL_SAFETY_MARGIN);

        return max($reserve, min(2 * $reserve, $room));
    }

    /**
     * Heal an exceed-context 400 by tightening the leg-sticky budget from the provider's
     * measured overage and re-projecting from full history up to {@see self::MAX_CONTEXT_HEALS} times.
     *
     * @param list<array<string, mixed>>                                                                     $failedProjection
     * @param list<array<string, mixed>>                                                                     $tools
     * @param list<array<string, mixed>>                                                                     $unbounded
     * @param \Closure(string, list<array<string, mixed>>, list<array<string, mixed>>): array<string, mixed> $send
     *
     * @return array{array<string, mixed>, list<array<string, mixed>>}|null
     *
     * @throws ContextExceededException
     */
    public function healContextOverflow(
        ContextExceededException $error,
        string $prompt,
        array $failedProjection,
        array $tools,
        array $unbounded,
        int $step,
        \Closure $send,
    ): ?array {
        for ($heal = 1; $heal <= self::MAX_CONTEXT_HEALS; ++$heal) {
            $this->learnedLegBudgetTokens = $this->learnBudgetFrom($error, $failedProjection, $tools);
            $this->log(sprintf(
                'Step %d: context heal %d of %d — provider measured %s of %s tokens; leg budget shrunk to %d (leg-sticky)',
                $step,
                $heal,
                self::MAX_CONTEXT_HEALS,
                $error->nPromptTokens ?? '(unsaid)',
                $error->nCtx ?? '(unsaid)',
                $this->learnedLegBudgetTokens,
            ));

            $rebound = $this->boundProjection($unbounded, $tools, $step);

            if ($rebound === $failedProjection
                || ($this->refusesBeforeEgress() && $this->exceededInputBudget($tools, $rebound) !== null)) {
                $this->log("Step $step: context heal cannot shrink the request below the window — nothing is resent");

                return null;
            }
            $failedProjection = $rebound;

            try {
                $response = $send($prompt, $tools, $failedProjection);
                $response['context_healed'] = true;

                return [$response, $failedProjection];
            } catch (ContextExceededException $e) {
                $error = $e;
            }
        }

        $this->log("Step $step: context heals exhausted — the provider's error surfaces verbatim (honest surrender)");

        throw $error;
    }

    /**
     * @param list<array<string, mixed>> $failedProjection
     * @param list<array<string, mixed>> $tools
     */
    private function learnBudgetFrom(ContextExceededException $error, array $failedProjection, array $tools): int
    {
        $this->calibrate($error->nPromptTokens, $failedProjection, $tools);
        $measured = $this->requestTokens($failedProjection, $tools);
        $base = min($this->legBudget(), $measured);

        if ($error->nPromptTokens !== null && $error->nCtx !== null && $error->nPromptTokens > $error->nCtx) {
            $shrink = (int) ceil(($error->nPromptTokens - $error->nCtx) * (1 + self::CONTEXT_HEAL_SAFETY_MARGIN));
        } else {
            $shrink = (int) ceil($base * self::CONTEXT_HEAL_FALLBACK_SHRINK_FRACTION);
        }

        return max(1, $base - $shrink);
    }

    private function legBudget(): int
    {
        $budget = $this->learnedLegBudgetTokens > 0
            ? $this->learnedLegBudgetTokens
            : (int) floor($this->contextTokens * self::LEG_BUDGET_FRACTION);

        return min($budget, $this->contextTokens - $this->reservedOutputTokens());
    }

    /**
     * @param list<array<string, mixed>> $projection
     * @param list<array<string, mixed>> $tools
     */
    private function requestTokens(array $projection, array $tools): int
    {
        $estimate = $this->estimateProjectionTokens($projection) + $this->estimateToolsTokens($tools);

        return (int) ceil($estimate * $this->providerTokensPerEstimate);
    }

    /**
     * @param list<array<string, mixed>> $projection
     */
    private function estimateProjectionTokens(array $projection): int
    {
        $chars = 0;
        foreach ($projection as $message) {
            $encoded = json_encode($message, JSON_UNESCAPED_UNICODE);
            $chars += mb_strlen($encoded === false ? '' : $encoded);
        }

        return intdiv($chars, self::ESTIMATED_CHARS_PER_TOKEN);
    }

    /**
     * @param list<array<string, mixed>> $tools
     */
    private function estimateToolsTokens(array $tools): int
    {
        if ($tools === []) {
            return 0;
        }

        $encoded = json_encode($this->llm->toolsForRequest($tools), JSON_UNESCAPED_UNICODE);

        return intdiv(mb_strlen($encoded === false ? '' : $encoded), self::ESTIMATED_CHARS_PER_TOKEN);
    }

    private function log(string $message): void
    {
        $this->logger?->debug('[AgentOrchestrator] ' . $message);
    }
}
