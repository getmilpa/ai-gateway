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

use Milpa\ToolRuntime\Contracts\ResultBudget;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Gate\GatedToolCalls;
use Milpa\ToolRuntime\Gate\ToolCallRefused;
use Milpa\ToolRuntime\Rendering\RendererRegistry;
use Milpa\ToolRuntime\ToolResult;

/**
 * Executes one step's tool-call batch through catalogue guards, lazy discovery, the
 * gated tool client, channel rendering, deterministic continuations, and window bounding.
 */
final class ToolCallExecutor
{
    public function __construct(
        private readonly GatedToolCalls $mcpClient,
        private readonly ContextWindowBudget $budget,
        private readonly ?RendererRegistry $rendererRegistry,
        private readonly bool $lazyTools,
    ) {
    }

    /**
     * Execute every tool call in one assistant reply, appending `tool` messages in place
     * and returning either a terminal early exit or deterministic continuation calls.
     *
     * @param list<array<string, mixed>>                                  $toolCalls
     * @param list<array<string, mixed>>                                  $tools
     * @param list<array<string, mixed>>                                  $messages
     * @param list<string>                                                $usedToolNames
     * @param list<string>                                                $unlockedTools
     * @param (\Closure(string, array<string, mixed>, mixed): mixed)|null $continuation
     * @param \Closure(string, mixed, string): void                       $onUnoffered
     * @param \Closure(string): void                                      $log
     * @param bool                                                        $houseMove     true when the house itself played this batch (opening move or continuation), so lazy schema discovery never intercepts a verified call the house already holds
     *
     * @return array{end: ?RunEnd, answer: ?string, lastResult: ?ToolResult, continued: list<mixed>}
     */
    public function executeBatch(
        array $toolCalls,
        array $tools,
        array &$messages,
        array &$usedToolNames,
        array &$unlockedTools,
        ?ToolContext $toolContext,
        ?\Closure $continuation,
        \Closure $onUnoffered,
        \Closure $log,
        int $step,
        bool $houseMove = false,
    ): array {
        $toolNames = array_map(static fn (array $tc): string => (string) $tc['function']['name'], $toolCalls);
        $log("Step $step: 🔧 TOOL CALLS DETECTED (" . \count($toolCalls) . '): ' . implode(', ', $toolNames));

        foreach ($toolNames as $name) {
            if (!\in_array($name, $usedToolNames, true)) {
                $usedToolNames[] = $name;
            }
        }

        $lastResult = null;
        /** @var list<mixed> $continued */
        $continued = [];

        foreach ($toolCalls as $toolCall) {
            $functionName = $toolCall['function']['name'];
            $rawArguments = $toolCall['function']['arguments'] ?? '';

            if (!$this->lazyTools && !\in_array($functionName, array_column($tools, 'name'), true)) {
                $output = "Tool '{$functionName}' was not offered in this step. Choose from the current catalogue: "
                    . implode(', ', array_column($tools, 'name')) . '.';
                $log("Step $step: ⛔ UNOFFERED TOOL '$functionName': no registry call");
                $onUnoffered($functionName, $rawArguments, $output);
                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $toolCall['id'],
                    'name' => $functionName,
                    'content' => $output,
                ];

                continue;
            }

            $log("Step $step: 🔧 RAW ARGUMENTS (length=" . \strlen($rawArguments) . '): ' . substr($rawArguments, 0, 2000));
            $functionArgs = json_decode($rawArguments, true);
            $jsonError = json_last_error();
            if (!\is_array($functionArgs)) {
                $log("Step $step: ⚠ non-array arguments normalized to [] for '$functionName'");
                $functionArgs = [];
            }
            if ($jsonError !== JSON_ERROR_NONE) {
                $log("Step $step: ❌ JSON DECODE ERROR: " . json_last_error_msg());
            }
            $log("Step $step: 🔧 PARSED ARGS keys: " . implode(', ', array_keys($functionArgs)));
            $argsJson = json_encode($functionArgs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $log("Step $step: 🔧 EXECUTING tool='$functionName' args=$argsJson");

            $houseMoveTool = null;
            if ($this->lazyTools && ($functionName === 'describe_tool' || !\in_array($functionName, $unlockedTools, true))) {
                $summaries = $this->mcpClient->getToolSummaries();
                if (
                    $houseMove
                    && \is_string($functionName)
                    && $functionName !== 'describe_tool'
                    && \in_array($functionName, array_column($summaries, 'name'), true)
                ) {
                    $houseMoveTool = $functionName;
                } else {
                    $described = LazyToolCatalogue::describe($functionName, $functionArgs, $summaries, $unlockedTools);
                    if ($described['unlocked'] !== null) {
                        $log("Step $step: 📖 described + unlocked '{$described['unlocked']}'");
                    }
                    $messages[] = ['role' => 'tool', 'tool_call_id' => $toolCall['id'], 'name' => $functionName, 'content' => $described['output']];

                    continue;
                }
            }

            $ran = false;
            $toolResult = null;
            try {
                $resultBudget = ResultBudget::json($this->budget->toolResultBudget());
                $toolResult = $this->mcpClient->callToolWithBudget($functionName, $functionArgs, $resultBudget);

                if ($toolResult instanceof ToolResult) {
                    $lastResult = $toolResult;
                    if ($toolResult->requiresConfirmation()) {
                        $log("Step $step: ⚠️ CONFIRMATION REQUIRED - stopping loop");

                        return [
                            'end' => RunEnd::ConfirmationRequired,
                            'answer' => $this->renderToolResult($toolResult, $toolContext) . "\n\n_Responde **CONFIRMAR** para proceder o **CANCELAR** para abortar._",
                            'lastResult' => $lastResult,
                            'continued' => [],
                        ];
                    }
                    if ($toolResult->isBlocked()) {
                        $log("Step $step: ⛔ BLOCKED BY RULE - stopping loop");

                        return [
                            'end' => RunEnd::Blocked,
                            'answer' => $this->renderToolResult($toolResult, $toolContext),
                            'lastResult' => $lastResult,
                            'continued' => [],
                        ];
                    }
                    $output = $this->renderToolResult($toolResult, $toolContext);
                    $log("Step $step: ✅ TOOL RESULT (ToolResult) '$functionName': " . substr($output, 0, 500));
                } else {
                    $output = \is_string($toolResult) ? $toolResult : $resultBudget->encode($toolResult);
                    $log("Step $step: ✅ TOOL RESULT '$functionName': " . substr($output, 0, 500));

                    $legacyConfirmation = $this->legacyConfirmationMessage($toolResult, $output, $step, $log);
                    if ($legacyConfirmation !== null) {
                        return [
                            'end' => RunEnd::ConfirmationRequired,
                            'answer' => $legacyConfirmation,
                            'lastResult' => $lastResult,
                            'continued' => [],
                        ];
                    }
                }
                $ran = true;
                if ($houseMoveTool !== null && !\in_array($houseMoveTool, $unlockedTools, true)) {
                    $unlockedTools[] = $houseMoveTool;
                }
            } catch (ToolCallRefused $e) {
                if (!$e->optionRemoved) {
                    $log("Step $step: 🚧 TOOL REFUSED '$functionName': " . $e->getMessage());

                    return [
                        'end' => RunEnd::ToolRefused,
                        'answer' => $e->getMessage(),
                        'lastResult' => $lastResult,
                        'continued' => [],
                    ];
                }
                $log("Step $step: 🚧➖ OPTION REMOVED '$functionName': " . $e->getMessage());
                $output = $e->getMessage();
            } catch (\Exception $e) {
                $output = ToolFailureWindow::project($e->getMessage(), $this->budget->toolResultBudget())
                    ?? 'Error executing tool: ' . $e->getMessage();
                $log("Step $step: ❌ TOOL ERROR '$functionName': " . $e->getMessage());
            }

            $follows = $ran && $continuation !== null ? $continuation($functionName, $functionArgs, $toolResult) : null;
            if ($follows !== null) {
                if (!\is_array($follows) || !array_is_list($follows)) {
                    throw new \InvalidArgumentException('A continuation answers with tool calls — a name and its arguments — or nothing.');
                }
                array_push($continued, ...$follows);
            }

            $messages[] = [
                'role' => 'tool',
                'tool_call_id' => $toolCall['id'],
                'name' => $functionName,
                'content' => $this->budget->boundToolResult($output),
            ];
        }

        return ['end' => null, 'answer' => null, 'lastResult' => $lastResult, 'continued' => $continued];
    }

