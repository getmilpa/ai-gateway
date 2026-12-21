<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AiGateway\Tests;

use GuzzleHttp\Psr7\Response;
use Milpa\AiGateway\{AgentOrchestrator,LlmService,McpClientService,OutputTruncatedException,RunEnd};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

/**
 * A reply that reaches the output limit gets ONE shortened retry before the leg ends (greenhouse decisions/0542).
 *
 * Rod's live run (evidence/1071, leg 2) spent 8,192 output tokens, ended `output_truncated` and never tried again,
 * with 26,562 tokens of its 49,152 window still free. Nothing from a truncated message ever executes (0334).
 *
 * @internal
 */
final class TruncationRetryTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function transports(): array
    {
        return ['OpenAI buffered' => ['openai', false], 'OpenAI SSE' => ['openai', true], 'Anthropic' => ['anthropic', false]];
    }

    #[DataProvider('transports')]
    public function testOneTruncationIsRetriedOnceShorterAndTheRecoveredCallsRun(string $provider, bool $stream): void
    {
        $bodies = [];
        $client = $this->client($provider, $stream, $bodies, ['truncated', 'tools', 'final']);
        $mcp = $this->mcp(self::exactly(2));

        $loop = new AgentOrchestrator($this->gateway($client, $provider, $stream), $mcp, maxSteps: 4, contextTokens: 49152, outputTokens: 8192);

        self::assertStringEndsWith('Complete.', $loop->run('Perform both writes.'));
        self::assertCount(3, $bodies, 'the truncated call, ONE retry, then the next step');
        self::assertSame(RunEnd::FinalAnswer, $loop->termination()?->reason);

        $retry = $bodies[1];
        $last = $this->lastUserLine($provider, $retry);
        self::assertStringContainsString('reached the output limit of 8192 tokens', $last);
        self::assertStringContainsString('Nothing from it was executed', $last);
        self::assertStringContainsString('one small section or one bounded tool call', $last);
        self::assertStringNotContainsString('partial_only', json_encode($retry, JSON_THROW_ON_ERROR));
        self::assertSame(16384, $this->limit($provider, $retry), 'the window has room: the retry gets twice the reserve');

        self::assertStringNotContainsString('reached the output limit', json_encode($bodies[2], JSON_THROW_ON_ERROR), 'the nudge rides the retry only');
    }

    #[DataProvider('transports')]
    public function testTwoTruncationsInARowStopHonestlyAndRunNothing(string $provider, bool $stream): void
    {
        $bodies = [];
        $client = $this->client($provider, $stream, $bodies, ['truncated', 'truncated', 'final']);
        $loop = new AgentOrchestrator($this->gateway($client, $provider, $stream), $this->mcp(self::never()), maxSteps: 4, contextTokens: 49152, outputTokens: 8192);

        try {
            $loop->run('Perform both writes.');
            self::fail('A second truncation became an answer.');
        } catch (OutputTruncatedException $e) {
            self::assertTrue($e->retried);
            self::assertNull($e->lastStep);
            self::assertSame(16384, $e->maxTokens, 'the limit the RETRY asked for');
            self::assertStringContainsString('after one shortened retry', $e->getMessage());
        }
        self::assertCount(2, $bodies, 'exactly one retry, never a third call');
        self::assertSame(RunEnd::OutputTruncated, $loop->termination()?->reason);
    }

    /**
     * THE RETRY SPENDS A STEP OF THE LEG (Rod, decisions/0542): it is a second model call, and the step budget counts
     * model calls. Two steps: the cut reply and its retry use both, so the retry's tool calls run and the leg ends
     * `steps_exhausted` instead of asking the model a third time.
     */
    public function testTheRetrySpendsAStepOfTheLeg(): void
    {
        $bodies = [];
        $client = $this->client('openai', false, $bodies, ['truncated', 'tools', 'final']);
        $loop = new AgentOrchestrator($this->gateway($client, 'openai', false), $this->mcp(self::exactly(2)), maxSteps: 2, contextTokens: 49152, outputTokens: 8192);

        $loop->run('Perform both writes.');
        self::assertCount(2, $bodies, 'the retry took the second and last step');
        self::assertSame(RunEnd::StepsExhausted, $loop->termination()?->reason);
    }

    /** With no step left there is no retry: the leg ends `output_truncated`, and the exception says it was not retried. */
    public function testWithNoStepLeftThereIsNoRetry(): void
    {
        $bodies = [];
        $client = $this->client('openai', false, $bodies, ['truncated', 'final']);
        $loop = new AgentOrchestrator($this->gateway($client, 'openai', false), $this->mcp(self::never()), maxSteps: 1, contextTokens: 49152, outputTokens: 8192);

        try {
            $loop->run('Answer.');
            self::fail('A truncated reply became an answer with no step left.');
        } catch (OutputTruncatedException $e) {
            self::assertFalse($e->retried);
            self::assertSame(1, $e->lastStep);
            self::assertSame(8192, $e->maxTokens);
        }
        self::assertCount(1, $bodies, 'no step left, no retry');
        self::assertSame(RunEnd::OutputTruncated, $loop->termination()?->reason);
    }

    #[DataProvider('transports')]
    public function testTheTwelfthAndLastStepCannotRetryOrDispatchTheCutCalls(string $provider, bool $stream): void
    {
        $bodies = [];
        $script = [...array_fill(0, 11, 'tools'), 'truncated', 'final'];
        $client = $this->client($provider, $stream, $bodies, $script);
        $loop = new AgentOrchestrator($this->gateway($client, $provider, $stream), $this->mcp(self::exactly(22)), maxSteps: 12);

        try {
            $loop->run('Keep writing until complete.');
            self::fail('A twelfth cut was treated as a complete response.');
        } catch (OutputTruncatedException $e) {
            self::assertSame(12, $e->lastStep);
            self::assertFalse($e->retried);
            self::assertSame(4096, $e->maxTokens);
            self::assertSame($provider === 'anthropic' ? 'max_tokens' : 'length', $e->stopReason);
            self::assertStringContainsString('12/12', $e->getMessage());
        }
        self::assertCount(12, $bodies);
        self::assertSame(RunEnd::OutputTruncated, $loop->termination()?->reason);
        self::assertStringNotContainsString('reached the output limit', json_encode($bodies, JSON_THROW_ON_ERROR));
    }

    public function testTheRetryIsPerCallNotPerLeg(): void
    {
        $bodies = [];
        $client = $this->client('openai', false, $bodies, ['truncated', 'tools', 'truncated', 'final']);
        $loop = new AgentOrchestrator($this->gateway($client, 'openai', false), $this->mcp(self::exactly(2)), maxSteps: 4, contextTokens: 49152, outputTokens: 8192);

        self::assertStringEndsWith('Complete.', $loop->run('Perform both writes.'));
        self::assertCount(4, $bodies);
    }

    public function testWithoutAKnownWindowTheRetryKeepsTheSameLimit(): void
    {
        $bodies = [];
        $client = $this->client('openai', false, $bodies, ['truncated', 'final']);
        $loop = new AgentOrchestrator($this->gateway($client, 'openai', false), $this->mcp(self::never()));

        self::assertStringEndsWith('Complete.', $loop->run('Answer.'));
        self::assertStringContainsString('one small section or one bounded tool call', $this->lastUserLine('openai', $bodies[1]));
        self::assertSame([4096, 4096], array_map(fn (array $b): int => $this->limit('openai', $b), $bodies));
    }

    public function testTheRetryNeverAsksForMoreThanTheWindowLeaves(): void
    {
        $bodies = [];
        $client = $this->client('openai', false, $bodies, ['truncated', 'final'], promptTokens: 9000);
        // 16,384 window, 4,096 reserve; the provider counted the request at ~9,000 tokens: 2× the
        // reserve (8,192) does not fit, the room left (minus the safety margin) does — and never
        // less than the reserve itself.
        $loop = new AgentOrchestrator($this->gateway($client, 'openai', false), $this->mcp(self::never()), contextTokens: 16384, outputTokens: 4096);

        self::assertStringEndsWith('Complete.', $loop->run('Answer.', str_repeat('protected context ', 1500)));
        $limit = $this->limit('openai', $bodies[1]);
        self::assertGreaterThanOrEqual(4096, $limit);
        self::assertLessThan(8192, $limit);
        self::assertLessThanOrEqual(16384 - 9000, $limit);
    }

    /**
     * @param list<array<string, mixed>>        $bodies
     * @param list<'truncated'|'tools'|'final'> $script
     */
    private function client(string $provider, bool $stream, array &$bodies, array $script, int $promptTokens = 3): ClientInterface
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('sendRequest')->willReturnCallback(function (RequestInterface $request) use (&$bodies, $script, $provider, $stream, $promptTokens): Response {
            $bodies[] = json_decode((string) $request->getBody(), true);
            $kind = $script[\count($bodies) - 1] ?? 'final';

            return $this->response($provider, $stream, $kind, $promptTokens);
        });

        return $client;
    }

    private function mcp(mixed $calls): McpClientService
    {
        $mcp = $this->createMock(McpClientService::class);
        $mcp->method('getToolSummaries')->willReturn([['name' => 'write', 'description' => 'Write', 'inputSchema' => []]]);
        $mcp->expects($calls)->method('callTool')->willReturnCallback(static function (string $name, array $args): array {
            self::assertSame('write', $name);
            self::assertSame([], $args, 'No arguments from a cut response are executable.');
            return ['ok' => true];
        });

        return $mcp;
    }

    private function gateway(ClientInterface $client, string $provider, bool $stream): LlmService
    {
        return new LlmService('', 'fixture-model', $provider, httpClient: $client, onStreamChunk: $stream ? static function (string $piece): void {
        } : null);
    }

    /** @param array<string, mixed> $body */
    private function limit(string $provider, array $body): int
    {
        return (int) $body[$provider === 'openai' ? 'max_completion_tokens' : 'max_tokens'];
    }

    /** @param array<string, mixed> $body */
    private function lastUserLine(string $provider, array $body): string
    {
        $messages = $body['messages'];
        $last = end($messages);
        self::assertSame('user', $last['role'], 'a user-role line: qwen rejects a system message that is not first');

        return \is_string($last['content']) ? $last['content'] : json_encode($last['content'], JSON_THROW_ON_ERROR);
    }

    /** @param 'truncated'|'tools'|'final' $kind */
    private function response(string $provider, bool $stream, string $kind, int $promptTokens): Response
    {
        $tools = $kind !== 'final';
        $truncated = $kind === 'truncated';
        $calls = array_map(static fn (int $id): array => ['id' => 'call-' . $id, 'type' => 'function', 'function' => ['name' => 'write', 'arguments' => $truncated ? '{"partial_only":true}' : '{}']], [1, 2]);
        $message = ['role' => 'assistant', 'content' => $tools ? '' : 'Complete.'];
        if ($tools) {
            $message['tool_calls'] = $calls;
        }
        $reason = $truncated ? 'length' : ($tools ? 'tool_calls' : 'stop');
        if ($provider === 'anthropic') {
            $content = $tools ? array_map(static fn (array $call): array => ['type' => 'tool_use', 'id' => $call['id'], 'name' => 'write', 'input' => $truncated ? ['partial_only' => true] : new \stdClass()], $calls) : [['type' => 'text', 'text' => 'Complete.']];

            return new Response(200, [], json_encode(['content' => $content, 'stop_reason' => $truncated ? 'max_tokens' : ($tools ? 'tool_use' : 'end_turn'), 'usage' => ['input_tokens' => $promptTokens, 'output_tokens' => 7]], JSON_THROW_ON_ERROR));
        }
        $usage = ['prompt_tokens' => $promptTokens, 'completion_tokens' => 7];
        if (!$stream) {
            return new Response(200, [], json_encode(['choices' => [['message' => $message, 'finish_reason' => $reason]], 'usage' => $usage], JSON_THROW_ON_ERROR));
        }
        foreach ($message['tool_calls'] ?? [] as $i => $call) {
            $message['tool_calls'][$i]['index'] = $i;
        }

        return new Response(
            200,
            ['Content-Type' => 'text/event-stream'],
            'data: ' . json_encode(['choices' => [['delta' => $message, 'finish_reason' => null]]]) . "\n\n"
            . 'data: ' . json_encode(['choices' => [['finish_reason' => $reason]]]) . "\n\n"
            . 'data: ' . json_encode(['choices' => [], 'usage' => $usage]) . "\n\ndata: [DONE]\n\n"
        );
    }
}
