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

use Psr\Http\Message\StreamInterface;

/**
 * Stateless wire codec translating tool schemas, Anthropic messages/responses,
 * provider usage blocks, and OpenAI-compatible SSE streams to one canonical shape.
 */
final class ProviderWireCodec
{
    /**
     * Read an OpenAI-compatible SSE stream incrementally, invoking `$onChunk` once per real
     * delta and assembling the same assistant message array returned by the buffered path.
     *
     * @param \Closure(string, string=): void $onChunk       Fired per delta: `(piece, kind)` where kind is
     *                                                       'content' or 'reasoning'.
     * @param array<string, mixed>|null       $usage         Out-param: provider usage block from the final chunk.
     * @param string|null                     $finishReason  Out-param: final choice reason, never overwritten by usage-only chunks.
     * @param string|null                     $answeredModel Out-param: model reported by the answering chunks.
     *
     * @return array<string, mixed>
     */
    public static function consumeOpenAiStream(
        StreamInterface $body,
        \Closure $onChunk,
        ?array &$usage = null,
        ?string &$finishReason = null,
        ?string &$answeredModel = null,
    ): array {
        $usage = null;
        $finishReason = null;
        $answeredModel = null;
        $content = '';
        $reasoning = '';
        /** @var array<int, array{id: string, type: string, function: array{name: string, arguments: string}}> $toolCalls */
        $toolCalls = [];
        $buffer = '';

        $handle = static function (string $line) use (&$content, &$reasoning, &$toolCalls, &$usage, &$finishReason, &$answeredModel, $onChunk): void {
            if (!str_starts_with($line, 'data:')) {
                return;
            }
            $data = trim(substr($line, \strlen('data:')));
            if ($data === '' || $data === '[DONE]') {
                return;
            }
            $json = json_decode($data, true);
            if (!\is_array($json)) {
                return;
            }
            if (isset($json['usage']) && \is_array($json['usage'])) {
                $usage = $json['usage'];
            }
            if (\is_string($json['model'] ?? null) && $json['model'] !== '') {
                $answeredModel = $json['model'];
            }
            if (\is_string($json['choices'][0]['finish_reason'] ?? null)) {
                $finishReason = $json['choices'][0]['finish_reason'];
            }

            $delta = $json['choices'][0]['delta'] ?? null;
            if (!\is_array($delta)) {
                return;
            }

            $fired = false;
            if (isset($delta['reasoning_content']) && \is_string($delta['reasoning_content']) && $delta['reasoning_content'] !== '') {
                $reasoning .= $delta['reasoning_content'];
                $onChunk($delta['reasoning_content'], 'reasoning');
            }
            if (isset($delta['content']) && \is_string($delta['content']) && $delta['content'] !== '') {
                $content .= $delta['content'];
                $onChunk($delta['content'], 'content');
                $fired = true;
            }

            foreach ($delta['tool_calls'] ?? [] as $tc) {
                $i = (int) ($tc['index'] ?? 0);
                $toolCalls[$i] ??= ['id' => '', 'type' => 'function', 'function' => ['name' => '', 'arguments' => '']];
                if (isset($tc['id'])) {
                    $toolCalls[$i]['id'] = (string) $tc['id'];
                }
                if (isset($tc['type'])) {
                    $toolCalls[$i]['type'] = (string) $tc['type'];
                }
                if (isset($tc['function']['name'])) {
                    $toolCalls[$i]['function']['name'] .= (string) $tc['function']['name'];
                }
                if (isset($tc['function']['arguments'])) {
                    $toolCalls[$i]['function']['arguments'] .= (string) $tc['function']['arguments'];
                }
                if (!$fired) {
                    $onChunk('');
                    $fired = true;
                }
            }
        };

        while (!$body->eof()) {
            $buffer .= $body->read(8192);
            while (($nl = strpos($buffer, "\n")) !== false) {
                $handle(rtrim(substr($buffer, 0, $nl), "\r"));
                $buffer = substr($buffer, $nl + 1);
            }
        }
        if ($buffer !== '') {
            $handle(rtrim($buffer, "\r"));
        }

        $message = ['role' => 'assistant', 'content' => $content];
        if ($toolCalls !== []) {
            $message['tool_calls'] = array_values($toolCalls);
        }
        if ($reasoning !== '') {
            $message['reasoning_content'] = $reasoning;
        }

        return $message;
    }

