<?php

/**
 * A run can open with a tool call its caller already holds, instead of buying it from the model again.
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

namespace Milpa\AiGateway\Tests;

use Milpa\AiGateway\{AgentOrchestrator, LlmService, McpClientService, RunEnd};
use Milpa\ToolRuntime\Gate\ToolCallRefused;
use PHPUnit\Framework\TestCase;

/**
 * The opening move (greenhouse decisions/0577, evidence/1114).
 *
 * A caller sometimes knows, deterministically, the tool call a run must start with: the one it recorded, refused,
 * and whose refusal a person has since lifted. Asking the model for it buys an inference to retype arguments the
 * caller holds byte for byte (greenhouse evidence/1109, call 6: 14,843 tokens and 32 s). With an opening move the
 * loop takes that call as the reply to its first step without contacting the provider, and everything after it is
 * the loop as it always was: the same door, the same recording, the same step count.
 *
 * @guards the opening move is executed through the tool executor, once, as step one, without a provider call —
 *         including under lazyTools for both opening moves and house continuations, unlocking the tool only after it
 *         actually runs; the model then sees the call and its result as its own conversation; a refusal of the door
 *         ends the run as any refusal does; the move spends a step of the ceiling
 *
 * @refuses words put in the model's mouth (an opening move is tool calls, never content); a move played twice; a
 *          move that skips the door; unlocking a denied, refused, unknown, or `describe_tool` move under lazyTools
 */
final class OpeningMoveTest extends TestCase
{
    public function testTheMoveRunsThroughTheDoorWithoutAskingTheModelAndTheModelThenSeesIt(): void
    {
        $executor = $this->createMock(McpClientService::class);
        $executor->method('getToolSummaries')->willReturn([self::tool('make')]);
        $executor->expects(self::once())->method('callTool')->with('make', ['plugin' => 'Blog'])->willReturn('ran in a trial');
        $llm = $this->createMock(LlmService::class);
        $seen = [];
        $llm->expects(self::once())->method('generateResponse')->willReturnCallback(static function (string $prompt, array $tools, array $messages) use (&$seen): array {
            $seen = $messages;

            return ['role' => 'assistant', 'content' => 'Promoted next.'];
        });
        $loop = (new AgentOrchestrator($llm, $executor))->setOpeningMove(self::move('make', ['plugin' => 'Blog']));

        $answer = $loop->run('continue', 'Initial facts.');

        self::assertSame('🔧 Promoted next.', $answer, 'the answer of a run that used tools, as always');
        self::assertSame(RunEnd::FinalAnswer, $loop->termination()->reason);
        self::assertSame(
            [['role' => 'system', 'content' => 'Initial facts.'], ['role' => 'user', 'content' => 'continue'], self::move('make', ['plugin' => 'Blog'])],
            \array_slice($seen, 0, 3),
        );
        self::assertSame('tool', $seen[3]['role']);
        self::assertSame('ran in a trial', $seen[3]['content']);
        self::assertSame('resumed-1', $seen[3]['tool_call_id'] ?? null);
    }

    public function testTheMoveSpendsAStepOfTheCeiling(): void
    {
        $executor = $this->createMock(McpClientService::class);
        $executor->method('getToolSummaries')->willReturn([self::tool('make')]);
        $executor->expects(self::once())->method('callTool')->willReturn('ran in a trial');
        $llm = $this->createMock(LlmService::class);
        $llm->expects(self::never())->method('generateResponse');
        $loop = (new AgentOrchestrator($llm, $executor, 1))->setOpeningMove(self::move('make', ['plugin' => 'Blog']));

        $loop->run('continue');

        self::assertSame(RunEnd::StepsExhausted, $loop->termination()->reason);
    }

    public function testARefusalOfTheDoorEndsTheRunAsAnyRefusalDoes(): void
    {
        $executor = $this->createMock(McpClientService::class);
        $executor->method('getToolSummaries')->willReturn([self::tool('make')]);
        $executor->method('callTool')->willThrowException(new ToolCallRefused('The session asks first.'));
        $llm = $this->createMock(LlmService::class);
        $llm->expects(self::never())->method('generateResponse');
        $loop = (new AgentOrchestrator($llm, $executor))->setOpeningMove(self::move('make', ['plugin' => 'Blog']));

        self::assertSame('The session asks first.', $loop->run('continue'));
        self::assertSame(RunEnd::ToolRefused, $loop->termination()->reason);
    }

