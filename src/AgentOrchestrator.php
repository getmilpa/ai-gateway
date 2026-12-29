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

use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Gate\GatedToolCalls;
use Milpa\ToolRuntime\Rendering\RendererRegistry;
use Milpa\ToolRuntime\ToolResult;
use Psr\Log\LoggerInterface;

/**
 * Agentic tool-use loop: alternates between asking an {@see LlmService} for the
 * next step and executing any tool calls it requests via {@see GatedToolCalls},
 * until the LLM returns a final response or {@see self::$maxSteps} is reached.
 */
class AgentOrchestrator
{
    /** Sentinel returned when the loop exhausts its step ceiling without a final answer. */
    public const STEPS_EXHAUSTED = 'Error: Maximum agent steps reached.';

    /** A completed step cannot fit another request; only the caller may start a new bounded leg. */
    public const CONTEXT_BUDGET_EXHAUSTED = 'Error: Agent context budget exhausted.';

    /** Sentinel returned when a forced choice was not met or its recovery exhausted without growth. */
    public const PROGRESS_STALLED = 'Error: Agent progress stalled.';

    /** Sentinel returned when the epilogue's budget ran out after verified work closed. */
    public const EPILOGUE_EXHAUSTED = 'The work phase closed with its obligations verified by the house; '
        . 'the epilogue budget ended before the model gave its final answer.';

    /** Marker a post-notice answer starts with to declare framework-owned debt and end the leg. */
    public const HOUSE_DEBT_MARKER = 'HOUSE_DEBT:';

    /** Marker a post-notice answer starts with to drop the current hypothesis and continue. */
    public const ABANDON_MARKER = 'ABANDON:';

    private const DEGENERATE_ANSWER_NUDGE = 'You have just reasoned through this request at length '
        . 'but delivered an empty answer. State the answer you already reasoned out as plain message '
        . 'content now — no further reasoning, no tool calls.';

    private const OUTPUT_TRUNCATED_NUDGE = 'Your previous reply reached the output limit of %d tokens and was discarded. '
        . 'Nothing from it was executed. Send only one small section or one bounded tool call in this reply. '
        . 'Keep reasoning brief. Split large files across replies and wait for each result.';

    private LlmService $llm;
    private GatedToolCalls $mcpClient;
    private int $maxSteps;
    private ?LoggerInterface $logger;
    private ?PlanBoard $planBoard;
    private ?ToolContext $toolContext;
    private ?ToolResult $lastToolResult = null;
    private bool $lazyTools;
    private ?ProgressProbe $progressProbe;
    private ContextWindowBudget $budget;
    private ToolCallExecutor $toolExecutor;
    private ?RunTermination $termination = null;

    /** @var (\Closure(string, list<array<string, mixed>>): string)|null */
    private ?\Closure $systemPromptProjection = null;

    /** @var (\Closure(list<array<string, mixed>>): string)|null */
    private ?\Closure $trailingProjection = null;

    /** @var array<string, mixed>|null */
    private ?array $openingMove = null;

    /** @var (\Closure(string, array<string, mixed>, mixed): mixed)|null */
    private ?\Closure $continuation = null;

    /** @var (\Closure(string, array<string, mixed>, string): mixed)|null */
    private ?\Closure $unofferedCall = null;

    public function __construct(
        LlmService $llm,
        GatedToolCalls $mcpClient,
        int $maxSteps = 20,
        ?LoggerInterface $logger = null,
        ?RendererRegistry $rendererRegistry = null,
        ?PlanBoard $planBoard = null,
        bool $lazyTools = false,
        ?ProgressProbe $progressProbe = null,
        int $contextTokens = 0,
        private readonly ?AnswerJudge $answerJudge = null,
        ?int $outputTokens = null,
    ) {
        $this->budget = new ContextWindowBudget($llm, $contextTokens, $outputTokens, $logger);
        $this->toolExecutor = new ToolCallExecutor($mcpClient, $this->budget, $rendererRegistry, $lazyTools);
        $this->llm = $llm;
        $this->mcpClient = $mcpClient;
        $this->maxSteps = $maxSteps;
        $this->logger = $logger;
        $this->planBoard = $planBoard;
        $this->toolContext = null;
        $this->lazyTools = $lazyTools;
        $this->progressProbe = $progressProbe;
    }

    /**
     * Project this request's system instructions from the exact outgoing tool offer.
     *
     * @param (callable(string, list<array<string, mixed>>): string)|null $projection
     */
    public function setSystemPromptProjection(?callable $projection): self
    {
        $this->systemPromptProjection = $projection === null ? null : \Closure::fromCallable($projection);

        return $this;
    }

