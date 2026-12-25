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

namespace Milpa\AiGateway\Tests;

use Milpa\AiGateway\ContextWindowBudget;
use Milpa\AiGateway\LazyToolCatalogue;
use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\LlmTransport;
use Milpa\AiGateway\ProviderWireCodec;
use Milpa\AiGateway\ResponseHeuristics;
use PHPUnit\Framework\TestCase;

/**
 * Direct unit coverage for the cohesive collaborators extracted from LlmService
 * and AgentOrchestrator.
 */
final class CollaboratorsUnitTest extends TestCase
{
    public function testParseContextExceededReadsNarrowSignatureOnly(): void
    {
        self::assertSame(
            ['n_prompt_tokens' => 42000, 'n_ctx' => 32768],
            LlmTransport::parseContextExceeded('{"error":{"type":"exceed_context_size_error","n_prompt_tokens":42000,"n_ctx":32768}}'),
        );
        self::assertSame(
            ['n_prompt_tokens' => null, 'n_ctx' => null],
            LlmTransport::parseContextExceeded('{"type":"exceed_context_size_error"}'),
        );
        self::assertNull(LlmTransport::parseContextExceeded('{"error":{"type":"invalid_request_error"}}'));
        self::assertNull(LlmTransport::parseContextExceeded('not json'));
    }

    public function testProviderWireCodecNormalizesUsageAndAnthropicMessages(): void
    {
        self::assertSame(
            ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15, 'cached_tokens' => 4],
            ProviderWireCodec::normalizeUsage([
                'prompt_tokens' => 10,
                'completion_tokens' => 5,
                'prompt_tokens_details' => ['cached_tokens' => 4],
            ]),
        );
        self::assertSame(
            ['prompt_tokens' => 20, 'completion_tokens' => 7, 'total_tokens' => 27, 'cached_tokens' => 9],
            ProviderWireCodec::normalizeUsage([
                'input_tokens' => 20,
                'output_tokens' => 7,
                'cache_read_input_tokens' => 9,
            ]),
        );
        self::assertNull(ProviderWireCodec::normalizeUsage(null));
        self::assertNull(ProviderWireCodec::normalizeUsage(['other' => 1]));

        $adapted = ProviderWireCodec::adaptAnthropicMessages([
            ['role' => 'system', 'content' => 'System rule.'],
            ['role' => 'user', 'content' => 'Hello'],
            ['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => '{"ok":true}'],
        ]);
        self::assertSame('System rule.', $adapted['system']);
        self::assertCount(2, $adapted['messages']);
        self::assertSame('tool_result', $adapted['messages'][1]['content'][0]['type']);
    }

    public function testLazyToolCatalogueProjectsAndUnlocksSchemas(): void
    {
        $summaries = [
            ['name' => 'read_file', 'description' => 'Read a file', 'inputSchema' => ['type' => 'object', 'properties' => ['path' => ['type' => 'string']]]],
            ['name' => 'list_dir', 'description' => 'List files', 'inputSchema' => ['type' => 'object']],
        ];

        $initial = LazyToolCatalogue::project($summaries, []);
        self::assertCount(1, $initial);
        self::assertSame('describe_tool', $initial[0]['name']);

        $unlocked = [];
        $described = LazyToolCatalogue::describe('describe_tool', ['name' => 'read_file'], $summaries, $unlocked);
        self::assertSame('read_file', $described['unlocked']);
        self::assertSame(['read_file'], $unlocked);

        $after = LazyToolCatalogue::project($summaries, $unlocked);
        self::assertCount(2, $after);
        self::assertSame('read_file', $after[0]['name']);

        $missing = LazyToolCatalogue::describe('describe_tool', ['name' => 'unknown'], $summaries, $unlocked);
        self::assertNull($missing['unlocked']);
        self::assertStringContainsString('no tool named', $missing['output']);
    }

    public function testResponseHeuristicsDetectsUnparsedCallsAndDegenerateAnswers(): void
    {
        self::assertTrue(ResponseHeuristics::looksLikeAnUnparsedToolCall('I will run <function=foo>'));
        self::assertFalse(ResponseHeuristics::looksLikeAnUnparsedToolCall('Plain answer about tools.'));

        self::assertTrue(ResponseHeuristics::isDegenerateAnswer([
            'content' => 'ok',
            'reasoning_content' => str_repeat('a', ResponseHeuristics::DEGENERATE_REASONING_MIN_CHARS),
        ]));
        self::assertFalse(ResponseHeuristics::isDegenerateAnswer([
            'content' => 'This is a substantial final answer.',
            'reasoning_content' => str_repeat('a', ResponseHeuristics::DEGENERATE_REASONING_MIN_CHARS),
        ]));

        $this->expectException(\InvalidArgumentException::class);
        ResponseHeuristics::validateOpeningMove(['role' => 'assistant', 'content' => 'words', 'tool_calls' => []]);
    }

    public function testContextWindowBudgetBoundsToolResultsAndValidatesConstructor(): void
    {
        $budget = new ContextWindowBudget(new LlmService('k'), contextTokens: 16384);
        self::assertSame(ContextWindowBudget::DEFAULT_OUTPUT_TOKENS, $budget->reservedOutputTokens());
        self::assertLessThanOrEqual(ContextWindowBudget::MAX_TOOL_RESULT_CHARS, $budget->toolResultBudget());

        $long = str_repeat('x', ContextWindowBudget::MAX_TOOL_RESULT_CHARS + 50);
        self::assertStringContainsString('tool result truncated:', $budget->boundToolResult($long));

        $this->expectException(\InvalidArgumentException::class);
        new ContextWindowBudget(new LlmService('k'), contextTokens: 1000, outputTokens: 1000);
    }
}