    public function testTheMoveIsPlayedOnce(): void
    {
        $called = [];
        $executor = $this->createMock(McpClientService::class);
        $executor->method('getToolSummaries')->willReturn([self::tool('make')]);
        $executor->method('callTool')->willReturnCallback(static function (string $name, array $arguments) use (&$called): string {
            $called[] = $arguments['plugin'] ?? '?';

            return 'ok';
        });
        $llm = $this->createMock(LlmService::class);
        $asked = 0;
        $llm->method('generateResponse')->willReturnCallback(static function () use (&$asked): array {
            return ++$asked === 1 ? self::move('make', ['plugin' => 'Shop'], 'model-1') : ['role' => 'assistant', 'content' => 'Done.'];
        });
        $loop = (new AgentOrchestrator($llm, $executor))->setOpeningMove(self::move('make', ['plugin' => 'Blog']));

        self::assertSame('🔧 Done.', $loop->run('continue'));
        self::assertSame(['Blog', 'Shop'], $called, 'the move opened the run and the model played the rest');
        self::assertSame(2, $asked);

        self::assertSame('Done.', $loop->run('again'));
        self::assertSame(['Blog', 'Shop'], $called, 'a second run of the same loop does not replay it');
        self::assertSame(3, $asked);
    }

    public function testNullWithdrawsTheMove(): void
    {
        $executor = $this->createMock(McpClientService::class);
        $executor->method('getToolSummaries')->willReturn([self::tool('make')]);
        $executor->expects(self::never())->method('callTool');
        $llm = $this->createMock(LlmService::class);
        $llm->expects(self::once())->method('generateResponse')->willReturn(['role' => 'assistant', 'content' => 'Asked.']);
        $loop = (new AgentOrchestrator($llm, $executor))->setOpeningMove(self::move('make', ['plugin' => 'Blog']))->setOpeningMove(null);

        self::assertSame('Asked.', $loop->run('continue'));
    }

    public function testTheOpeningMoveExecutesDirectlyUnderLazyToolsAndUnlocksTheTool(): void
    {
        $executor = $this->createMock(McpClientService::class);
        $executor->method('getToolSummaries')->willReturn([self::tool('capabilities_enable'), self::tool('make')]);
        $executor->expects(self::once())->method('callTool')->with('capabilities_enable', ['capability' => 'milpa/devtools'])->willReturn('{"ok":true}');
        $llm = $this->createMock(LlmService::class);
        $seenTools = [];
        $seenMessages = [];
        $llm->expects(self::once())->method('generateResponse')->willReturnCallback(static function (string $prompt, array $tools, array $messages) use (&$seenTools, &$seenMessages): array {
            $seenTools = array_column($tools, 'name');
            $seenMessages = $messages;

            return ['role' => 'assistant', 'content' => 'DevTools wired.'];
        });

        $loop = (new AgentOrchestrator($llm, $executor, lazyTools: true))
            ->setOpeningMove(self::move('capabilities_enable', ['capability' => 'milpa/devtools']));

        self::assertSame('🔧 DevTools wired.', $loop->run('continue', 'Initial facts.'));
        self::assertSame('{"ok":true}', $seenMessages[3]['content'] ?? null, 'opening move executed instead of returning an auto-describe schema');
        self::assertContains('capabilities_enable', $seenTools, 'executed opening-move tool stays unlocked for the leg');
        self::assertNotContains('make', $seenTools, 'sibling tools stay locked until explicitly described');
    }

