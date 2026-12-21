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
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Gate\GatedToolCalls;
use Milpa\ToolRuntime\Contracts\ResultBudget;
use Milpa\ToolRuntime\Gate\ToolCallRefused;
use Milpa\ToolRuntime\Rendering\RendererRegistry;
use Milpa\ToolRuntime\ToolResult;

/**
 * Agentic tool-use loop: alternates between asking an {@see LlmService} for the
 * next step and executing any tool calls it requests via {@see McpClientService},
 * until the LLM returns a final response or {@see self::$maxSteps} is reached.
 */
class AgentOrchestrator
{
    /**
     * Lo que devuelve una vuelta que se quedó sin pasos.
     *
     * No es una respuesta y no debe pintarse como tal. Es pública para que la superficie la reconozca
     * sin repetir el literal.
     */
    public const STEPS_EXHAUSTED = 'Error: Maximum agent steps reached.';

    /** A completed step cannot fit another request; only the caller may start a new bounded leg. */
    public const CONTEXT_BUDGET_EXHAUSTED = 'Error: Agent context budget exhausted.';

    /**
     * What a leg returns when the forced choice was not met or its measured recovery exhausted
     * without growth (greenhouse decisions/0185 and 0343). Preparation alone is not completion;
     * {@see self::HOUSE_DEBT_MARKER} and {@see self::ABANDON_MARKER} retain their explicit exits.
     *
     * Like {@see self::STEPS_EXHAUSTED}, it is not an answer and must not be painted as one; it is
     * public so a surface recognizes it without repeating the literal. The line after the sentinel
     * carries the probe's receipt as JSON, so the caller can surface WHY the leg ended instead of
     * re-deriving it.
     */
    public const PROGRESS_STALLED = 'Error: Agent progress stalled.';

    /**
     * What a leg answers when the epilogue's budget ran out before a final answer (greenhouse 0477). It
     * states only what the house verified — the work phase closed — and never stands in for the answer.
     */
    public const EPILOGUE_EXHAUSTED = 'The work phase closed with its obligations verified by the house; '
        . 'the epilogue budget ended before the model gave its final answer.';

    /**
     * The marker a post-notice answer starts with to declare framework-owned debt and end the leg —
     * the content returns verbatim, and the CALLER records the debt (option B of the forced choice).
     */
    public const HOUSE_DEBT_MARKER = 'HOUSE_DEBT:';

    /**
     * The marker a post-notice answer starts with to drop the current hypothesis and keep working —
     * the turn stays in history and the loop continues (option D of the forced choice).
     */
    public const ABANDON_MARKER = 'ABANDON:';

    /**
     * The per-result budget that a single tool result may contribute to the model's context inside
     * ONE agentic turn — the inner-loop counterpart of `Session::MAX_TOOL_RESULT`, which bounds
     * results only in the CROSS-TURN history. Without it, a self-inspection op that returns a large
     * dump (`agent_observe` measured at ~53K tokens, greenhouse evidence/0440) is fed back verbatim
     * and overflows a small-window model in a single step — before any history compaction can apply.
     * The FULL result still reaches the session log through the channel observer; this bounds only
     * what returns to the window (greenhouse decisions/0040: the window derives from consequence,
     * not the raw). A generous default: big enough for a real file read or listing, small enough that
     * no one result can dominate a 32K window.
     *
     * This is now the CEILING, not the budget: {@see toolResultBudget()} derives the real one from the
     * declared window and can only come in UNDER this. See that method for why it never goes over.
     */
    private const MAX_TOOL_RESULT_CHARS = 8000;

    /**
     * The fraction of the declared context window one outgoing call may occupy. The rest stays
     * free for the completion and provider overhead — the measured death (greenhouse fixture
     * series, run 8) left the model an 88-token completion at 31.4k of a 32,768 window, so the
     * budget must land the projection well short of the wall, not at it.
     */
    private const LEG_BUDGET_FRACTION = 0.75;

    /**
     * The output limit the gateway REQUESTS when the caller declared none — the same 4096
     * {@see LlmService::generateResponse()} has always sent. Since greenhouse decisions/0514 it is
     * also the reserve the input budget keeps: evidence/1036 measured a house that asked for 4096
     * output tokens while budgeting its input as if the output needed no room, and sent 49,582 and
     * 50,772 tokens into a 49,152 window.
     */
    private const DEFAULT_OUTPUT_TOKENS = 4096;

    /**
     * The newest tool results that never elide — the model's working set. Everything it is
     * actively reasoning about rides in full; only results older than these are candidates.
     */
    private const KEEP_RECENT_RESULTS = 4;

    /**
     * The chars-per-token heuristic the projection estimator shares with the rest of the family:
     * the same ruler {@see boundToolResult}'s sizing was calibrated against (~4 chars ≈ 1 token
     * for the models measured).
     */
    private const ESTIMATED_CHARS_PER_TOKEN = 4;

    /**
     * How many times ONE call may heal an exceed-context 400 before the error surfaces verbatim
     * (honest surrender). Two is enough for a lying estimate plus a lying margin; more would be
     * the loop arguing with the provider about arithmetic the provider settles.
     */
    private const MAX_CONTEXT_HEALS = 2;

    /**
     * The safety margin applied over the provider's measured overage when the leg budget shrinks:
     * the overage says how far past the wall the request landed BY THE PROVIDER'S RULER, and the
     * chars/4 estimate that overshot once will overshoot again, so the shrink overshoots the
     * overage by this fraction to land the retry clear of the wall, not at it.
     */
    private const CONTEXT_HEAL_SAFETY_MARGIN = 0.15;

    /**
     * The conservative shrink used when the provider named NO numbers (an exceed-context body
     * without `n_prompt_tokens`/`n_ctx`): a quarter of the working budget — deep enough that two
     * bounded heals cover a badly lying estimate, never a fabricated «measured» overage.
     */
    private const CONTEXT_HEAL_FALLBACK_SHRINK_FRACTION = 0.25;

    /**
     * A final answer whose TRIMMED content is shorter than this counts as no answer at all.
     * Calibrated to the measured failure (the model answered one token, "🔧 ") while staying
     * far below any legitimately terse reply a human would accept as an answer.
     */
    private const DEGENERATE_CONTENT_MIN_CHARS = 16;

    /**
     * The guard only fires when the model REASONED at least this many characters — proof the
     * answer exists and was spent on reasoning instead of delivered. Measured: 47591 chars of
     * reasoning against a one-token answer (greenhouse SEQ-308, twice in one session). A terse
     * answer with little or no reasoning is a terse answer, not a degeneration.
     */
    private const DEGENERATE_REASONING_MIN_CHARS = 4000;

    /**
     * The one guided-retry instruction: the model already did the work — this asks it to hand
     * the result over as content, and nothing else.
     */
    private const DEGENERATE_ANSWER_NUDGE = 'You have just reasoned through this request at length '
        . 'but delivered an empty answer. State the answer you already reasoned out as plain message '
        . 'content now — no further reasoning, no tool calls.';

    /**
     * The line the ONE retry of a truncated reply carries (greenhouse decisions/0542). `%d` is the limit the cut
     * reply hit. It rides a user-role message: qwen's template rejects a system message that is not first (0185).
     */
    private const OUTPUT_TRUNCATED_NUDGE = 'Your previous reply reached the output limit of %d tokens and was discarded. '
        . 'Nothing from it was executed. Send only one small section or one bounded tool call in this reply. '
        . 'Keep reasoning brief. Split large files across replies and wait for each result.';

    private LlmService $llm;
    private GatedToolCalls $mcpClient;
    private int $maxSteps;
    private ?LoggerInterface $logger;
    private ?RendererRegistry $rendererRegistry;
    private ?PlanBoard $planBoard;
    private ?ToolContext $toolContext;
    private ?ToolResult $lastToolResult = null;

    /** @var (\Closure(string, list<array<string, mixed>>): string)|null */
    private ?\Closure $systemPromptProjection = null;

    /**
     * Project this request's system instructions from the exact outgoing tool offer.
     * The base prompt and conversation stay unchanged; null preserves the legacy path.
     * Projection failures surface before contacting the model (greenhouse0867).
     *
     * @param (callable(string, list<array<string, mixed>>): string)|null $projection
     */
    public function setSystemPromptProjection(?callable $projection): self
    {
        $this->systemPromptProjection = $projection === null ? null : \Closure::fromCallable($projection);
        return $this;
    }

    /** @var (\Closure(list<array<string, mixed>>): string)|null */
    private ?\Closure $trailingProjection = null;

    /**
     * Project one message AFTER the conversation, for this request only, from the exact outgoing tool offer.
     *
     * For what a caller must tell the model and GROWS during a run. Written into the system prompt, such text
     * changes what comes BEFORE the conversation, so no request is a prefix of the next and the provider reads
     * the whole prompt again on every step (greenhouse evidence/1109: 13 cold calls of 19). After the
     * conversation, each request prolongs the one before. It rides as a user-role message — provider chat
     * templates reject a system message that is not at the beginning — it is never accumulated into the
     * history, and an empty string adds nothing. Null preserves the legacy path; a projection that fails
     * surfaces before contacting the model.
     *
     * @param (callable(list<array<string, mixed>>): string)|null $projection
     */
    public function setTrailingProjection(?callable $projection): self
    {
        $this->trailingProjection = $projection === null ? null : \Closure::fromCallable($projection);

        return $this;
    }

    private ?RunTermination $termination = null;

    /** The latest base-loop exit; null before a run or while that run is in progress. */
    public function termination(): ?RunTermination
    {
        return $this->termination;
    }