    /**
     * Project one trailing user-role message after the conversation from the outgoing tool offer.
     *
     * @param (callable(list<array<string, mixed>>): string)|null $projection
     */
    public function setTrailingProjection(?callable $projection): self
    {
        $this->trailingProjection = $projection === null ? null : \Closure::fromCallable($projection);

        return $this;
    }

    /** The latest base-loop exit; null before a run or while that run is in progress. */
    public function termination(): ?RunTermination
    {
        return $this->termination;
    }

    /**
     * Open the next run with tool calls the caller already holds, instead of asking the model.
     *
     * @param array<string, mixed>|null $assistantMessage
     *
     * @throws \InvalidArgumentException
     */
    public function setOpeningMove(?array $assistantMessage): self
    {
        ResponseHeuristics::validateOpeningMove($assistantMessage);
        $this->openingMove = $assistantMessage;

        return $this;
    }

    /**
     * Let the caller supply deterministic follow-up calls after each executed tool call.
     *
     * @param (callable(string, array<string, mixed>, mixed): mixed)|null $continuation
     */
    public function setContinuation(?callable $continuation): self
    {
        $this->continuation = $continuation === null ? null : \Closure::fromCallable($continuation);

        return $this;
    }

    /**
     * Notify the caller when the loop turns away a tool call absent from the step's catalogue.
     *
     * @param (callable(string, array<string, mixed>, string): mixed)|null $told
     */
    public function setUnofferedCall(?callable $told): self
    {
        $this->unofferedCall = $told === null ? null : \Closure::fromCallable($told);

        return $this;
    }

    /** Get the last ToolResult from tool execution. */
    public function getLastToolResult(): ?ToolResult
    {
        return $this->lastToolResult;
    }

    /** Set the tool context for channel-specific rendering. */
    public function setToolContext(ToolContext $ctx): self
    {
        $this->toolContext = $ctx;
        $this->mcpClient->setContext($ctx);

        return $this;
    }