    public function testAContinuationMoveExecutesDirectlyUnderLazyTools(): void
    {
        $called = [];
        $executor = $this->createMock(McpClientService::class);
        $executor->method('getToolSummaries')->willReturn([self::tool('make'), self::tool('sandbox_promote')]);
        $executor->method('callTool')->willReturnCallback(static function (string $name, array $args) use (&$called): string {
            $called[] = [$name, $args];

            return $name === 'make' ? 'trial-ready' : 'promoted';
        });
        $llm = $this->createMock(LlmService::class);
        $llm->expects(self::once())->method('generateResponse')->willReturn(['role' => 'assistant', 'content' => 'Landed.']);

        $loop = (new AgentOrchestrator($llm, $executor, lazyTools: true))
            ->setOpeningMove(self::move('make', ['plugin' => 'Blog']))
            ->setContinuation(static fn (string $tool): ?array => $tool === 'make'
                ? [['name' => 'sandbox_promote', 'arguments' => ['workspace' => 'w1']]]
                : null);

        self::assertSame('🔧 Landed.', $loop->run('continue'));
        self::assertSame([
            ['make', ['plugin' => 'Blog']],
            ['sandbox_promote', ['workspace' => 'w1']],
        ], $called, 'both opening move and house continuation execute directly under lazyTools');
    }

    public function testAModelEmittedCallStillAutoDescribesUnderLazyToolsAfterAnOpeningMove(): void
    {
        $executor = $this->createMock(McpClientService::class);
        $executor->method('getToolSummaries')->willReturn([self::tool('capabilities_enable'), self::tool('make')]);
        $executor->expects(self::once())->method('callTool')->with('capabilities_enable', ['capability' => 'milpa/devtools'])->willReturn('wired');
        $llm = $this->createMock(LlmService::class);
        $calls = 0;
        $secondMessages = [];
        $llm->expects(self::exactly(2))->method('generateResponse')->willReturnCallback(static function (string $prompt, array $tools, array $messages) use (&$calls, &$secondMessages): array {
            if (++$calls === 1) {
                return self::move('make', ['plugin' => 'Blog'], 'model-1');
            }
            $secondMessages = $messages;

            return ['role' => 'assistant', 'content' => 'Described first.'];
        });

        $loop = (new AgentOrchestrator($llm, $executor, lazyTools: true))
            ->setOpeningMove(self::move('capabilities_enable', ['capability' => 'milpa/devtools']));

        self::assertSame('🔧 Described first.', $loop->run('continue'));
        $last = $secondMessages[\count($secondMessages) - 1]['content'] ?? '';
        self::assertStringContainsString('"inputSchema"', (string) $last, 'model-emitted undescribed tool still auto-describes without executing');
    }

    public function testAnOpeningMoveNamingAnUnknownToolFailsClosedUnderLazyTools(): void
    {
        $executor = $this->createMock(McpClientService::class);
        $executor->method('getToolSummaries')->willReturn([self::tool('make')]);
        $executor->expects(self::never())->method('callTool');
        $llm = $this->createMock(LlmService::class);
        $seen = [];
        $llm->expects(self::once())->method('generateResponse')->willReturnCallback(static function (string $prompt, array $tools, array $messages) use (&$seen): array {
            $seen = $messages;

            return ['role' => 'assistant', 'content' => 'Handled.'];
        });

        $loop = (new AgentOrchestrator($llm, $executor, lazyTools: true))
            ->setOpeningMove(self::move('ghost_tool', ['x' => 1]));

        self::assertSame('🔧 Handled.', $loop->run('continue'));
        self::assertStringContainsString('no tool named', (string) ($seen[3]['content'] ?? ''), 'unknown opening move fails closed without calling callTool');
    }

