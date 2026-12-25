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

/**
 * Stateless guardrails and message builders shared by {@see AgentOrchestrator}:
 * unparsed tool-call detection, degenerate-answer detection, opening/continuation move
 * validation, progress-probe consultation, and judged-answer evaluation.
 */
final class ResponseHeuristics
{
    /** Minimum trimmed characters for a final answer to count as substantial. */
    public const DEGENERATE_CONTENT_MIN_CHARS = 16;

    /** Minimum reasoning length required before a terse reply triggers a guided retry. */
    public const DEGENERATE_REASONING_MIN_CHARS = 4000;

    /**
     * Detect literal tool-call markup emitted as prose instead of through the structured
     * `tool_calls` channel.
     */
    public static function looksLikeAnUnparsedToolCall(string $text): bool
    {
        foreach (['<function=', '<tool_call', '</tool_call', '<|tool_call', '<invoke name='] as $marker) {
            if (str_contains($text, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detect the measured degeneration where a model spends thousands of characters
     * reasoning and returns near-empty content with zero tool calls.
     *
     * @param array<string, mixed> $response
     */
    public static function isDegenerateAnswer(array $response): bool
    {
        if (!empty($response['tool_calls'])) {
            return false;
        }

        if (self::isSubstantialContent($response['content'] ?? '')) {
            return false;
        }

        $reasoning = $response['reasoning_content'] ?? '';

        return \is_string($reasoning) && mb_strlen($reasoning) >= self::DEGENERATE_REASONING_MIN_CHARS;
    }

    /** Whether a response content string meets the non-degenerate minimum length. */
    public static function isSubstantialContent(mixed $content): bool
    {
        return \is_string($content) && mb_strlen(trim($content)) >= self::DEGENERATE_CONTENT_MIN_CHARS;
    }

    /**
     * Validate a caller-supplied opening move: role `assistant`, empty content, and a
     * non-empty list of well-formed function calls with JSON-object arguments.
     *
     * @param array<string, mixed>|null $assistantMessage
     *
     * @throws \InvalidArgumentException
     */
    public static function validateOpeningMove(?array $assistantMessage): void
    {
        if ($assistantMessage === null) {
            return;
        }

        $calls = $assistantMessage['tool_calls'] ?? null;
        $wellFormed = ($assistantMessage['role'] ?? null) === 'assistant'
            && \in_array($assistantMessage['content'] ?? '', ['', null], true)
            && \is_array($calls) && $calls !== [] && array_is_list($calls);

        foreach ($wellFormed ? $calls : [] as $call) {
            $function = \is_array($call) ? ($call['function'] ?? null) : null;
            $wellFormed = $wellFormed && \is_array($function) && \is_string($call['id'] ?? null) && $call['id'] !== ''
                && \is_string($function['name'] ?? null) && $function['name'] !== ''
                && \is_string($function['arguments'] ?? null) && \is_array(json_decode($function['arguments'], true));
        }

        if (!$wellFormed) {
            throw new \InvalidArgumentException('An opening move is tool calls its caller holds, with their arguments as JSON text, and no words.');
        }
    }

    /**
     * Build the synthetic assistant message played as the next step from continuation calls.
     *
     * @param list<mixed> $calls
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException
     */
    public static function buildContinuationMessage(array $calls, int $step): array
    {
        $toolCalls = [];
        foreach ($calls as $n => $call) {
            if (!\is_array($call) || !\is_string($call['name'] ?? null) || $call['name'] === '' || !\is_array($call['arguments'] ?? null)) {
                throw new \InvalidArgumentException('A continuation answers with tool calls — a name and its arguments — or nothing.');
            }
            $toolCalls[] = [
                'id' => "continued-{$step}-{$n}",
                'type' => 'function',
                'function' => [
                    'name' => $call['name'],
                    'arguments' => (string) json_encode(
                        $call['arguments'] === [] ? new \stdClass() : $call['arguments'],
                        \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE,
                    ),
                ],
            ];
        }

        return ['role' => 'assistant', 'content' => '', 'tool_calls' => $toolCalls];
    }

    /**
     * Consult an optional {@see ProgressProbe} after a completed step, retaining an explicit
     * pending recovery across absent or failed observations.
     *
     * @param array{notice: string, receipt: array<string, mixed>, recovery?: 'pending'|'exhausted', complete?: bool, epilogue?: int}|null $pending
     * @param \Closure(string): void                                                                                                       $log
     *
     * @return array{notice: string, receipt: array<string, mixed>, recovery?: 'pending'|'exhausted', complete?: bool, epilogue?: int}|null
     */
    public static function consultProgressProbe(
        ?ProgressProbe $probe,
        int $step,
        ?array $pending,
        \Closure $log,
    ): ?array {
        $fallback = ($pending['recovery'] ?? null) === 'pending' ? $pending : null;
        if ($probe === null) {
            return $fallback;
        }

        try {
            $answer = $probe->afterStep($step);
        } catch (\Throwable $e) {
            $log("Step $step: progress probe failed ({$e->getMessage()}) — treated as no opinion");

            return $fallback;
        }

        if ($answer !== null && \is_int($answer['epilogue'] ?? null)) {
            if ($answer['epilogue'] <= 0) {
                return ['notice' => '', 'receipt' => $answer['receipt'], 'epilogue' => 0];
            }

            return trim($answer['notice']) === ''
                ? null
                : ['notice' => $answer['notice'], 'receipt' => $answer['receipt'], 'complete' => true, 'epilogue' => $answer['epilogue']];
        }

        if ($answer !== null && ($answer['recovery'] ?? null) === 'recovered' && $answer['stalled'] === false) {
            return null;
        }
        if ($answer === null || $answer['stalled'] !== true || trim($answer['notice']) === '') {
            return $fallback;
        }

        $state = match ($answer['recovery'] ?? null) {
            'pending' => ['recovery' => 'pending'],
            'exhausted' => ['recovery' => 'exhausted'],
            default => [],
        };

        if (($answer['complete'] ?? false) === true) {
            $state['complete'] = true;
        }

        return ['notice' => $answer['notice'], 'receipt' => $answer['receipt']] + $state;
    }

    /**
     * Judge one candidate answer through an {@see AnswerJudge}, converting unexpected
     * failures or mismatched hashes into an explicit `indeterminate` verdict.
     *
     * @return array{end: RunEnd, answer: string, verdict: AnswerVerdict}
     */
    public static function judgeAnswer(AnswerJudge $judge, string $candidate): array
    {
        $hash = hash('sha256', $candidate);
        try {
            $verdict = $judge->judge($candidate);
            if ($verdict->candidateSha256 !== $hash) {
                throw new \UnexpectedValueException('The answer judge returned a verdict for another candidate.');
            }
        } catch (RunInterrupted $e) {
            throw $e;
        } catch (\Throwable) {
            $verdict = new AnswerVerdict('indeterminate', $hash, 'judge_unavailable');
        }

        return match ($verdict->status) {
            'accepted' => ['end' => RunEnd::FinalAnswer, 'answer' => $candidate, 'verdict' => $verdict],
            'rejected' => ['end' => RunEnd::AnswerRejected, 'answer' => 'Answer delivery rejected.', 'verdict' => $verdict],
            default => ['end' => RunEnd::AnswerIndeterminate, 'answer' => 'Answer delivery could not be verified.', 'verdict' => $verdict],
        };
    }
}