    /**
     * Adapt OpenAI-shaped conversation messages into Anthropic's top-level system prompt
     * and alternating user/assistant content-block array.
     *
     * @param list<array<string, mixed>> $messages
     *
     * @return array{system: string, messages: list<array<string, mixed>>}
     */
    public static function adaptAnthropicMessages(array $messages): array
    {
        $systemPrompt = '';
        $filteredMessages = [];

        foreach ($messages as $msg) {
            if ($msg['role'] === 'system') {
                $systemPrompt .= $msg['content'] . "\n";
            } elseif ($msg['role'] === 'tool') {
                $filteredMessages[] = [
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'tool_result',
                            'tool_use_id' => $msg['tool_call_id'] ?? 'unknown',
                            'content' => $msg['content'] ?? '',
                        ],
                    ],
                ];
            } elseif ($msg['role'] === 'assistant' && isset($msg['tool_calls'])) {
                $content = [];
                if (!empty($msg['content'])) {
                    $content[] = ['type' => 'text', 'text' => $msg['content']];
                }
                foreach ($msg['tool_calls'] as $toolCall) {
                    $input = json_decode($toolCall['function']['arguments'], true);
                    if (empty($input) || !\is_array($input)) {
                        $input = new \stdClass();
                    }
                    $content[] = [
                        'type' => 'tool_use',
                        'id' => $toolCall['id'],
                        'name' => $toolCall['function']['name'],
                        'input' => $input,
                    ];
                }
                $filteredMessages[] = ['role' => 'assistant', 'content' => $content];
            } else {
                $filteredMessages[] = $msg;
            }
        }

        return ['system' => trim($systemPrompt), 'messages' => $filteredMessages];
    }

    /**
     * Decode Anthropic content blocks (`text` and `tool_use`) into one OpenAI-shaped
     * assistant message.
     *
     * @param array<string, mixed>     $body
     * @param (\Closure(string): void) $log
     *
     * @return array<string, mixed>
     */
    public static function decodeAnthropicMessage(array $body, \Closure $log): array
    {
        $content = '';
        $toolCalls = [];

        foreach ($body['content'] as $block) {
            if ($block['type'] === 'text') {
                $content .= $block['text'];
            } elseif ($block['type'] === 'tool_use') {
                $inputJson = json_encode($block['input'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $log("TOOL_USE block: name={$block['name']}, input_length=" . \strlen($inputJson));
                $log('TOOL_USE input keys: ' . implode(', ', array_keys($block['input'] ?? [])));
                $log('TOOL_USE full input: ' . $inputJson);

                $toolCalls[] = [
                    'id' => $block['id'],
                    'type' => 'function',
                    'function' => [
                        'name' => $block['name'],
                        'arguments' => $inputJson,
                    ],
                ];
            }
        }

        $message = ['role' => 'assistant', 'content' => $content];
        if ($toolCalls !== []) {
            $message['tool_calls'] = $toolCalls;
        }

        return $message;
    }

    /**
     * Collapse either provider's usage block to one canonical shape, or `null` when unrecognized.
     *
     * @param array<string, mixed>|null $raw
     *
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int, cached_tokens?: int}|null
     */
    public static function normalizeUsage(?array $raw): ?array
    {
        if ($raw === null) {
            return null;
        }

        if (isset($raw['prompt_tokens']) || isset($raw['completion_tokens'])) {
            $prompt = (int) ($raw['prompt_tokens'] ?? 0);
            $completion = (int) ($raw['completion_tokens'] ?? 0);
            $usage = [
                'prompt_tokens' => $prompt,
                'completion_tokens' => $completion,
                'total_tokens' => (int) ($raw['total_tokens'] ?? ($prompt + $completion)),
            ];
            $cached = $raw['prompt_tokens_details']['cached_tokens'] ?? null;
            if (\is_int($cached)) {
                $usage['cached_tokens'] = $cached;
            }

            return $usage;
        }

        if (isset($raw['input_tokens']) || isset($raw['output_tokens'])) {
            $prompt = (int) ($raw['input_tokens'] ?? 0);
            $completion = (int) ($raw['output_tokens'] ?? 0);
            $usage = [
                'prompt_tokens' => $prompt,
                'completion_tokens' => $completion,
                'total_tokens' => $prompt + $completion,
            ];
            $cached = $raw['cache_read_input_tokens'] ?? null;
            if (\is_int($cached)) {
                $usage['cached_tokens'] = $cached;
            }

            return $usage;
        }

        return null;
    }

    /**
     * Format native MCP tool summaries for OpenAI function calling.
     *
     * @param list<array<string, mixed>> $mcpTools
     *
     * @return list<array<string, mixed>>
     */
    public static function formatToolsForOpenAi(array $mcpTools): array
    {
        $formatted = [];
        foreach ($mcpTools as $tool) {
            $formatted[] = [
                'type' => 'function',
                'function' => [
                    'name' => $tool['name'],
                    'description' => $tool['description'],
                    'parameters' => $tool['inputSchema'],
                ],
            ];
        }

        return $formatted;
    }

    /**
     * Format native MCP tool summaries for Anthropic's `input_schema` shape.
     *
     * @param list<array<string, mixed>> $mcpTools
     *
     * @return list<array<string, mixed>>
     */
    public static function formatToolsForAnthropic(array $mcpTools): array
    {
        $formatted = [];
        foreach ($mcpTools as $tool) {
            $inputSchema = $tool['inputSchema'] ?? [];

            if (!isset($inputSchema['type'])) {
                $inputSchema['type'] = 'object';
            }
            if (!isset($inputSchema['properties']) || empty($inputSchema['properties'])) {
                $inputSchema['properties'] = new \stdClass();
            }

            $formatted[] = [
                'name' => $tool['name'],
                'description' => $tool['description'],
                'input_schema' => $inputSchema,
            ];
        }

        return $formatted;
    }
}