    /**
     * Render a ToolResult using the active channel renderer when available, else JSON.
     */
    public function renderToolResult(ToolResult $result, ?ToolContext $toolContext): string
    {
        if ($this->rendererRegistry !== null && $toolContext !== null) {
            $rendered = $this->rendererRegistry->render($result, $toolContext);

            return \is_string($rendered) ? $rendered : json_encode($rendered, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        return $result->toJson();
    }

    /**
     * @param \Closure(string): void $log
     */
    private function legacyConfirmationMessage(mixed $toolResult, string $output, int $step, \Closure $log): ?string
    {
        $requiresConfirmation = false;
        if (\is_string($toolResult)) {
            $decoded = json_decode($toolResult, true);
            if (\is_array($decoded) && ($decoded['requires_confirmation'] ?? false) === true) {
                $requiresConfirmation = true;
                $log("Step $step: ⚠️ CONFIRMATION REQUIRED - stopping loop");
            }
        } elseif (\is_array($toolResult) && ($toolResult['requires_confirmation'] ?? false) === true) {
            $requiresConfirmation = true;
            $log("Step $step: ⚠️ CONFIRMATION REQUIRED - stopping loop");
        }

        if (!$requiresConfirmation) {
            return null;
        }

        $message = \is_array($toolResult)
            ? ($toolResult['message'] ?? '')
            : (json_decode($toolResult, true)['message'] ?? $output);

        return $message . "\n\n_Responde **CONFIRMAR** para proceder o **CANCELAR** para abortar._";
    }
}