    public function testARefusedOrDeniedOpeningMoveDoesNotBypassTheDoorOrUnlockUnderLazyTools(): void
    {
        $refusalExecutor = $this->createMock(McpClientService::class);
        $refusalExecutor->method('getToolSummaries')->willReturn([self::tool('capabilities_enable')]);
        $refusalExecutor->method('callTool')->willThrowException(new ToolCallRefused('The session asks first.'));
        $refusalLlm = $this->createMock(LlmService::class);
        $refusalLlm->expects(self::never())->method('generateResponse');

        $refusedLoop = (new AgentOrchestrator($refusalLlm, $refusalExecutor, lazyTools: true))
            ->setOpeningMove(self::move('capabilities_enable', ['capability' => 'milpa/devtools']));
        self::assertSame('The session asks first.', $refusedLoop->run('continue'));
        self::assertSame(RunEnd::ToolRefused, $refusedLoop->termination()->reason);

        $deniedExecutor = $this->createMock(McpClientService::class);
        $deniedExecutor->method('getToolSummaries')->willReturn([self::tool('capabilities_enable'), self::tool('make')]);
        $deniedExecutor->expects(self::once())->method('callTool')->willThrowException(new \RuntimeException('Missing scope.'));
        $deniedLlm = $this->createMock(LlmService::class);
        $seenTools = [];
        $deniedLlm->expects(self::once())->method('generateResponse')->willReturnCallback(static function (string $prompt, array $tools) use (&$seenTools): array {
            $seenTools = array_column($tools, 'name');

            return ['role' => 'assistant', 'content' => 'Denied cleanly.'];
        });

        $deniedLoop = (new AgentOrchestrator($deniedLlm, $deniedExecutor, lazyTools: true))
            ->setOpeningMove(self::move('capabilities_enable', ['capability' => 'milpa/devtools']));
        self::assertSame('🔧 Denied cleanly.', $deniedLoop->run('continue'));
        self::assertNotContains('capabilities_enable', $seenTools, 'a denied opening move must never unlock the tool for the next step');
    }

    public function testDescribeToolAsOpeningMoveDescribesWithoutCallingCallToolOrDuplicatingSelf(): void
    {
        $executor = $this->createMock(McpClientService::class);
        $executor->method('getToolSummaries')->willReturn([self::tool('make')]);
        $executor->expects(self::never())->method('callTool');
        $llm = $this->createMock(LlmService::class);
        $seenTools = [];
        $seenMessages = [];
        $llm->expects(self::once())->method('generateResponse')->willReturnCallback(static function (string $prompt, array $tools, array $messages) use (&$seenTools, &$seenMessages): array {
            $seenTools = array_column($tools, 'name');
            $seenMessages = $messages;

            return ['role' => 'assistant', 'content' => 'Ready.'];
        });

        $loop = (new AgentOrchestrator($llm, $executor, lazyTools: true))
            ->setOpeningMove(self::move('describe_tool', ['name' => 'make']));

        self::assertSame('🔧 Ready.', $loop->run('continue'));
        self::assertStringContainsString('"inputSchema"', (string) ($seenMessages[3]['content'] ?? ''), 'describe_tool returns the requested schema');
        self::assertContains('make', $seenTools, 'described target becomes unlocked');
        self::assertSame(1, \count(array_keys($seenTools, 'describe_tool', true)), 'describe_tool is never duplicated in the offered catalogue');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notMoves')]
    public function testWordsAreNeverPutInTheModelsMouth(array $notAMove): void
    {
        $loop = new AgentOrchestrator($this->createMock(LlmService::class), $this->createMock(McpClientService::class));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('An opening move is tool calls its caller holds');
        $loop->setOpeningMove($notAMove);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function notMoves(): iterable
    {
        yield 'an answer' => [['role' => 'assistant', 'content' => 'The work is done.']];
        yield 'a call with words beside it' => [['role' => 'assistant', 'content' => 'I will promote it.'] + self::move('make', [])];
        yield 'no calls' => [['role' => 'assistant', 'content' => '', 'tool_calls' => []]];
        yield 'a user turn' => [['role' => 'user'] + self::move('make', [])];
        yield 'a call with no id' => [['role' => 'assistant', 'content' => '', 'tool_calls' => [['type' => 'function', 'function' => ['name' => 'make', 'arguments' => '{}']]]]];
        yield 'a call with no name' => [['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'x', 'type' => 'function', 'function' => ['arguments' => '{}']]]]];
        yield 'a call whose arguments are not JSON text' => [['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'x', 'type' => 'function', 'function' => ['name' => 'make', 'arguments' => ['plugin' => 'Blog']]]]]];
    }

    /** @return array<string, mixed> */
    private static function tool(string $name): array
    {
        return ['name' => $name, 'description' => $name, 'inputSchema' => ['type' => 'object', 'properties' => (object) []]];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private static function move(string $name, array $arguments, string $id = 'resumed-1'): array
    {
        return ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode((object) $arguments)]]]];
    }
}