    /**
     * Drive the agent loop until it returns a final answer or pauses on a gate.
     *
     * @param list<array<string, mixed>> $history prior turns, each a role/content message
     */
    public function run(string $prompt, string $systemPrompt = 'You are a helpful assistant.', array $history = [], ?callable $onStep = null): string
    {
        $this->termination = null;
        try {
            return $this->runLoop($prompt, $systemPrompt, $history, $onStep);
        } catch (\Throwable $error) {
            $this->termination = new RunTermination(match (true) {
                $error instanceof RunInterrupted => RunEnd::Interrupted,
                $error instanceof OutputTruncatedException => RunEnd::OutputTruncated,
                default => RunEnd::Failed,
            }, $error instanceof InputBudgetException ? $error->receipt() : null, cause: RunTermination::causeOf($error));

            throw $error;
        } finally {
            $this->openingMove = null;
        }
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    private function runLoop(string $prompt, string $systemPrompt, array $history, ?callable $onStep): string
    {
        $this->budget->resetLeg();

        $forceRefresh = false;
        if (str_starts_with(strtolower(trim($prompt)), '/force')) {
            $forceRefresh = true;
            $prompt = trim(substr(trim($prompt), 6));
            $history = [];
            $this->log('⚠️ FORCE REFRESH: History cleared, forcing tool usage.');
            $systemPrompt .= ' IMPORTANT: You must use tools to answer this request to ensure up-to-date data. Do not rely on previous context.';
        }

        if ($this->lazyTools) {
            $systemPrompt .= LazyToolCatalogue::SYSTEM_HINT;
        }

        $messages = [['role' => 'system', 'content' => $systemPrompt]];
        foreach ($history as $msg) {
            if (isset($msg['role']) && isset($msg['content'])) {
                $messages[] = ['role' => $msg['role'], 'content' => $msg['content']];
            }
        }
        $messages[] = ['role' => 'user', 'content' => $prompt];
        $this->log('Starting agent loop with ' . \count($messages) . ' messages');

        $usedToolNames = [];
        $unlockedTools = [];
        /** @var array{notice: string, receipt: array<string, mixed>, recovery?: 'pending'|'exhausted', complete?: bool, epilogue?: int}|null $pendingStall */
        $pendingStall = null;

        for ($i = 0; $i < $this->maxSteps; $i++) {
            $this->notifyStep($onStep, $i);

            $this->log("Step $i: Calling LLM...");
            $tools = $this->lazyTools
                ? LazyToolCatalogue::project($this->mcpClient->getToolSummaries(), $unlockedTools)
                : $this->mcpClient->getToolSummaries();
            $this->log("Step $i: tools on the table: " . \count($tools) . ' - ' . implode(', ', array_column($tools, 'name')));

            $noticeThisCall = $pendingStall;
            $pendingStall = ($noticeThisCall['recovery'] ?? null) === 'pending' ? $noticeThisCall : null;

            $unbounded = $this->buildStepProjection($messages, $systemPrompt, $tools, $noticeThisCall, $i);
            $projection = $this->budget->boundProjection($unbounded, $tools, $i);

            $contextReceipt = $i > 0 && $this->budget->refusesBeforeEgress()
                ? $this->budget->exceededInputBudget($tools, $projection)
                : null;
            if ($contextReceipt !== null) {
                return $this->finish(RunEnd::ContextBudgetExhausted, self::CONTEXT_BUDGET_EXHAUSTED, $contextReceipt + [
                    'completedSteps' => $i,
                    'progressReceipt' => $noticeThisCall['receipt'] ?? null,
                    'recovery' => $noticeThisCall['recovery'] ?? null,
                ]);
            }

            $reply = $this->requestModelReply($prompt, $tools, $projection, $unbounded, $noticeThisCall, $i);
            if ($reply['terminal'] !== null) {
                return $reply['terminal'];
            }
            $response = $reply['response'];
            $projection = $reply['projection'];

            $this->log("Step $i: LLM response - role=" . ($response['role'] ?? 'unknown')
                . ', has_content=' . (!empty($response['content']) ? 'yes' : 'no')
                . ', has_tool_calls=' . (isset($response['tool_calls']) ? \count($response['tool_calls']) : '0'));

            $messages[] = $response;

            if (isset($response['tool_calls']) && !empty($response['tool_calls'])) {
                $batch = $this->toolExecutor->executeBatch(
                    $response['tool_calls'],
                    $tools,
                    $messages,
                    $usedToolNames,
                    $unlockedTools,
                    $this->toolContext,
                    $this->continuation,
                    $this->tellOfAnUnofferedCall(...),
                    $this->log(...),
                    $i,
                    $reply['houseMove'],
                );
                if ($batch['lastResult'] !== null) {
                    $this->lastToolResult = $batch['lastResult'];
                }
                if ($batch['end'] !== null && $batch['answer'] !== null) {
                    return $this->finish($batch['end'], $batch['answer']);
                }
                if ($batch['continued'] !== []) {
                    $this->openingMove = ResponseHeuristics::buildContinuationMessage($batch['continued'], $i);
                }

                $pendingStall = ResponseHeuristics::consultProgressProbe($this->progressProbe, $i, $pendingStall, $this->log(...));
                $probeExit = $this->exitFromProgressState($pendingStall, $i);
                if ($probeExit !== null) {
                    return $probeExit;
                }

                continue;
            }

            $finalExit = $this->handleFinalAnswer(
                $response,
                $prompt,
                $tools,
                $projection,
                $messages,
                $usedToolNames,
                $forceRefresh,
                $noticeThisCall,
                $pendingStall,
                $i,
            );
            if ($finalExit !== null) {
                return $finalExit;
            }
        }

        $this->log("Max steps ($this->maxSteps) reached");

        return $this->finish(RunEnd::StepsExhausted, self::STEPS_EXHAUSTED);
    }

    private function notifyStep(?callable $onStep, int $step): void
    {
        if ($onStep === null) {
            return;
        }
        try {
            $onStep($step, 'processing');
        } catch (RunInterrupted $e) {
            $this->log("Step $step: interrupted by the surface");

            throw $e;
        } catch (\Throwable $e) {
            $this->log("Step $step: onStep callback error: " . $e->getMessage());
        }
    }

    /**
     * @param list<array<string, mixed>>                                                                                                   $messages
     * @param list<array<string, mixed>>                                                                                                   $tools
     * @param array{notice: string, receipt: array<string, mixed>, recovery?: 'pending'|'exhausted', complete?: bool, epilogue?: int}|null $noticeThisCall
     *
     * @return list<array<string, mixed>>
     */
    private function buildStepProjection(
        array $messages,
        string $systemPrompt,
        array $tools,
        ?array $noticeThisCall,
        int $step,
    ): array {
        $projection = $messages;
        if ($this->systemPromptProjection !== null) {
            $projection[0]['content'] = ($this->systemPromptProjection)($systemPrompt, $tools);
        }

        $plan = $this->planBoard?->current();
        if ($plan !== null && trim($plan) !== '') {
            $projection[] = ['role' => 'system', 'content' => $plan];
            $this->log("Step $step: plan reprojected (" . \strlen($plan) . ' bytes)');
        }

        $trailing = $this->trailingProjection !== null ? ($this->trailingProjection)($tools) : '';
        if ($trailing !== '') {
            $projection[] = ['role' => 'user', 'content' => $trailing];
        }

        if ($noticeThisCall !== null) {
            $projection[] = ['role' => 'user', 'content' => $noticeThisCall['notice']];
            $this->log("Step $step: stall notice injected — the next answer faces the forced choice");
        }

        return $projection;
    }

    /**
     * @param list<array<string, mixed>>                                                                                                   $tools
     * @param list<array<string, mixed>>                                                                                                   $projection
     * @param list<array<string, mixed>>                                                                                                   $unbounded
     * @param array{notice: string, receipt: array<string, mixed>, recovery?: 'pending'|'exhausted', complete?: bool, epilogue?: int}|null $noticeThisCall
     *
     * @return array{response: array<string, mixed>, projection: list<array<string, mixed>>, terminal: ?string, houseMove: bool}
     */
    private function requestModelReply(
        string $prompt,
        array $tools,
        array $projection,
        array $unbounded,
        ?array $noticeThisCall,
        int &$step,
    ): array {
        $response = $this->openingMove;
        $this->openingMove = null;
        if ($response !== null) {
            return ['response' => $response, 'projection' => $projection, 'terminal' => null, 'houseMove' => true];
        }

        try {
            try {
                $spentRetry = false;
                $response = $this->generateOrRetryTruncated($prompt, $tools, $projection, $step, $step + 1 < $this->maxSteps, $spentRetry);
                if ($spentRetry) {
                    ++$step;
                }
            } catch (ContextExceededException $overflow) {
                if ($this->budget->contextTokens() <= 0) {
                    throw $overflow;
                }
                $healed = $this->budget->healContextOverflow(
                    $overflow,
                    $prompt,
                    $projection,
                    $tools,
                    $unbounded,
                    $step,
                    $this->generateResponse(...),
                );
                if ($healed === null) {
                    if ($step === 0) {
                        throw $overflow;
                    }

                    $reserve = $this->budget->reservedOutputTokens();

                    return [
                        'response' => [],
                        'projection' => $projection,
                        'terminal' => $this->finish(RunEnd::ContextBudgetExhausted, self::CONTEXT_BUDGET_EXHAUSTED, [
                            'source' => 'provider_measured',
                            'providerPromptTokens' => $overflow->nPromptTokens,
                            'contextTokens' => $this->budget->contextTokens(),
                            'outputTokens' => $reserve,
                            'inputLimitTokens' => $this->budget->contextTokens() - $reserve,
                            'completedSteps' => $step,
                            'progressReceipt' => $noticeThisCall['receipt'] ?? null,
                            'recovery' => $noticeThisCall['recovery'] ?? null,
                        ]),
                        'houseMove' => false,
                    ];
                }
                [$response, $projection] = $healed;
            }
        } catch (InputBudgetExceededException $budget) {
            if ($step === 0
                || $budget->contextTokens !== $this->budget->contextTokens()
                || $budget->outputTokens !== ($this->budget->declaredOutputTokens() ?? ContextWindowBudget::DEFAULT_OUTPUT_TOKENS)) {
                throw $budget;
            }

            return [
                'response' => [],
                'projection' => $projection,
                'terminal' => $this->finish(RunEnd::ContextBudgetExhausted, self::CONTEXT_BUDGET_EXHAUSTED, $budget->receipt() + [
                    'completedSteps' => $step,
                    'progressReceipt' => $noticeThisCall['receipt'] ?? null,
                    'recovery' => $noticeThisCall['recovery'] ?? null,
                ]),
                'houseMove' => false,
            ];
        }

        $this->budget->calibrateFromLastUsage($projection, $tools);

        return ['response' => $response, 'projection' => $projection, 'terminal' => null, 'houseMove' => false];
    }

    /**
     * @param array<string, mixed>                                                                                                         $response
     * @param list<array<string, mixed>>                                                                                                   $tools
     * @param list<array<string, mixed>>                                                                                                   $projection
     * @param list<array<string, mixed>>                                                                                                   $messages
     * @param list<string>                                                                                                                 $usedToolNames
     * @param array{notice: string, receipt: array<string, mixed>, recovery?: 'pending'|'exhausted', complete?: bool, epilogue?: int}|null $noticeThisCall
     * @param array{notice: string, receipt: array<string, mixed>, recovery?: 'pending'|'exhausted', complete?: bool, epilogue?: int}|null $pendingStall
     */
    private function handleFinalAnswer(
        array $response,
        string $prompt,
        array $tools,
        array $projection,
        array &$messages,
        array $usedToolNames,
        bool $forceRefresh,
        ?array $noticeThisCall,
        ?array &$pendingStall,
        int $step,
    ): ?string {
        $this->log("Step $step: Final response (no tool calls)");
        $finalResponse = $response['content'] ?? '';

        $recoveryMarker = $noticeThisCall !== null && \is_string($finalResponse)
            && (str_starts_with(trim($finalResponse), self::HOUSE_DEBT_MARKER)
                || str_starts_with(trim($finalResponse), self::ABANDON_MARKER));
        if ($this->answerJudge !== null && !$recoveryMarker) {
            $judged = ResponseHeuristics::judgeAnswer($this->answerJudge, \is_string($finalResponse) ? $finalResponse : '');

            return $this->finish($judged['end'], $judged['answer'], $noticeThisCall['receipt'] ?? null, $judged['verdict']);
        }

        if ($noticeThisCall !== null) {
            $declared = trim(\is_string($finalResponse) ? $finalResponse : '');
            if (str_starts_with($declared, self::HOUSE_DEBT_MARKER)) {
                $this->log("Step $step: HOUSE_DEBT declared — the leg ends, the caller records it");

                return $this->finish(RunEnd::HouseDebt, \is_string($finalResponse) ? $finalResponse : $declared);
            }
            if (str_starts_with($declared, self::ABANDON_MARKER)) {
                $this->log("Step $step: hypothesis abandoned — the loop continues");
                $pendingStall = ResponseHeuristics::consultProgressProbe($this->progressProbe, $step, $pendingStall, $this->log(...));

                return $this->exitFromProgressState($pendingStall, $step);
            }
            if (($noticeThisCall['complete'] ?? false) !== true) {
                $this->log("Step $step: post-notice answer took none of the forced options — leg ends stalled");

                return $this->stalledResult($noticeThisCall);
            }
            $this->log("Step $step: post-notice answer with the recorded work complete — a final answer");
        }

        if (ResponseHeuristics::isDegenerateAnswer($response)) {
            $finalResponse = $this->retryDegenerateAnswer($response, $finalResponse, $prompt, $tools, $projection, $messages, $step);
        }

        if (ResponseHeuristics::looksLikeAnUnparsedToolCall($finalResponse)) {
            $this->log("Step {$step}: respuesta descartada — trae una llamada sin parsear");

            return $this->finish(
                RunEnd::InvalidResponse,
                'El modelo intentó llamar una herramienta y la escribió como texto en vez de usar '
                    . "el canal de llamadas, así que **no se ejecutó nada**. Nada cambió en esta app.\n\n"
                    . "Lo que devolvió, tal cual:\n\n```\n" . trim($finalResponse) . "\n```",
            );
        }

        if (!empty($usedToolNames) || $forceRefresh) {
            $finalResponse = '🔧 ' . $finalResponse;
        }

        return $this->finish(RunEnd::FinalAnswer, $finalResponse);
    }

    /**
     * @param array<string, mixed>       $response
     * @param list<array<string, mixed>> $tools
     * @param list<array<string, mixed>> $projection
     * @param list<array<string, mixed>> $messages
     */
    private function retryDegenerateAnswer(
        array $response,
        string $finalResponse,
        string $prompt,
        array $tools,
        array $projection,
        array &$messages,
        int $step,
    ): string {
        $this->log(sprintf(
            'Step %d: degenerate answer (content=%d chars trimmed, reasoning=%d chars, no tool calls) — one guided retry',
            $step,
            mb_strlen(trim($finalResponse)),
            mb_strlen((string) ($response['reasoning_content'] ?? '')),
        ));

        $retryMessages = $projection;
        $retryMessages[] = ['role' => 'system', 'content' => self::DEGENERATE_ANSWER_NUDGE];

        try {
            $retry = $this->generateResponse($prompt, $tools, $retryMessages);
        } catch (OutputTruncatedException|InputBudgetException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->log("Step $step: guided retry failed ({$e->getMessage()}) — the original answer stands");

            return $finalResponse;
        }

        $retryContent = $retry['content'] ?? '';
        if (ResponseHeuristics::isSubstantialContent($retryContent)) {
            $this->log("Step $step: guided retry recovered a substantial answer");
            $messages[] = $retry;

            return (string) $retryContent;
        }

        $this->log("Step $step: guided retry also degenerate — the original answer stands, degeneration surfaced");

        return $finalResponse;
    }

    /**
     * @param list<array<string, mixed>> $tools
     * @param list<array<string, mixed>> $messages
     *
     * @return array<string, mixed>
     */
    private function generateResponse(string $prompt, array $tools, array $messages): array
    {
        if ($this->budget->refusesBeforeEgress() && $this->budget->exceededInputBudget($tools, $messages) !== null) {
            throw new \LengthException('The estimated input leaves no room for the declared output budget.');
        }

        return $this->llm->generateResponse($prompt, $tools, $messages, $this->budget->reservedOutputTokens());
    }

    /**
     * @param list<array<string, mixed>> $tools
     * @param list<array<string, mixed>> $messages
     *
     * @return array<string, mixed>
     */
    private function generateOrRetryTruncated(
        string $prompt,
        array $tools,
        array $messages,
        int $step,
        bool $mayRetry = true,
        bool &$retried = false,
    ): array {
        $retried = false;
        try {
            return $this->generateResponse($prompt, $tools, $messages);
        } catch (OutputTruncatedException $cut) {
            if (!$mayRetry) {
                $last = new OutputTruncatedException($cut->provider, $cut->maxTokens, $cut->stopReason, lastStep: $step + 1);
                $this->log("Final step {$last->lastStep}/{$this->maxSteps} reached the output limit of {$last->maxTokens} tokens. No retry remains.");

                throw $last;
            }
            $this->budget->calibrateFromLastUsage($messages, $tools);
            $retry = [...$messages, ['role' => 'user', 'content' => sprintf(self::OUTPUT_TRUNCATED_NUDGE, $cut->maxTokens)]];
            $limit = $this->budget->truncationRetryOutputTokens($tools, $retry);
            $this->log("Step $step: reply cut at {$cut->maxTokens} output tokens — one shortened retry with a limit of $limit");

            try {
                $response = $this->llm->generateResponse($prompt, $tools, $retry, $limit);
                $retried = true;

                return $response;
            } catch (OutputTruncatedException $again) {
                $this->log("Step $step: the retry was cut too — the leg ends");

                throw new OutputTruncatedException($again->provider, $again->maxTokens, $again->stopReason, retried: true);
            }
        }
    }

    /**
     * @param array{notice: string, receipt: array<string, mixed>, recovery?: 'pending'|'exhausted', complete?: bool, epilogue?: int}|null $pendingStall
     */
    private function exitFromProgressState(?array $pendingStall, int $step): ?string
    {
        if (($pendingStall['epilogue'] ?? null) === 0) {
            $this->log("Step $step: the epilogue's budget is spent — the leg ends (0477)");

            return $this->finish(RunEnd::EpilogueExhausted, self::EPILOGUE_EXHAUSTED);
        }
        if (($pendingStall['recovery'] ?? null) === 'exhausted') {
            return $this->stalledResult($pendingStall);
        }

        return null;
    }

    private function tellOfAnUnofferedCall(string $tool, mixed $rawArguments, string $answer): void
    {
        if ($this->unofferedCall === null) {
            return;
        }
        $arguments = \is_string($rawArguments) ? json_decode($rawArguments, true) : $rawArguments;
        try {
            ($this->unofferedCall)($tool, \is_array($arguments) ? $arguments : [], $answer);
        } catch (\Throwable) {
            // Being told must not alter or interrupt the loop.
        }
    }

    /**
     * @param array<string, mixed>|null $receipt
     */
    private function finish(RunEnd $reason, string $answer, ?array $receipt = null, ?AnswerVerdict $answerVerdict = null): string
    {
        $this->termination = new RunTermination($reason, $receipt, $answerVerdict);

        return $answer;
    }

    /**
     * @param array{notice: string, receipt: array<string, mixed>, recovery?: 'pending'|'exhausted', complete?: bool, epilogue?: int} $stall
     */
    private function stalledResult(array $stall): string
    {
        return $this->finish(RunEnd::ProgressStalled, self::PROGRESS_STALLED . "\n" . json_encode(
            ['receipt' => $stall['receipt']],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ), $stall['receipt']);
    }

    private function log(string $message): void
    {
        $this->logger?->debug('[AgentOrchestrator] ' . $message);
    }
}