    /** Record the actual exit branch without changing the existing string result.
     * @param array<string, mixed>|null $receipt the progress producer's original receipt
     */
    private function finish(RunEnd $reason, string $answer, ?array $receipt = null, ?AnswerVerdict $answerVerdict = null): string
    {
        $this->termination = new RunTermination($reason, $receipt, $answerVerdict);
        return $answer;
    }

    /** End one judged answer without retries, presentation prefixes or altered progress.
     * @param array<string,mixed>|null $receipt the original pending progress receipt
     */
    private function judgeAnswer(AnswerJudge $judge, string $candidate, ?array $receipt): string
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
            'accepted' => $this->finish(RunEnd::FinalAnswer, $candidate, $receipt, $verdict),
            'rejected' => $this->finish(RunEnd::AnswerRejected, 'Answer delivery rejected.', $receipt, $verdict),
            default => $this->finish(RunEnd::AnswerIndeterminate, 'Answer delivery could not be verified.', $receipt, $verdict),
        };
    }

    /** Whether the toolbox serves tool schemas on demand (small-window models) instead of inlining all. */
    private bool $lazyTools;

    /** The caller's semantic-progress observer, or `null` for the byte-identical default path. */
    private ?ProgressProbe $progressProbe;

    /**
     * The model's declared context window in tokens, or `0` for the byte-identical unbounded
     * default. When declared, each outgoing call's projection is bounded to
     * {@see LEG_BUDGET_FRACTION} of it (greenhouse fixture series, run 8).
     */
    private int $contextTokens;

    /**
     * The LEG-STICKY budget a heal learned from the provider's own exceed-context numbers, in
     * tokens — `0` until a heal happens. Reset at the start of every leg ({@see run()}): the
     * provider taught the real estimate-to-token ratio once for THIS climb, so every later call
     * of the leg projects under it instead of re-learning it per call; the next leg starts fresh
     * from {@see LEG_BUDGET_FRACTION}.
     */
    private int $learnedLegBudgetTokens = 0;

    /**
     * Provider tokens per estimated token — the chars/{@see ESTIMATED_CHARS_PER_TOKEN} ruler
     * calibrated against the provider's OWN count (greenhouse decisions/0514). `1.0` until the
     * provider reports a count this leg; then the largest ratio seen so far: it can only tighten.
     * evidence/1036 measured the uncalibrated ruler under-counting a qwen request by a third, so a
     * projection «within budget» by the estimate reached 48.7k of a 49,152 window. Reset per leg,
     * like {@see learnedLegBudgetTokens}.
     */
    private float $providerTokensPerEstimate = 1.0;

    /**
     * Whether the provider reported a count this leg. Until it does, an UNDECLARED output limit
     * refuses nothing before egress: an uncalibrated estimate is a guess, and a guess that refuses
     * a request the provider would take is a new failure, not a fix. A declared limit refuses as it
     * always has. Reset per leg.
     */
    private bool $rulerCalibrated = false;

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
        private readonly ?int $outputTokens = null,
    ) {
        if ($outputTokens !== null && ($outputTokens < 1 || ($contextTokens > 0 && $outputTokens >= $contextTokens))) {
            throw new \InvalidArgumentException('outputTokens must be positive and smaller than a known context window.');
        }
        $this->llm = $llm;
        $this->mcpClient = $mcpClient;
        $this->maxSteps = $maxSteps;
        $this->logger = $logger;
        $this->rendererRegistry = $rendererRegistry;
        $this->planBoard = $planBoard;
        $this->toolContext = null;
        $this->lazyTools = $lazyTools;
        $this->progressProbe = $progressProbe;
        $this->contextTokens = $contextTokens;
    }

    /** @var array<string, mixed>|null */
    private ?array $openingMove = null;

    /**
     * Open the next run with tool calls the caller already holds, instead of asking the model for them.
     *
     * For a call the caller knows deterministically: the one it recorded, that was refused, and whose refusal a
     * person has since lifted. The loop takes the message as the reply to its first step WITHOUT contacting the
     * provider; the calls then go through the same executor as any other — gate, recording, budget — the step
     * counts against the ceiling, and the model reads the call and its result as its own conversation on the
     * next step. It is played once. Null withdraws it.
     *
     * An opening move is tool calls and nothing else: words are never put in the model's mouth.
     *
     * @param array<string, mixed>|null $assistantMessage `role: assistant`, empty `content`, and `tool_calls`
     *                                                    in the provider's shape (id, function.name, function.arguments as JSON text)
     *
     * @throws \InvalidArgumentException when the message carries content, no call, or a malformed call
     */
    public function setOpeningMove(?array $assistantMessage): self
    {
        if ($assistantMessage !== null) {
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
        $this->openingMove = $assistantMessage;

        return $this;
    }

    /** @var (\Closure(string, array<string, mixed>, mixed): mixed)|null */
    private ?\Closure $continuation = null;

    /**
     * Let the caller play the calls that follow deterministically from a tool call, instead of asking the model.
     *
     * After every tool call that ran, the continuation is asked with the tool, its arguments and what it
     * answered. It answers null, or a list of `{name, arguments}` calls that follow from it — the promotion of
     * a verified trial of an operation its house applies, say. The loop plays them as its NEXT STEP without
     * contacting the provider: one assistant message with those calls, through the same executor as any other —
     * gate, recording, budget. A continued call spends a step of the ceiling, may be refused like any call, and
     * may itself be continued. One the run did not reach is dropped, never carried into another run.
     *
     * A continuation answers with tool calls or nothing: anything else fails the run.
     *
     * @param (callable(string, array<string, mixed>, mixed): mixed)|null $continuation
     */
    public function setContinuation(?callable $continuation): self
    {
        $this->continuation = $continuation === null ? null : \Closure::fromCallable($continuation);

        return $this;
    }

    /** @var (\Closure(string, array<string, mixed>, string): mixed)|null */
    private ?\Closure $unofferedCall = null;

    /**
     * Tell the caller of a call the loop turned away because its tool was not offered in that step.
     *
     * A model can name a tool absent from the catalogue sent on a step — one its caller left out, or one that does
     * not exist. The loop answers that call itself and never asks the registry, so nobody else heard of it: a house
     * that keeps a session's log had no trace that the session tried (greenhouse decisions/0601, evidence/1163 §10).
     * With this the caller is told, once per such call and in the order they came: the tool that was named, its
     * arguments, and the very answer the model reads.
     *
     * Being told changes nothing: the answer is the same, the offer is the same, and the registry is still not
     * asked. A teller that fails loses the telling, never the run. Null withdraws it.
     *
     * @param (callable(string, array<string, mixed>, string): mixed)|null $told
     */
    public function setUnofferedCall(?callable $told): self
    {
        $this->unofferedCall = $told === null ? null : \Closure::fromCallable($told);

        return $this;
    }

    /** Arguments that are no JSON object — none, null, a bare scalar, broken text — are the empty argument set. */
    private function tellOfAnUnofferedCall(string $tool, mixed $rawArguments, string $answer): void
    {
        if ($this->unofferedCall === null) {
            return;
        }
        $arguments = \is_string($rawArguments) ? json_decode($rawArguments, true) : $rawArguments;
        try {
            ($this->unofferedCall)($tool, \is_array($arguments) ? $arguments : [], $answer);
        } catch (\Throwable) {
            // Being told may not change what the loop does — and that includes not being able to fell it.
        }
    }

    /**
     * The calls a continuation answered with, as the assistant message the loop plays next.
     *
     * @param list<mixed> $calls
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException when an entry is not a `{name, arguments}` call
     */
    private static function continued(array $calls, int $step): array
    {
        $toolCalls = [];
        foreach ($calls as $n => $call) {
            if (!\is_array($call) || !\is_string($call['name'] ?? null) || $call['name'] === '' || !\is_array($call['arguments'] ?? null)) {
                throw new \InvalidArgumentException('A continuation answers with tool calls — a name and its arguments — or nothing.');
            }
            $toolCalls[] = ['id' => "continued-{$step}-{$n}", 'type' => 'function', 'function' => [
                'name' => $call['name'],
                'arguments' => (string) json_encode($call['arguments'] === [] ? new \stdClass() : $call['arguments'], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            ]];
        }

        return ['role' => 'assistant', 'content' => '', 'tool_calls' => $toolCalls];
    }

    /**
     * Get the last ToolResult from tool execution.
     * Used by ProcessTelegramMessageJob to build keyboard from metadata.
     */
    public function getLastToolResult(): ?ToolResult
    {
        return $this->lastToolResult;
    }

    /**
     * Set the tool context for channel-specific rendering.
     */
    public function setToolContext(ToolContext $ctx): self
    {
        $this->toolContext = $ctx;
        $this->mcpClient->setContext($ctx);
        return $this;
    }

    private function log(string $message): void
    {
        if ($this->logger) {
            $this->logger->debug("[AgentOrchestrator] " . $message);
        }
    }

    /**
     * Render a ToolResult based on current context.
     */
    /**
     * ¿Este texto es una llamada a herramienta que el canal no parseó?
     *
     * Se reconoce por su FORMA, no adivinando intención: los formatos que los modelos emiten cuando el
     * canal de `tool_calls` falla son marcadores literales —`<function=…>`, `<tool_call>`,
     * `<|tool_call|>`— y ninguno aparece en una respuesta en prosa por accidente.
     *
     * Deliberadamente NO se buscan frases como «voy a llamar a plugins_disable»: eso es prosa legítima,
     * y confundirla con una llamada fallida volvería a este guardián el que se come respuestas buenas.
     * Un detector con falsos positivos sobre la conducta normal se apaga a la semana.
     */
    private function looksLikeAnUnparsedToolCall(string $texto): bool
    {
        foreach (['<function=', '<tool_call', '</tool_call', '<|tool_call', '<invoke name='] as $marca) {
            if (str_contains($texto, $marca)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Is this response the measured degeneration — the answer spent on reasoning, one token
     * delivered? True only when ALL three hold: the trimmed content is shorter than
     * {@see DEGENERATE_CONTENT_MIN_CHARS}, there are NO tool calls (a working model is not a
     * degenerate one), and the reasoning ran to at least {@see DEGENERATE_REASONING_MIN_CHARS}
     * (a model that reasoned little and said little is being terse, not failing). Anything
     * that is not exactly this shape is left alone — a guard with false positives over normal
     * behavior gets switched off within a week.
     *
     * @param array<string, mixed> $response the assistant message as {@see LlmService} returned it
     */
    private function isDegenerateAnswer(array $response): bool
    {
        if (!empty($response['tool_calls'])) {
            return false;
        }

        $content = $response['content'] ?? '';
        if (\is_string($content) && mb_strlen(trim($content)) >= self::DEGENERATE_CONTENT_MIN_CHARS) {
            return false;
        }

        $reasoning = $response['reasoning_content'] ?? '';

        return \is_string($reasoning) && mb_strlen($reasoning) >= self::DEGENERATE_REASONING_MIN_CHARS;
    }

    /**
     * Bound a single tool result to what may return to the model's window in one turn. Over the
     * budget, the head is kept and the tail is elided with an honest marker naming how much was cut
     * and where the whole result lives — never a silent truncation that would read as the full
     * answer (greenhouse evidence/0440, decisions/0040). Multibyte-safe: it cuts on character
     * boundaries so a truncated result is never a broken byte sequence.
     */
    private function boundToolResult(string $output): string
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
     * What ONE tool result may contribute to the window, derived from the window itself.
     *
     * A fixed 8 000 characters is a different thing on every model. On a 32K-token model it is about
     * 6 % of the context; on an 8K one it is a QUARTER of it — and {@see KEEP_RECENT_RESULTS} of them
     * ride in full, so four such results are the entire window and the turn dies before any history
     * compaction can apply. That is the failure this cap was added to prevent, reappearing on the
     * models most likely to hit it.
     *
     * The derivation reuses this class's own numbers rather than inventing a fraction, and that matters
     * more than it sounds: the first version budgeted a leg-EIGHTH, and `IntraLegBudgetTest` went red
     * on three cases. It was right. A leg-eighth is a SECOND OPINION about what the working set may
     * cost, and this class already holds one — {@see KEEP_RECENT_RESULTS} results ride in full inside
     * {@see LEG_BUDGET_FRACTION} of the window. So one result gets a leg-QUARTER: the four that never
     * elide may together fill the leg, which is exactly what those two constants already assume.
     *
     * ── AND IT HAS A FLOOR, BECAUSE A BUDGET CAN BECOME A DELETION ──────────────────────────────
     *
     * Below a quarter of the ceiling the derived value stops being a budget and becomes a deletion: it
     * can no longer carry the file read or the listing the ceiling exists to allow. `IntraLegBudgetTest`
     * proved it with a window of FOUR tokens — the derivation asked for three characters, and a
     * falsifier that guarantees «the last four tool results survive even a budget so small that
     * everything else elided» went red, correctly. An agent whose working set was deleted by arithmetic
     * cannot proceed at all.
     *
     * So under the floor the ceiling stands and the LEG budget answers instead — eliding older results
     * into re-invoke stubs while protecting the newest, which is the mechanism that already handles a
     * pathological window. Two mechanisms, one boundary, said out loud.
     *
     * ── IT CAN ONLY EVER TIGHTEN ────────────────────────────────────────────────────────────────
     *
     * The derived budget is capped at {@see MAX_TOOL_RESULT_CHARS}, so a large-window model does not
     * silently get a bigger one. Loosening a limit is a FEATURE and would need its own measurement —
     * a run showing that a larger result helps rather than crowds — while tightening it is the fix
     * the small-window failure already paid for. With no declared window the ceiling stands and
     * behaviour is exactly what it was.
     */
    private function toolResultBudget(): int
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
     * Estimate the token cost of an outgoing projection: serialized message chars over
     * {@see ESTIMATED_CHARS_PER_TOKEN}. An estimate, not a count — it only has to track the
     * climb closely enough that the budget stops it well short of the wall.
     *
     * @param list<array<string, mixed>> $projection the messages about to go out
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
     * Estimate the token cost of the tools array that rides the SAME request as the messages —
     * serialized chars over {@see ESTIMATED_CHARS_PER_TOKEN}, the ruler the projection estimate
     * uses. Count the provider projection, including its wrappers and defaults, rather than
     * native outputSchema/version metadata that never travels (greenhouse evidence/0759).
     * The measured killer of run 12: 62 schemas (~10k+ tokens) rode outside the count, so
     * the «bounded» request exceeded the window anyway. Schemas are the provider contract and
     * are never elided; counting them just makes the budget honest — with fat schemas the
     * message share tightens accordingly.
     *
     * @param list<array<string, mixed>> $tools the tool summaries about to ride the request
     */
    private function estimateToolsTokens(array $tools): int
    {
        if ($tools === []) {
            return 0;
        }

        $encoded = json_encode($this->llm->toolsForRequest($tools), JSON_UNESCAPED_UNICODE);

        return intdiv(mb_strlen($encoded === false ? '' : $encoded), self::ESTIMATED_CHARS_PER_TOKEN);
    }

    /**
     * The leg's working budget in tokens: what a heal learned from the provider's own numbers
     * when one happened this leg ({@see learnedLegBudgetTokens}), else the declared default —
     * {@see LEG_BUDGET_FRACTION} of the context window.
     */
    private function legBudget(): int
    {
        $budget = $this->learnedLegBudgetTokens > 0
            ? $this->learnedLegBudgetTokens
            : (int) floor($this->contextTokens * self::LEG_BUDGET_FRACTION);

        return min($budget, $this->contextTokens - $this->reservedOutputTokens());
    }

    /**
     * The output limit this loop requests on every call, and therefore the room every request must
     * leave free: the caller's declared limit, else {@see DEFAULT_OUTPUT_TOKENS}. A reserve smaller
     * than what is requested is the defect of evidence/1036 — the request fits and the answer
     * does not.
     */
    private function reservedOutputTokens(): int
    {
        if ($this->outputTokens !== null) {
            return $this->outputTokens;
        }
        if ($this->contextTokens <= 0) {
            return self::DEFAULT_OUTPUT_TOKENS;
        }

        // A small declared window cannot give 4096 to the answer: it gets the share the leg budget
        // already leaves free, so the reserve never cuts under LEG_BUDGET_FRACTION. Windows of
        // 16,384 tokens and more keep exactly 4096.
        return max(1, min(self::DEFAULT_OUTPUT_TOKENS, $this->contextTokens - (int) floor($this->contextTokens * self::LEG_BUDGET_FRACTION)));
    }

    /**
     * Whether an over-budget request is refused before egress: always under a declared output
     * limit, and under the default one only once the provider has calibrated the ruler this leg.
     */
    private function refusesBeforeEgress(): bool
    {
        return $this->outputTokens !== null || $this->rulerCalibrated;
    }

    /**
     * The request's size in provider tokens, as well as this loop can know it before egress: the
     * chars/{@see ESTIMATED_CHARS_PER_TOKEN} estimate of messages plus tools, scaled by the ratio
     * the provider itself reported this leg ({@see providerTokensPerEstimate}).
     *
     * @param list<array<string, mixed>> $projection the messages about to go out
     * @param list<array<string, mixed>> $tools      the tool summaries riding the same request
     */
    private function requestTokens(array $projection, array $tools): int
    {
        $estimate = $this->estimateProjectionTokens($projection) + $this->estimateToolsTokens($tools);

        return (int) ceil($estimate * $this->providerTokensPerEstimate);
    }

    /**
     * Learn the provider's ruler from one count it spoke about a request this loop sent: the ratio
     * of its tokens to this class's estimate of the same request. Only a LARGER ratio is kept — one
     * count cannot loosen what an earlier one taught — and a count that says nothing (absent, zero,
     * or an estimate of zero) teaches nothing.
     *
     * @param int|null                   $providerTokens the provider's own count of that request
     * @param list<array<string, mixed>> $projection     the messages that request carried
     * @param list<array<string, mixed>> $tools          the tools that rode with them
     */
    private function calibrate(?int $providerTokens, array $projection, array $tools): void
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

    /** The prompt tokens the provider counted on the last successful call, when it said. */
    private function lastPromptTokens(): ?int
    {
        return $this->llm->lastUsage()['prompt_tokens'] ?? null;
    }

    /**
     * Carry one declared output limit through every loop call, including existing recovery paths.
     * The input ruler is an estimate, not a provider token count. When it already cannot leave
     * room for explicit output, refuse before egress; an unknown context makes no reserve claim.
     *
     * @param list<array<string, mixed>> $tools    Tool schemas sent with this call.
     * @param list<array<string, mixed>> $messages The final projected input for this call.
     *
     * @return array<string, mixed> The gateway's decoded response.
     */
    private function generateResponse(string $prompt, array $tools, array $messages): array
    {
        if ($this->refusesBeforeEgress() && $this->exceededInputBudget($tools, $messages) !== null) {
            throw new \LengthException('The estimated input leaves no room for the declared output budget.');
        }

        return $this->llm->generateResponse($prompt, $tools, $messages, $this->reservedOutputTokens());
    }

    /**
     * A REPLY CUT AT THE OUTPUT LIMIT GETS ONE SHORTENED RETRY (greenhouse decisions/0542).
     *
     * Rod's live run (evidence/1071) lost a whole leg and four minutes to one reply that reached 8,192 tokens, with
     * 26,562 tokens of the window still free. The same messages go out once more with one user-role line saying what
     * happened and what to do instead, and with more output when the window leaves room for it. The line rides this
     * retry only; it is never accumulated into the history. A second cut ends the leg honestly — the exception says
     * it was already retried — and nothing from either incomplete message is ever executed (0334).
     *
     * THE RETRY SPENDS A STEP (Rod, decisions/0542): it is a model call like any other, so it takes the next step of
     * the leg's budget. With no step left there is no retry, and the cut reply ends the leg as it did before.
     *
     * @param list<array<string, mixed>> $tools    tool summaries riding the call
     * @param list<array<string, mixed>> $messages the bounded projection for this step
     * @param int                        $step     the loop step, for the log lines
     * @param bool                       $mayRetry whether the leg still has a step for the retry
     * @param bool                       $retried  out: true when the answer came from the retry (it spent a step)
     *
     * @return array<string, mixed> the decoded response of the first complete reply
     *
     * @throws OutputTruncatedException     with `retried: true` when the retry is cut as well
     * @throws ContextExceededException     from either call, for the caller's heal
     * @throws InputBudgetExceededException from either call, for the caller's pause
     */
    private function generateOrRetryTruncated(string $prompt, array $tools, array $messages, int $step, bool $mayRetry = true, bool &$retried = false): array
    {
        $retried = false;
        try {
            return $this->generateResponse($prompt, $tools, $messages);
        } catch (OutputTruncatedException $cut) {
            if (!$mayRetry) {
                $last = new OutputTruncatedException($cut->provider, $cut->maxTokens, $cut->stopReason, lastStep: $step + 1);
                $this->log("Final step {$last->lastStep}/{$this->maxSteps} reached the output limit of {$last->maxTokens} tokens. No retry remains.");
                throw $last;
            }
            // The provider counted the request it cut: that count is the best ruler for the room left.
            $this->calibrate($this->lastPromptTokens(), $messages, $tools);
            $retry = [...$messages, ['role' => 'user', 'content' => sprintf(self::OUTPUT_TRUNCATED_NUDGE, $cut->maxTokens)]];
            $limit = $this->truncationRetryOutputTokens($tools, $retry);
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
     * The output limit of a truncation retry: twice the reserve when the window leaves room for it, else what the
     * window leaves (minus {@see CONTEXT_HEAL_SAFETY_MARGIN} of it, because the input is an estimate), never less than
     * the reserve itself. Without a known window, the reserve: an unknown window makes no room claim.
     *
     * @param list<array<string, mixed>> $tools    tool summaries riding the retry
     * @param list<array<string, mixed>> $messages the retry's messages, the nudge included
     */
    private function truncationRetryOutputTokens(array $tools, array $messages): int
    {
        $reserve = $this->reservedOutputTokens();
        if ($this->contextTokens <= 0) {
            return $reserve;
        }
        $room = $this->contextTokens - $this->requestTokens($messages, $tools);
        $room -= (int) ceil($room * self::CONTEXT_HEAL_SAFETY_MARGIN);

        return max($reserve, min(2 * $reserve, $room));
    }

    /** One ruler for refusal and the between-step pause; never a provider token count.
     * @param list<array<string,mixed>> $tools    provider-facing tool summaries
     * @param list<array<string,mixed>> $messages final projected messages
     *
     * @return array{estimatedInputTokens:int,contextTokens:int,outputTokens:int,inputLimitTokens:int}|null
     */
    private function exceededInputBudget(array $tools, array $messages): ?array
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
     * Bound ONE outgoing projection to the leg budget — the intra-leg counterpart of the
     * per-result {@see boundToolResult} (v0.14.1) and the between-legs WindowBudget: each step
     * appends its tool results, so within one leg the SUM climbs ~3k tokens per step into the
     * model's wall even with every single result bounded (greenhouse fixture series, run 8:
     * 21,917 → 31,536 of 32,768, leaving an 88-token completion).
     *
     * The estimate covers the WHOLE request: messages PLUS the tools array that rides beside
     * them ({@see estimateToolsTokens} — run 12's killer was the tools share outside the count).
     * While messages + tools exceed the leg budget ({@see legBudget()} — the learned budget
     * after a heal, else {@see LEG_BUDGET_FRACTION} of the declared context), the OLDEST
     * leg-internal tool-result content is replaced with a short stub naming the tool and how to
     * recover the value (the refetch doctrine). Nothing else is ever touched: the system prompt,
     * user turns, assistant turns, the plan line, the stall notice, the schemas and the newest
     * {@see KEEP_RECENT_RESULTS} results ride in full, and no message is removed or re-rolled —
     * chat templates require every assistant `tool_calls` id to keep its tool message.
     *
     * Per-call projection ONLY, the plan's own non-accumulation doctrine: `$messages` stays
     * untouched, so the next call re-projects from full history against its own estimate.
     *
     * @param list<array<string, mixed>> $projection the per-call copy of the messages
     * @param list<array<string, mixed>> $tools      the tool summaries riding the same request
     * @param int                        $step       the loop step, for the log line
     *
     * @return list<array<string, mixed>> the projection, elided only as far as the budget requires
     */
    private function boundProjection(array $projection, array $tools, int $step): array
    {
        if ($this->contextTokens <= 0) {
            return $projection;
        }

        $budget = $this->legBudget();
        $toolsTokens = $this->estimateToolsTokens($tools);
        if ($this->requestTokens($projection, $tools) <= $budget) {
            return $projection;
        }

        $toolIndexes = [];
        foreach ($projection as $index => $message) {
            if (($message['role'] ?? '') === 'tool' && \is_string($message['content'] ?? null)) {
                $toolIndexes[] = $index;
            }
        }

        // Oldest first, and never the newest KEEP_RECENT_RESULTS — the working set is protected
        // even under a budget nothing can satisfy.
        $elidible = \array_slice($toolIndexes, 0, max(0, \count($toolIndexes) - self::KEEP_RECENT_RESULTS));

        $elidedTools = [];
        foreach ($elidible as $index) {
            if ($this->requestTokens($projection, $tools) <= $budget) {
                break;
            }
            $tool = (string) ($projection[$index]['name'] ?? 'the tool');
            $projection[$index]['content'] = "[elided to fit the model window — re-invoke {$tool} for the full value]";
            $elidedTools[] = $tool;
        }

        if ($elidedTools !== []) {
            $this->log(sprintf(
                'Step %d: intra-leg budget (%d of %d tokens, tools riding at ~%d) elided %d tool result(s): %s',
                $step,
                $budget,
                $this->contextTokens,
                $toolsTokens,
                \count($elidedTools),
                implode(', ', $elidedTools)
            ));
        }

        return $projection;
    }

    /**
     * Heal an exceed-context 400 (greenhouse fixture run 12, Rod's ruling): the provider NAMED
     * the overage, so the leg's working budget shrinks by that measured overage plus
     * {@see CONTEXT_HEAL_SAFETY_MARGIN} — calibrated by the provider's own numbers, not
     * re-guessed — the projection is rebuilt from FULL history under the smaller budget (the
     * non-accumulation doctrine already re-projects per call), and the call retries. The learned
     * budget is LEG-STICKY via {@see learnedLegBudgetTokens}: every later call of this leg
     * projects under it without further heals.
     *
     * Bounded and honest: at most {@see MAX_CONTEXT_HEALS} healing retries per call — a
     * protected set alone too big cannot be elided smaller, and past the bound the provider's
     * verbatim error surfaces (honest surrender). Never entered without a budget to shrink:
     * {@see run()} rethrows immediately when `contextTokens` is 0, keeping today's behavior for
     * unbudgeted callers. Every heal is logged, and the healed message carries
     * `context_healed: true` additively, like the transport and flake retry notes.
     *
     * @param ContextExceededException   $error            the failure that triggered the heal
     * @param string                     $prompt           the leg's prompt, passed through unchanged
     * @param list<array<string, mixed>> $failedProjection the bounded projection the provider rejected
     * @param list<array<string, mixed>> $tools            the tool summaries riding every attempt
     * @param list<array<string, mixed>> $unbounded        the full per-call projection, before any bound
     * @param int                        $step             the loop step, for the log lines
     *
     * @return array{array<string, mixed>, list<array<string, mixed>>}|null the healed response and the
     *                                                                      projection it went out with,
     *                                                                      or null when nothing smaller
     *                                                                      than the rejected request fits
     *
     * @throws ContextExceededException when the bounded heals are spent and the call still exceeds
     */
    private function healContextOverflow(ContextExceededException $error, string $prompt, array $failedProjection, array $tools, array $unbounded, int $step): ?array
    {
        for ($heal = 1; $heal <= self::MAX_CONTEXT_HEALS; ++$heal) {
            $this->learnedLegBudgetTokens = $this->learnBudgetFrom($error, $failedProjection, $tools);
            $this->log(sprintf(
                'Step %d: context heal %d of %d — provider measured %s of %s tokens; leg budget shrunk to %d (leg-sticky)',
                $step,
                $heal,
                self::MAX_CONTEXT_HEALS,
                $error->nPromptTokens ?? '(unsaid)',
                $error->nCtx ?? '(unsaid)',
                $this->learnedLegBudgetTokens
            ));

            $rebound = $this->boundProjection($unbounded, $tools, $step);

            // A heal that changed nothing, or whose result still does not fit by the provider's
            // own ruler, would resend a request already known to fail (greenhouse decisions/0514).
            if ($rebound === $failedProjection
                || ($this->refusesBeforeEgress() && $this->exceededInputBudget($tools, $rebound) !== null)) {
                $this->log("Step $step: context heal cannot shrink the request below the window — nothing is resent");

                return null;
            }
            $failedProjection = $rebound;

            try {
                $response = $this->generateResponse($prompt, $tools, $failedProjection);
                // Noted ADDITIVELY on the healed message, like transport_retried — the record
                // stays honest about what it took to land this answer.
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
     * The smaller leg budget one exceed-context answer teaches, in tokens. The base is what the
     * REJECTED request measured by this class's own ruler (its projection + tools estimate,
     * capped at the current budget — the provider judged that request, not the abstract budget);
     * from it the provider's measured overage (`n_prompt_tokens - n_ctx`) shrinks the budget,
     * inflated by {@see CONTEXT_HEAL_SAFETY_MARGIN} because the estimate that landed over the
     * wall once will land over it again. When the provider named no usable numbers, the shrink
     * falls back to {@see CONTEXT_HEAL_FALLBACK_SHRINK_FRACTION} of the base — conservative,
     * never fabricated. Floored at one token so elision under it stays maximal instead of
     * dividing by a nonsense budget.
     *
     * @param ContextExceededException   $error            the provider's answer, numbers and all
     * @param list<array<string, mixed>> $failedProjection the rejected projection
     * @param list<array<string, mixed>> $tools            the tools that rode with it
     */
    private function learnBudgetFrom(ContextExceededException $error, array $failedProjection, array $tools): int
    {
        // The provider counted the rejected request: that count calibrates the ruler first
        // (greenhouse decisions/0514), so the base below is in the provider's units.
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

    /**
     * Observe progress without interpreting silence or tool success as recovery (0343/0660).
     * Legacy probes retain their one-answer notice contract. An explicit pending recovery is
     * retained through absent or failed observations, and only its producer can clear or exhaust it.
     *
     * @param array{notice: string, receipt: array<string, mixed>, recovery?: 'pending'|'exhausted', complete?: bool, epilogue?: int}|null $pending
     *
     * @return array{notice: string, receipt: array<string, mixed>, recovery?: 'pending'|'exhausted', complete?: bool, epilogue?: int}|null
     */
    private function consultProgressProbe(int $step, ?array $pending = null): ?array
    {
        $fallback = ($pending['recovery'] ?? null) === 'pending' ? $pending : null;
        if ($this->progressProbe === null) {
            return $fallback;
        }

        try {
            $answer = $this->progressProbe->afterStep($step);
        } catch (\Throwable $e) {
            $this->log("Step $step: progress probe failed ({$e->getMessage()}) — treated as no opinion");

            return $fallback;
        }

        // THE EPILOGUE (greenhouse decisions/0477) outranks a stall: the producer verified the work phase
        // closed, so what remains is writing the output — within its budget. Announced once; `0` ends it.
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

        // THE RECORDED WORK IS COMPLETE (greenhouse decisions/0476): the notice travels marked, so the
        // enforcement below accepts a plain answer as the final answer it is.
        if (($answer['complete'] ?? false) === true) {
            $state['complete'] = true;
        }

        return ['notice' => $answer['notice'], 'receipt' => $answer['receipt']] + $state;
    }

    /**
     * Return the existing stalled sentinel with the producer's latest receipt, never a new count.
     *
     * @param array{notice: string, receipt: array<string, mixed>, recovery?: 'pending'|'exhausted', complete?: bool, epilogue?: int} $stall
     */
    private function stalledResult(array $stall): string
    {
        return $this->finish(RunEnd::ProgressStalled, self::PROGRESS_STALLED . "\n" . json_encode(
            ['receipt' => $stall['receipt']],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ), $stall['receipt']);
    }

    private function renderToolResult(ToolResult $result): string
    {
        if ($this->rendererRegistry && $this->toolContext) {
            $rendered = $this->rendererRegistry->render($result, $this->toolContext);
            return is_string($rendered) ? $rendered : json_encode($rendered, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        // Fallback to JSON if no renderer
        return $result->toJson();
    }

    /**
     * Run the agent orchestrator loop.
     *
     * @param string                     $prompt       User prompt
     * @param string                     $systemPrompt System instructions
     * @param list<array<string, mixed>> $history      Conversation history
     * @param callable|null              $onStep       Optional callback called at each step: fn(int $step, string $status) => void
     */
    /**
     * Offer callable tools only with their complete schemas. Undiscovered names and descriptions
     * live on the discovery door, never as executable empty-object signatures (greenhouse 0335).
     * The model pulls a schema once; it remains callable on later requests.
     *
     * @param list<array<string, mixed>> $full     the app's full tool summaries (name, description, inputSchema)
     * @param list<string>               $unlocked names the model has described this run
     *
     * @return list<array<string, mixed>>
     */
    private function lazyCatalogue(array $full, array $unlocked): array
    {
        if ($full === []) {
            return [];
        }
        $lean = [];
        $discoverable = [];
        foreach ($full as $tool) {
            $name = (string) ($tool['name'] ?? '');
            $discoverable[] = $name . ': ' . (string) ($tool['description'] ?? '');
            if (in_array($name, $unlocked, true)) {
                $lean[] = $tool;
            }
        }
        $lean[] = [
            'name' => 'describe_tool',
            'description' => "Return the full input schema of a tool by name and make it callable. Discoverable tools:\n"
                . implode("\n", $discoverable),
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['name' => ['type' => 'string', 'description' => 'the tool to describe']],
                'required' => ['name'],
            ],
        ];

        return $lean;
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
            // A move the run did not reach — an opening the caller set, a continuation the ceiling cut — is never
            // carried into another run.
            $this->openingMove = null;
        }
    }

    /** Execute the existing loop; every returning branch records its own cause.
     * @param list<array<string, mixed>> $history prior conversation turns
     */
    private function runLoop(string $prompt, string $systemPrompt, array $history, ?callable $onStep): string
    {
        // Track tool results to append them to final response
        $toolResults = [];

        // A learned budget is LEG-sticky, not instance-sticky: this leg starts from the declared
        // default, and only its own heals may shrink it.
        $this->learnedLegBudgetTokens = 0;
        $this->providerTokensPerEstimate = 1.0;
        $this->rulerCalibrated = false;

        // Check for /force command to bypass history
        $forceRefresh = false;
        if (str_starts_with(strtolower(trim($prompt)), '/force')) {
            $forceRefresh = true;
            $prompt = trim(substr(trim($prompt), 6)); // Remove /force
            $history = []; // Clear history
            $this->log("⚠️ FORCE REFRESH: History cleared, forcing tool usage.");
            $systemPrompt .= " IMPORTANT: You must use tools to answer this request to ensure up-to-date data. Do not rely on previous context.";
        }

        // Discovery carries names and descriptions; execution always carries the full schema.
        // The defensive auto-describe still handles calls outside the offered catalogue.
        if ($this->lazyTools) {
            $systemPrompt .= "\n\nTOOLBOX: `describe_tool` lists discoverable tool names and descriptions. "
                . "Call it with a tool's name to obtain its full input schema and make the tool callable. "
                . "Then call that tool with the arguments its schema declares.";
        }

        // Build initial messages array: System -> History -> Current User Prompt
        $messages = [['role' => 'system', 'content' => $systemPrompt]];

        // Merge history
        foreach ($history as $msg) {
            if (isset($msg['role']) && isset($msg['content'])) {
                $messages[] = ['role' => $msg['role'], 'content' => $msg['content']];
            }
        }

        // Add current user prompt
        $messages[] = ['role' => 'user', 'content' => $prompt];
        $this->log("Starting agent loop with " . count($messages) . " messages");

        // Track used tools for footer
        $usedToolNames = [];

        // The toolbox's memory: a tool stays lean (name + description) until the model describes it or
        // touches it, then its full schema joins the table for the rest of the run (greenhouse evidence/0436).
        $unlockedTools = [];

        // THE FORCED CHOICE'S STATE (greenhouse decisions/0185): when the probe answers stalled,
        // the notice rides the NEXT call as one appended user-role steering line and the answer to it is held
        // to the choice — act, declare debt, abandon, or the leg ends. Explicit recovery persists
        // across preparation; a legacy notice still covers one answer. `null` when nothing is due.
        /** @var array{notice: string, receipt: array<string, mixed>, recovery?: 'pending'|'exhausted', complete?: bool, epilogue?: int}|null $pendingStall */
        $pendingStall = null;

        for ($i = 0; $i < $this->maxSteps; $i++) {
            // Invoke onStep callback to refresh typing indicator or other status
            if ($onStep !== null) {
                try {
                    $onStep($i, 'processing');
                } catch (RunInterrupted $e) {
                    // LA ORDEN SÍ PASA. El `catch` de abajo existe para que una superficie que truena
                    // pintando no mate el trabajo del agente; una interrupción es lo contrario, y
                    // tragársela dejaría al humano viendo cómo su «para» no hace nada.
                    $this->log("Step $i: interrupted by the surface");

                    throw $e;
                } catch (\Throwable $e) {
                    $this->log("Step $i: onStep callback error: " . $e->getMessage());
                }
            }

            $this->log("Step $i: Calling LLM...");

            // LA MESA SE REPROYECTA EN CADA PASO, y no es una optimización al revés.
            //
            // Esto se pedía UNA sola vez antes del bucle, y por eso el catálogo era una foto: una
            // opción retirada a media corrida seguía enfrente del modelo hasta el final. Medido y
            // dicho — mientras esto no se releyera, la pregunta «¿el agente volvió a mirar el mundo?»
            // no se podía contestar, porque el mundo nunca cambiaba.
            //
            // No se le pregunta al agente si releyó. Se le da un mundo distinto.
            $tools = $this->lazyTools
                ? $this->lazyCatalogue($this->mcpClient->getToolSummaries(), $unlockedTools)
                : $this->mcpClient->getToolSummaries();
            $this->log("Step $i: tools on the table: " . count($tools) . " - " . implode(', ', array_column($tools, 'name')));

            // EL PLAN SE REPROYECTA EN CADA PASO, POR LA MISMA RAZÓN QUE LA MESA.
            //
            // El plan se sacó del prompt y se puso en el stream (P16.3) para que sobreviviera a la
            // compactación. Sobrevive para el humano y para `agent:timeline`; NO sobrevivía para el
            // agente, porque nada lo devolvía al contexto. Al segundo paso su propio plan ya había
            // quedado atrás en la conversación.
            //
            // NO SE ACUMULA. Se arma una copia de los mensajes para esta llamada y el plan viaja al
            // final; `$messages` queda limpio. Apendarlo sería dejar veinte fotos del plan en el
            // contexto —diecinueve de ellas mintiendo— y volvería el estado más viejo indistinguible
            // del vigente, que es exactamente el defecto que esto arregla.
            //
            // Q-P20-B mide si esto sostiene la continuidad. Mientras no cierre, el default es `null`.
            $paraElModelo = $messages;
            if ($this->systemPromptProjection !== null) {
                $paraElModelo[0]['content'] = ($this->systemPromptProjection)($systemPrompt, $tools);
            }
            $plan = $this->planBoard?->current();
            if ($plan !== null && trim($plan) !== '') {
                $paraElModelo[] = ['role' => 'system', 'content' => $plan];
                $this->log("Step $i: plan reprojected (" . \strlen($plan) . " bytes)");
            }

            // WHAT GROWS RIDES LAST, ON THIS CALL'S COPY ONLY (greenhouse evidence/1109): everything above
            // it is what the previous request already sent, so the provider's prompt cache holds. Before
            // the stall notice, which keeps the last word.
            $trailing = $this->trailingProjection !== null ? ($this->trailingProjection)($tools) : '';
            if ($trailing !== '') {
                $paraElModelo[] = ['role' => 'user', 'content' => $trailing];
            }

            // THE STALL NOTICE RIDES THIS CALL ONLY — one appended system line on the per-step
            // copy, exactly like the plan above and NEVER accumulated into `$messages` (the plan's
            // own non-accumulation doctrine): twenty notices in history would be nineteen stale
            // verdicts about windows that already closed. `$noticeThisCall` remembers that THIS
            // step's answer is the one held to the forced choice.
            $noticeThisCall = $pendingStall;
            $pendingStall = ($noticeThisCall['recovery'] ?? null) === 'pending' ? $noticeThisCall : null;
            if ($noticeThisCall !== null) {
                // USER role, not system: provider chat templates reject a system message that is not
                // at the beginning — qwen's Jinja raises \"System message must be at the beginning\"
                // as an HTTP 500, measured verbatim on two live runs that died exactly on the
                // notice-bearing call. A user-role steering line is accepted at any position.
                $paraElModelo[] = ['role' => 'user', 'content' => $noticeThisCall['notice']];
                $this->log("Step $i: stall notice injected — the next answer faces the forced choice");
            }

            // THE INTRA-LEG BUDGET GOVERNS THIS CALL'S PROJECTION ONLY (greenhouse fixture
            // series, run 8): with a declared context, the oldest leg-internal tool results are
            // elided until the outgoing estimate — messages PLUS the tools share (run 12) — fits
            // the leg budget. `$messages` stays untouched — the next call re-projects from full
            // history, like the plan above. The unbounded copy is kept for the heal below, which
            // re-projects from it under a smaller budget.
            $sinAcotar = $paraElModelo;
            $paraElModelo = $this->boundProjection($paraElModelo, $tools, $i);

            // Pause only at a completed-step boundary. An impossible initial request and failures
            // inside provider recovery still fail; this branch neither retries nor repeats tools.
            // The caller retains the total budget, durable session and pending progress recovery.
            $contextReceipt = $i > 0 && $this->refusesBeforeEgress() ? $this->exceededInputBudget($tools, $paraElModelo) : null;
            if ($contextReceipt !== null) {
                return $this->finish(RunEnd::ContextBudgetExhausted, self::CONTEXT_BUDGET_EXHAUSTED, $contextReceipt + [
                    'completedSteps' => $i,
                    'progressReceipt' => $noticeThisCall['receipt'] ?? null,
                    'recovery' => $noticeThisCall['recovery'] ?? null,
                ]);
            }

            // 1. Ask LLM. The exceed-context 400 is the ONE 4xx with a governed response — and
            // only when a budget exists to shrink (run 12, Rod's ruling): the provider named the
            // overage, so the leg heals itself instead of dying. An unbudgeted caller, and every
            // other failure, keeps surfacing exactly as before.
            // THE OPENING MOVE IS THE REPLY TO THIS STEP (greenhouse decisions/0577): a tool call the caller
            // already holds is not bought from the provider again. It is taken once, and what follows — the
            // door, the recording, the probe, the step it spends — is the loop as it always was.
            $response = $this->openingMove;
            $this->openingMove = null;
            if ($response === null) {
                try {
                    try {
                        $spentRetry = false;
                        $response = $this->generateOrRetryTruncated($prompt, $tools, $paraElModelo, $i, $i + 1 < $this->maxSteps, $spentRetry);
                        if ($spentRetry) {
                            // The retry was the leg's next step (decisions/0542).
                            ++$i;
                        }
                    } catch (ContextExceededException $overflow) {
                        if ($this->contextTokens <= 0) {
                            // Healing without a budget would be guesswork; preserve the provider error.
                            throw $overflow;
                        }
                        $healed = $this->healContextOverflow($overflow, $prompt, $paraElModelo, $tools, $sinAcotar, $i);
                        if ($healed === null) {
                            // NOTHING SMALLER CAN BE SENT (greenhouse decisions/0514): resending an
                            // identical request is the provider saying no again at full price —
                            // evidence/1036 paid three identical ~50k-token calls, twice. After a
                            // completed step this is the between-step pause; on the first call there
                            // is no completed step to pause after, so the provider's error surfaces.
                            if ($i === 0) {
                                throw $overflow;
                            }

                            return $this->finish(RunEnd::ContextBudgetExhausted, self::CONTEXT_BUDGET_EXHAUSTED, [
                                'source' => 'provider_measured',
                                'providerPromptTokens' => $overflow->nPromptTokens,
                                'contextTokens' => $this->contextTokens,
                                'outputTokens' => $this->reservedOutputTokens(),
                                'inputLimitTokens' => $this->contextTokens - $this->reservedOutputTokens(),
                                'completedSteps' => $i,
                                'progressReceipt' => $noticeThisCall['receipt'] ?? null,
                                'recovery' => $noticeThisCall['recovery'] ?? null,
                            ]);
                        }
                        [$response, $paraElModelo] = $healed;
                    }
                } catch (InputBudgetExceededException $budget) {
                    // Only a completed-step boundary with matching declared limits permits a pause.
                    // Initial, unknown-context and mismatched-adapter failures remain explicit errors.
                    if ($i === 0 || $budget->contextTokens !== $this->contextTokens || $budget->outputTokens !== ($this->outputTokens ?? 4096)) {
                        throw $budget;
                    }

                    return $this->finish(RunEnd::ContextBudgetExhausted, self::CONTEXT_BUDGET_EXHAUSTED, $budget->receipt() + [
                        'completedSteps' => $i,
                        'progressReceipt' => $noticeThisCall['receipt'] ?? null,
                        'recovery' => $noticeThisCall['recovery'] ?? null,
                    ]);
                }
                // The provider just counted what it received: that count calibrates every later
                // estimate of this leg (greenhouse decisions/0514).
                $this->calibrate($this->lastPromptTokens(), $paraElModelo, $tools);
            }

            $this->log("Step $i: LLM response - role=" . ($response['role'] ?? 'unknown') .
                ", has_content=" . (!empty($response['content']) ? 'yes' : 'no') .
                ", has_tool_calls=" . (isset($response['tool_calls']) ? count($response['tool_calls']) : '0'));

            $messages[] = $response;

            // 2. Check if tool call
            if (isset($response['tool_calls']) && !empty($response['tool_calls'])) {
                $toolNames = array_map(fn ($tc) => $tc['function']['name'], $response['tool_calls']);
                $this->log("Step $i: 🔧 TOOL CALLS DETECTED (" . count($response['tool_calls']) . "): " . implode(', ', $toolNames));

                foreach ($toolNames as $name) {
                    if (!in_array($name, $usedToolNames)) {
                        $usedToolNames[] = $name;
                    }
                }

                /** @var list<mixed> $continued what this step's calls are followed by, for the house to play next */
                $continued = [];
                foreach ($response['tool_calls'] as $toolCall) {
                    $functionName = $toolCall['function']['name'];
                    $rawArguments = $toolCall['function']['arguments'] ?? '';

                    // The provider can return a function absent from the catalogue sent on THIS
                    // step. Do not ask the registry to execute it merely because it still exists
                    // there. In lazy mode, an unknown but registered name is deliberately
                    // auto-described below; keep that discovery contract unchanged.
                    if (!$this->lazyTools && !\in_array($functionName, array_column($tools, 'name'), true)) {
                        $output = "Tool '{$functionName}' was not offered in this step. Choose from the current catalogue: "
                            . implode(', ', array_column($tools, 'name')) . '.';
                        $this->log("Step $i: ⛔ UNOFFERED TOOL '$functionName': no registry call");
                        $this->tellOfAnUnofferedCall($functionName, $rawArguments, $output);
                        $messages[] = [
                            'role' => 'tool',
                            'tool_call_id' => $toolCall['id'],
                            'name' => $functionName,
                            'content' => $output,
                        ];

                        continue;
                    }

                    // DEBUG: Log raw arguments before parsing
                    $this->log("Step $i: 🔧 RAW ARGUMENTS (length=" . strlen($rawArguments) . "): " . substr($rawArguments, 0, 2000));

                    $ran = false;
                    $toolResult = null;
                    $functionArgs = json_decode($rawArguments, true);
                    $jsonError = json_last_error();

                    // The model sometimes emits arguments as null, '', or a bare scalar — all of
                    // which decode to a non-array and used to reach the array-typed tool callback
                    // as a fatal TypeError (measured live: ConsentBridge::callTool(), null given).
                    // A non-array argument set IS the empty argument set: the tool itself answers
                    // with its schema-teaching refusal when required arguments are missing.
                    if (! \is_array($functionArgs)) {
                        $this->log("Step $i: ⚠ non-array arguments normalized to [] for '$functionName'");
                        $functionArgs = [];
                    }

                    // DEBUG: Log parsing result
                    if ($jsonError !== JSON_ERROR_NONE) {
                        $this->log("Step $i: ❌ JSON DECODE ERROR: " . json_last_error_msg());
                    }
                    $this->log("Step $i: 🔧 PARSED ARGS keys: " . implode(', ', array_keys($functionArgs)));

                    $argsJson = json_encode($functionArgs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $this->log("Step $i: 🔧 EXECUTING tool='$functionName' args=$argsJson");

                    // The toolbox door: `describe_tool` returns a tool's schema on demand, and a tool the
                    // model touches without having described it is auto-described here (the system resolves
                    // the schema) instead of executing with arguments the model could not have known. Either
                    // way the tool is unlocked, so its full schema is on the table from the next step.
                    $describing = $functionName === 'describe_tool';
                    if ($this->lazyTools && ($describing || !in_array($functionName, $unlockedTools, true))) {
                        $wanted = $describing
                            ? (string) ($functionArgs['name'] ?? '')
                            : $functionName;
                        $schema = null;
                        foreach ($this->mcpClient->getToolSummaries() as $summary) {
                            if ($summary['name'] === $wanted) {
                                $schema = $summary['inputSchema'];

                                break;
                            }
                        }
                        if ($schema === null) {
                            $output = json_encode(['error' => "no tool named «{$wanted}» — use the exact name shown"], JSON_UNESCAPED_UNICODE);
                        } else {
                            if (!in_array($wanted, $unlockedTools, true)) {
                                $unlockedTools[] = $wanted;
                            }
                            $output = json_encode([
                                'tool' => $wanted,
                                'inputSchema' => $schema,
                                'note' => "now call {$wanted} with the arguments this schema declares",
                            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                            $this->log("Step $i: 📖 described + unlocked '$wanted'");
                        }
                        $messages[] = ['role' => 'tool', 'tool_call_id' => $toolCall['id'], 'name' => $functionName, 'content' => $output];

                        continue;
                    }

                    // 3. Execute Tool
                    try {
                        $resultBudget = ResultBudget::json($this->toolResultBudget());
                        $toolResult = $this->mcpClient->callToolWithBudget($functionName, $functionArgs, $resultBudget);

                        // Handle ToolResult objects
                        if ($toolResult instanceof ToolResult) {
                            // Store for later use (keyboard building)
                            $this->lastToolResult = $toolResult;

                            // Check for confirmation or blocked
                            if ($toolResult->requiresConfirmation()) {
                                $this->log("Step $i: ⚠️ CONFIRMATION REQUIRED - stopping loop");
                                $rendered = $this->renderToolResult($toolResult);
                                return $this->finish(RunEnd::ConfirmationRequired, $rendered . "\n\n_Responde **CONFIRMAR** para proceder o **CANCELAR** para abortar._");
                            }

                            if ($toolResult->isBlocked()) {
                                $this->log("Step $i: ⛔ BLOCKED BY RULE - stopping loop");
                                return $this->finish(RunEnd::Blocked, $this->renderToolResult($toolResult));
                            }

                            // Render for storage
                            $output = $this->renderToolResult($toolResult);
                            $this->log("Step $i: ✅ TOOL RESULT (ToolResult) '$functionName': " . substr($output, 0, 500));
                        } else {
                            // Legacy string/array handling
                            $output = is_string($toolResult) ? $toolResult : $resultBudget->encode($toolResult);
                            $this->log("Step $i: ✅ TOOL RESULT '$functionName': " . substr($output, 0, 500));

                            // Legacy confirmation check
                            $requiresConfirmation = false;
                            if (is_string($toolResult)) {
                                $decoded = json_decode($toolResult, true);
                                if (is_array($decoded) && ($decoded['requires_confirmation'] ?? false) === true) {
                                    $requiresConfirmation = true;
                                    $this->log("Step $i: ⚠️ CONFIRMATION REQUIRED - stopping loop");
                                }
                            } elseif (is_array($toolResult) && ($toolResult['requires_confirmation'] ?? false) === true) {
                                $requiresConfirmation = true;
                                $this->log("Step $i: ⚠️ CONFIRMATION REQUIRED - stopping loop");
                            }

                            if ($requiresConfirmation) {
                                $message = is_array($toolResult) ? ($toolResult['message'] ?? '') :
                                    (json_decode($toolResult, true)['message'] ?? $output);
                                return $this->finish(RunEnd::ConfirmationRequired, $message . "\n\n_Responde **CONFIRMAR** para proceder o **CANCELAR** para abortar._");
                            }
                        }

                        // Store tool result for appending to final response
                        $toolResults[] = $output;
                        $ran = true;
                    } catch (ToolCallRefused $e) {
                        // UNA NEGATIVA TERMINA LA VUELTA — no se le devuelve al modelo.
                        //
                        // Si cayera en el catch de abajo, el modelo leería «no puedes hacer eso» como
                        // el resultado de una herramienta y probaría otra cosa: seguiría trabajando
                        // alrededor de la compuerta en vez de detenerse ante ella. Una compuerta que se
                        // puede rodear intentando por otro lado no es una compuerta, y el humano al que
                        // se le iba a preguntar se enteraría cuando ya se hizo algo distinto.
                        //
                        // SALVO QUE LA OPCIÓN YA NO EXISTA. Entonces no hay nada que rodear: la
                        // herramienta sale del catálogo en el paso siguiente, así que devolverle el
                        // motivo no le abre una vía — le dice por qué el mundo cambió. Terminar aquí es
                        // lo que Q-P19-D midió: el agente toma el `no` como final del trabajo y contesta
                        // repitiendo el veredicto del verificador, 0 de 32 sin volver a mirar nada.
                        if (!$e->optionRemoved) {
                            $this->log("Step $i: 🚧 TOOL REFUSED '$functionName': " . $e->getMessage());

                            return $this->finish(RunEnd::ToolRefused, $e->getMessage());
                        }

                        $this->log("Step $i: 🚧➖ OPTION REMOVED '$functionName': " . $e->getMessage());
                        $output = $e->getMessage();
                    } catch (\Exception $e) {
                        // Cualquier OTRO fallo sí vuelve al modelo: una herramienta que truena por un
                        // argumento malo es algo que el modelo puede corregir, y devolvérselo es lo que
                        // le permite hacerlo.
                        $output = ToolFailureWindow::project($e->getMessage(), $this->toolResultBudget())
                            ?? "Error executing tool: " . $e->getMessage();
                        $this->log("Step $i: ❌ TOOL ERROR '$functionName': " . $e->getMessage());
                    }

                    // WHAT FOLLOWS FROM THIS CALL, IF ITS CALLER SAYS SO (greenhouse decisions/0586): asked only of
                    // a call that ran, outside the handling of the tool's own failures, and played below as the
                    // loop's next step.
                    $follows = $ran && $this->continuation !== null ? ($this->continuation)($functionName, $functionArgs, $toolResult) : null;
                    if ($follows !== null) {
                        if (!\is_array($follows) || !array_is_list($follows)) {
                            throw new \InvalidArgumentException('A continuation answers with tool calls — a name and its arguments — or nothing.');
                        }
                        array_push($continued, ...$follows);
                    }

                    // 4. Feed result back — BOUNDED to the model's window (evidence/0440). The full
                    // result already reached the session log; what returns to the window is derived,
                    // never the raw dump that would overflow a small-window model in one step.
                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => $toolCall['id'],
                        'name' => $functionName,
                        'content' => $this->boundToolResult($output),
                    ];
                }

                // THE HOUSE'S MOVE IS THE REPLY TO THE NEXT STEP: what followed from this step's calls is taken
                // there instead of a provider call, exactly as an opening move is taken at the first.
                if ($continued !== []) {
                    $this->openingMove = self::continued($continued, $i);
                }

                // The producer judges the completed step. Preparation may continue, but calling
                // a tool cannot clear a measured recovery or postpone its exhausted window.
                $pendingStall = $this->consultProgressProbe($i, $pendingStall);
                if (($pendingStall['epilogue'] ?? null) === 0) {
                    $this->log("Step $i: the epilogue's budget is spent — the leg ends (0477)");

                    return $this->finish(RunEnd::EpilogueExhausted, self::EPILOGUE_EXHAUSTED);
                }
                if (($pendingStall['recovery'] ?? null) === 'exhausted') {
                    return $this->stalledResult($pendingStall);
                }
                // Loop continues to let LLM process tool output
            } else {
                // No tool call, final response
                $this->log("Step $i: Final response (no tool calls)");

                $finalResponse = $response['content'] ?? '';

                // A declared finite answer has its own judge. Recovery control markers retain
                // their existing terminal meaning; a successful read is never fabricated growth.
                $recoveryMarker = $noticeThisCall !== null && \is_string($finalResponse)
                    && (str_starts_with(trim($finalResponse), self::HOUSE_DEBT_MARKER)
                        || str_starts_with(trim($finalResponse), self::ABANDON_MARKER));
                if ($this->answerJudge !== null && !$recoveryMarker) {
                    return $this->judgeAnswer($this->answerJudge, \is_string($finalResponse) ? $finalResponse : '', $noticeThisCall['receipt'] ?? null);
                }

                // ── THE ENFORCEMENT OF THE FORCED CHOICE (greenhouse decisions/0185) ────────────
                //
                // The previous call carried the stall notice, and this answer produced no tool
                // calls. The choice the notice worded leaves exactly three ways forward from here:
                // declare the debt, abandon the hypothesis, or nothing — and «nothing» ends the
                // leg. This runs BEFORE the degenerate-answer guard (0.15.0) on purpose, and the
                // precedence is deliberate: post-notice, a degenerate answer is neither a tool
                // call nor a marker, and the guard's retry would spend one more model call on
                // exactly the thinking this enforcement exists to refuse. The two guards cannot
                // interfere — the notice path returns or continues, so the retry only ever runs
                // on answers no notice was holding to the choice.
                if ($noticeThisCall !== null) {
                    $declared = trim(\is_string($finalResponse) ? $finalResponse : '');

                    if (str_starts_with($declared, self::HOUSE_DEBT_MARKER)) {
                        // Option B: the debt is named. The content returns VERBATIM — no prefix,
                        // no wrapper — because the caller records the debt from it.
                        $this->log("Step $i: HOUSE_DEBT declared — the leg ends, the caller records it");

                        return $this->finish(RunEnd::HouseDebt, \is_string($finalResponse) ? $finalResponse : $declared);
                    }

                    if (str_starts_with($declared, self::ABANDON_MARKER)) {
                        // Option D: the hypothesis is dropped, the work is not. The assistant turn
                        // is already in `$messages`, where it belongs — history keeps what was
                        // abandoned — and the loop continues under the same measurement.
                        $this->log("Step $i: hypothesis abandoned — the loop continues");
                        $pendingStall = $this->consultProgressProbe($i, $pendingStall);
                        if (($pendingStall['epilogue'] ?? null) === 0) {
                            return $this->finish(RunEnd::EpilogueExhausted, self::EPILOGUE_EXHAUSTED);
                        }
                        if (($pendingStall['recovery'] ?? null) === 'exhausted') {
                            return $this->stalledResult($pendingStall);
                        }

                        continue;
                    }

                    // FINISHING IS A WAY OUT (greenhouse decisions/0476). When the producer marked the
                    // notice `complete` — every tracked item closed with evidence — the plain answer is
                    // the final answer, and it takes the ordinary path below. Measured: without this, a
                    // model whose work was done and verified could only obey the choice by inventing
                    // more work (a scaffold nobody asked for; the whole suite, to produce «evidence»).
                    if (($noticeThisCall['complete'] ?? false) !== true) {
                        // Option E — more prose about the work instead of the work — does not exist.
                        // The leg ends as an honest stall, the receipt riding the answer so the
                        // surface can show why.
                        $this->log("Step $i: post-notice answer took none of the forced options — leg ends stalled");

                        return $this->stalledResult($noticeThisCall);
                    }
                    $this->log("Step $i: post-notice answer with the recorded work complete — a final answer");
                }

                // ── A DEGENERATE ANSWER GETS ONE GUIDED RETRY ───────────────────────────────────
                //
                // Measured twice on a live session (greenhouse, SEQ-308): the model spent its whole
                // completion on reasoning (47591 chars the second time) and answered ONE token. The
                // loop took that token as the final answer — honest, but useless, when the model had
                // ALREADY reasoned out the real answer. The shape is unmistakable: near-empty
                // content AND no tool calls AND large reasoning. On that shape — and only that
                // shape — the same messages go out once more with one appended system line asking
                // for the answer as content. A substantial retry stands; anything else leaves the
                // original standing after exactly two calls, the degeneration surfaced in the log,
                // never hidden. Both calls are real `LlmService` calls, visible to observers and
                // telemetry exactly like any other.
                if ($this->isDegenerateAnswer($response)) {
                    $this->log(sprintf(
                        'Step %d: degenerate answer (content=%d chars trimmed, reasoning=%d chars, no tool calls) — one guided retry',
                        $i,
                        mb_strlen(trim(\is_string($finalResponse) ? $finalResponse : '')),
                        mb_strlen((string) ($response['reasoning_content'] ?? ''))
                    ));

                    $paraElReintento = $paraElModelo;
                    $paraElReintento[] = ['role' => 'system', 'content' => self::DEGENERATE_ANSWER_NUDGE];

                    try {
                        $retry = $this->generateResponse($prompt, $tools, $paraElReintento);
                    } catch (OutputTruncatedException|InputBudgetException $e) {
                        // An incomplete or locally refused retry cannot become a natural final answer.
                        throw $e;
                    } catch (\Throwable $e) {
                        // The guard must never make things worse: a retry that dies leaves the
                        // degenerate-but-honest original standing instead of killing the run.
                        $this->log("Step $i: guided retry failed ({$e->getMessage()}) — the original answer stands");
                        $retry = null;
                    }

                    $retryContent = \is_array($retry) ? ($retry['content'] ?? '') : '';
                    if (\is_string($retryContent) && mb_strlen(trim($retryContent)) >= self::DEGENERATE_CONTENT_MIN_CHARS) {
                        $this->log("Step $i: guided retry recovered a substantial answer");
                        $messages[] = $retry;
                        $finalResponse = $retryContent;
                    } elseif ($retry !== null) {
                        $this->log("Step $i: guided retry also degenerate — the original answer stands, degeneration surfaced");
                    }
                }

                // ── UNA LLAMADA MAL FORMADA NO ES UNA RESPUESTA ─────────────────────────────────
                //
                // Visto en el TUI el 2026-08-04 con qwen3-coder:30b y una petición de una línea. El
                // modelo quiso llamar `plugins_disable` y la emitió COMO TEXTO —`<function=…>`— con el
                // canal `tool_calls` vacío, así que entraba por aquí como respuesta final: se guardó en
                // el stream como lo que el agente contestó, la pantalla le quitó las etiquetas y enseñó
                // «HelloPlugin», y arriba decía «listo». **La herramienta nunca corrió, no hubo pregunta
                // de permiso, y el humano se quedó creyendo que sí.**
                //
                // Es la sustitución de siempre en el peor lugar posible: el INTENTO presentado como el
                // HECHO, y con cara de éxito. Un agente que reporta hecho lo que no hizo es peor que uno
                // que falla.
                //
                // NO SE INTERPRETA Y NO SE EJECUTA. Parsear ese texto sería inventar un contrato de
                // llamada que nadie declaró y que cambia con cada versión del modelo — y ejecutar lo que
                // salga de ahí es correr lo que el modelo escribió en prosa, sin pasar por el esquema
                // que valida argumentos ni por la compuerta que pide permiso.
                if ($this->looksLikeAnUnparsedToolCall($finalResponse)) {
                    $this->log("Step {$i}: respuesta descartada — trae una llamada sin parsear");

                    return $this->finish(RunEnd::InvalidResponse, 'El modelo intentó llamar una herramienta y la escribió como texto en vez de usar '
                        . "el canal de llamadas, así que **no se ejecutó nada**. Nada cambió en esta app.\n\n"
                        . "Lo que devolvió, tal cual:\n\n```\n" . trim($finalResponse) . "\n```");
                }

                // EL RESULTADO CRUDO YA NO SE ANEXA A LA RESPUESTA.
                //
                // Esto pegaba el JSON de cada herramienta bajo un «📊 Datos:» cuando no había
                // renderer, con una heurística de duplicados que buscaba identificadores numéricos
                // de tres a seis dígitos en el texto. Contra datos reales no acertaba —un
                // `plugins_list` devuelve nombres y versiones, no ids— así que el bloque salía SIEMPRE,
                // y quien lo miraba veía dos veces lo mismo: la prosa del modelo y su fuente cruda.
                //
                // Se retira por tres razones, y la tercera es la que decide:
                //
                //   1. El modelo YA transcribe los datos en su respuesta. Anexarlos otra vez no
                //      informa: repite.
                //   2. La heurística no se podía sostener. Setenta líneas de adivinación sin una sola
                //      prueba que las cubriera — se descubrió al ir a quitarlas.
                //   3. **Pintar el dato es trabajo de la superficie, no del modelo.** El resultado
                //      viaja en la proyección de la sesión (`activity.result`), y quien sepa pintarlo
                //      lo arma: el TUI ya construye una tabla con las columnas que la herramienta
                //      devolvió. Una superficie que no sepa, muestra la prosa — que es lo que había
                //      antes de este bloque, sin la duplicación.
                //
                // Lo que el agente contesta vuelve a ser lo que el agente dijo.

                // Prepend tool usage emoji if tools were used (more subtle)
                if (!empty($usedToolNames)) {
                    $finalResponse = "🔧 " . $finalResponse;
                } elseif ($forceRefresh) {
                    $finalResponse = "🔧 " . $finalResponse;
                }

                return $this->finish(RunEnd::FinalAnswer, $finalResponse);
            }
        }

        $this->log("Max steps ($this->maxSteps) reached");

        // AGOTAR EL TECHO NO ES CONTESTAR, y devolverlo como texto lo volvía indistinguible de una
        // respuesta: el TUI lo pintaba con la voz del agente, como si eso fuera lo que dijo. Se
        // conserva la cadena por compatibilidad y se nombra, para que una superficie pueda
        // reconocerla en vez de compararla contra un literal suyo que puede envejecer aparte.
        return $this->finish(RunEnd::StepsExhausted, self::STEPS_EXHAUSTED);
    }
}
