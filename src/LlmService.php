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

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Milpa\ToolRuntime\Contracts\LlmServiceInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Dual-provider LLM client (OpenAI + Anthropic chat-completions), translating each
 * provider's tool-call wire format to and from a single OpenAI-shaped message array.
 */
class LlmService implements LlmServiceInterface
{
    /** Shared client-level timeout (seconds) for the default Guzzle client. */
    private const DEFAULT_TIMEOUT_SECONDS = 600.0;

    private ClientInterface $httpClient;
    private LlmTransport $transport;
    private string $apiKey;
    private string $model;
    private string $provider;
    private ?string $baseUrl;
    private bool $ollamaCloud;
    private ?LoggerInterface $logger;
    private ?ChannelObserver $channelObserver;

    /**
     * The usage the provider spoke for the LAST call, normalized, or null when it spoke none.
     *
     * @var array{prompt_tokens: int, completion_tokens: int, total_tokens: int, cached_tokens?: int}|null
     */
    private ?array $lastUsage = null;
    private ?StructuredOutput $structuredOutput = null;
    private ?string $miniMaxThinking = null;
    private ?string $ollamaReasoningEffort = null;
    private ?bool $openAiThinking = null;

    /**
     * Fires once per real SSE chunk while streaming on OpenAI-compatible endpoints.
     *
     * @var (\Closure(string, string=): void)|null
     */
    private ?\Closure $onStreamChunk;

    /**
     * @param string|null          $baseUrl      Custom compatible endpoint root, or `null` for the public provider API.
     * @param array<string,string> $extraHeaders Additional HTTP headers applied after the provider's own headers.
     */
    public function __construct(
        string $apiKey,
        string $model = 'gpt-4o',
        string $provider = 'openai',
        ?LoggerInterface $logger = null,
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        ?string $baseUrl = null,
        array $extraHeaders = [],
        ?ChannelObserver $channelObserver = null,
        ?\Closure $onStreamChunk = null,
    ) {
        $this->apiKey = $apiKey;
        $this->model = $model;
        $this->provider = strtolower($provider);
        $root = $baseUrl === null ? null : ProviderEndpoint::root($baseUrl);
        $this->ollamaCloud = strtolower($root ?? '') === 'https://ollama.com';
        $this->baseUrl = $this->ollamaCloud ? 'https://ollama.com' : $root;
        $this->logger = $logger;
        $this->channelObserver = $channelObserver;
        $this->onStreamChunk = $onStreamChunk;
        $this->httpClient = $httpClient ?? new Client([
            'timeout' => self::DEFAULT_TIMEOUT_SECONDS,
        ]);

        $psr17Factory = new HttpFactory();
        $this->transport = new LlmTransport(
            $this->httpClient,
            $requestFactory ?? $psr17Factory,
            $streamFactory ?? $psr17Factory,
            $extraHeaders,
            $logger,
            $channelObserver,
        );
    }

    /**
     * Clone the client with an explicit format while retaining its transport and observers.
     * The provider must support this wire option; an HTTP refusal is never retried as plain text.
     * Responses remain unmodified and must still be judged by the caller.
     */
    public function withStructuredOutput(StructuredOutput $output): self
    {
        if ($this->provider !== 'openai' || str_contains($this->model, 'claude')) {
            throw new \InvalidArgumentException('Structured output requires an OpenAI-compatible provider.');
        }
        $client = clone $this;
        $client->structuredOutput = $output;

        return $client;
    }

    /**
     * Explicit MiniMax-M3 thinking mode; omission preserves the provider's default.
     *
     * This controls generation, not reasoning output formatting. Unsupported models/providers
     * fail before transport rather than silently applying a different model's option.
     */
    public function withMiniMaxThinking(string $mode): self
    {
        if ($this->provider !== 'openai' || $this->ollamaCloud || $this->model !== 'MiniMax-M3'
            || !\in_array($mode, ['disabled', 'adaptive'], true)) {
            throw new \InvalidArgumentException('MiniMax thinking requires MiniMax-M3 on the OpenAI-compatible API and disabled or adaptive mode.');
        }
        $client = clone $this;
        $client->miniMaxThinking = $mode;

        return $client;
    }

    /**
     * Explicit reasoning effort for an OpenAI-compatible endpoint.
     *
     * Omission preserves the model's default. This extension remains opt-in: callers that know
     * their endpoint accepts `reasoning_effort` may request it without the gateway guessing from
     * a hostname.
     */
    public function withOllamaReasoningEffort(string $effort): self
    {
        if ($this->provider !== 'openai' || !\in_array($effort, ['low', 'medium', 'high', 'max'], true)) {
            throw new \InvalidArgumentException('Reasoning effort requires an OpenAI-compatible endpoint and low, medium, high or max.');
        }
        $client = clone $this;
        $client->ollamaReasoningEffort = $effort;

        return $client;
    }

    /**
     * Explicitly enable or disable thinking in a compatible OpenAI chat template.
     */
    public function withOpenAiThinking(bool $enabled): self
    {
        if ($this->provider !== 'openai') {
            throw new \InvalidArgumentException('Chat-template thinking requires an OpenAI-compatible endpoint.');
        }
        $client = clone $this;
        $client->openAiThinking = $enabled;

        return $client;
    }

    /**
     * Send a prompt (or a full message history) to the configured provider and
     * return a single OpenAI-shaped assistant message, translating request and
     * response tool-call formats to and from Anthropic's shape when needed.
     *
     * @param list<array<string, mixed>> $tools     Tool summaries in MCP/OpenAI shape
     * @param list<array<string, mixed>> $messages  Full conversation so far; when empty, a single `user` message is built
     * @param int                        $maxTokens Positive output-token limit sent to either provider
     *
     * @return array<string, mixed> An OpenAI-shaped assistant message
     *
     * @throws OutputTruncatedException  When the provider declares an incomplete response
     * @throws ContextExceededException  When the provider rejects an oversized input context
     * @throws \RuntimeException         On provider or transport failures
     * @throws \InvalidArgumentException When the requested limit is not positive
     */
    public function generateResponse(string $prompt, array $tools = [], array $messages = [], int $maxTokens = 4096): array
    {
        if ($maxTokens < 1) {
            throw new \InvalidArgumentException('maxTokens must be positive.');
        }
        $this->lastUsage = null;
        if (empty($messages)) {
            $messages = [
                ['role' => 'user', 'content' => $prompt],
            ];
        }

        if ($this->provider === 'anthropic' || str_contains($this->model, 'claude')) {
            return $this->callAnthropic($tools, $messages, $maxTokens);
        }

        return $this->callOpenAi($tools, $messages, $maxTokens);
    }

    /**
     * Project native summaries to the exact tool array sent to the selected provider.
     *
     * @param list<array<string, mixed>> $tools Native registry summaries
     *
     * @return list<array<string, mixed>> The provider's tool input
     */
    public function toolsForRequest(array $tools): array
    {
        return $this->provider === 'anthropic' || str_contains($this->model, 'claude')
            ? $this->formatToolsForAnthropic($tools)
            : $this->formatToolsForOpenAi($tools);
    }

    /**
     * The usage the provider reported for the most recent call, or null when none was reported.
     *
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int, cached_tokens?: int}|null
     */
    public function lastUsage(): ?array
    {
        return $this->lastUsage;
    }

    /**
     * @param list<array<string, mixed>> $tools
     * @param list<array<string, mixed>> $messages
     *
     * @return array<string, mixed>
     */
    private function callOpenAi(array $tools, array $messages, int $maxTokens): array
    {
        $wireMessages = $this->ollamaCloud
            ? array_map(static fn (array $message): array => array_intersect_key(
                $message,
                array_flip(['role', 'content', 'tool_calls', 'tool_call_id']),
            ), $messages)
            : $messages;
        $payload = [
            'model' => $this->model,
            'messages' => $wireMessages,
            $this->ollamaCloud ? 'max_tokens' : 'max_completion_tokens' => $maxTokens,
        ];

        if ($this->miniMaxThinking !== null) {
            $payload['thinking'] = ['type' => $this->miniMaxThinking];
        }
        if ($this->ollamaReasoningEffort !== null) {
            $payload['reasoning_effort'] = $this->ollamaReasoningEffort;
        }
        if ($this->openAiThinking !== null) {
            $payload['chat_template_kwargs'] = ['enable_thinking' => $this->openAiThinking];
        }
        if ($this->structuredOutput !== null) {
            $payload['response_format'] = $this->structuredOutput->toArray();
        }
        if (!empty($tools)) {
            $payload['tools'] = $this->toolsForRequest($tools);
            if (!$this->ollamaCloud) {
                $payload['tool_choice'] = 'auto';
            }
        }

        $openAiUri = $this->uri('https://api.openai.com', '/v1/chat/completions');
        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type' => 'application/json',
        ];

        $onStreamChunk = $this->onStreamChunk;
        if ($onStreamChunk !== null) {
            $payload['stream'] = true;
            $payload['stream_options'] = ['include_usage' => true];

            return $this->callOpenAiStream($openAiUri, $headers, $payload, $maxTokens, $onStreamChunk);
        }

        try {
            $request = $this->transport->buildJsonRequest($openAiUri, $headers, $payload);

            $transportRetried = false;
            $flakeRetried = false;
            $response = $this->transport->sendWithRetries($request, 'OpenAI', $transportRetried, $flakeRetried);
            $this->transport->assertSuccessStatus($response, 'OpenAI', $request);

            $body = json_decode((string) $response->getBody(), true);
            $this->emitReturn($openAiUri, \is_array($body) ? ($body['usage'] ?? null) : null, \is_array($body) ? ($body['model'] ?? null) : null);
            if (($body['choices'][0]['finish_reason'] ?? null) === 'length') {
                throw new OutputTruncatedException('openai', $maxTokens);
            }
            $message = \is_array($body) ? ($body['choices'][0]['message'] ?? []) : [];
            $this->emitReasoning($openAiUri, \is_array($message) ? $message : []);

            if (!\is_array($message)) {
                return [];
            }

            return $this->tagRetries($message, $transportRetried, $flakeRetried);
        } catch (ClientExceptionInterface $e) {
            throw new \RuntimeException('OpenAI API Error: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @param array<string, string>           $headers
     * @param array<string, mixed>            $payload
     * @param \Closure(string, string=): void $onStreamChunk
     *
     * @return array<string, mixed>
     */
    private function callOpenAiStream(
        string $uri,
        array $headers,
        array $payload,
        int $maxTokens,
        \Closure $onStreamChunk,
    ): array {
        try {
            $request = $this->transport->buildJsonRequest($uri, $headers, $payload);

            $transportRetried = false;
            $flakeRetried = false;
            $response = $this->transport->sendWithRetries($request, 'OpenAI', $transportRetried, $flakeRetried, stream: true);
            $this->transport->assertSuccessStatus($response, 'OpenAI', $request);

            $streamUsage = null;
            $finishReason = null;
            $answeredModel = null;
            $streamMessage = ProviderWireCodec::consumeOpenAiStream(
                $response->getBody(),
                $onStreamChunk,
                $streamUsage,
                $finishReason,
                $answeredModel,
            );
            $this->emitReturn($uri, $streamUsage, $answeredModel);
            if ($finishReason === 'length') {
                throw new OutputTruncatedException('openai', $maxTokens);
            }
            $this->emitReasoning($uri, $streamMessage);

            return $this->tagRetries($streamMessage, $transportRetried, $flakeRetried);
        } catch (OutputTruncatedException|InputBudgetException|TransportRetryExhaustedException|ContextExceededException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \RuntimeException('OpenAI API Error: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @param list<array<string, mixed>> $tools
     * @param list<array<string, mixed>> $messages
     *
     * @return array<string, mixed>
     */
    private function callAnthropic(array $tools, array $messages, int $maxTokens = 4096): array
    {
        $adapted = ProviderWireCodec::adaptAnthropicMessages($messages);
        $payload = [
            'model' => $this->model,
            'messages' => $adapted['messages'],
            'max_tokens' => $maxTokens,
        ];

        if ($adapted['system'] !== '') {
            $payload['system'] = $adapted['system'];
        }
        if (!empty($tools)) {
            $payload['tools'] = $this->toolsForRequest($tools);
        }

        try {
            $anthropicUri = $this->uri('https://api.anthropic.com', '/v1/messages');
            $request = $this->transport->buildJsonRequest($anthropicUri, [
                'x-api-key' => $this->apiKey,
                'anthropic-version' => '2023-06-01',
                'content-type' => 'application/json',
            ], $payload);

            $transportRetried = false;
            $flakeRetried = false;
            $response = $this->transport->sendWithRetries($request, 'Anthropic', $transportRetried, $flakeRetried);
            $this->transport->assertSuccessStatus($response, 'Anthropic', $request);

            $rawBody = (string) $response->getBody();
            $body = json_decode($rawBody, true);
            $this->emitReturn($anthropicUri, \is_array($body) ? ($body['usage'] ?? null) : null, \is_array($body) ? ($body['model'] ?? null) : null);
            $stopReason = $body['stop_reason'] ?? null;
            if ($stopReason === 'max_tokens' || $stopReason === 'model_context_window_exceeded') {
                throw new OutputTruncatedException('anthropic', $maxTokens, $stopReason);
            }

            $this->log('RAW ANTHROPIC RESPONSE: ' . substr($rawBody, 0, 5000));
            $message = ProviderWireCodec::decodeAnthropicMessage($body, $this->log(...));

            return $this->tagRetries($message, $transportRetried, $flakeRetried);
        } catch (ClientExceptionInterface $e) {
            throw new \RuntimeException('Anthropic API Error: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @param array<string, mixed> $message
     *
     * @return array<string, mixed>
     */
    private function tagRetries(array $message, bool $transportRetried, bool $flakeRetried): array
    {
        if ($transportRetried) {
            $message['transport_retried'] = true;
        }
        if ($flakeRetried) {
            $message['provider_flake_retried'] = true;
        }

        return $message;
    }

    private function log(string $message): void
    {
        $this->logger?->debug('[LlmService] ' . $message);
    }

    private function uri(string $defaultBase, string $path): string
    {
        return ($this->baseUrl ?? $defaultBase) . $path;
    }

    /**
     * @param array<string, mixed>|null $rawUsage
     */
    private function emitReturn(string $uri, ?array $rawUsage, mixed $answeredModel = null): void
    {
        $usage = ProviderWireCodec::normalizeUsage($rawUsage);
        $this->lastUsage = $usage;
        if (!$this->channelObserver instanceof ReturnObserver || $usage === null) {
            return;
        }

        $meta = ['model' => $this->model];
        if (\is_string($answeredModel) && $answeredModel !== '' && $answeredModel !== $this->model) {
            $meta = ['model' => $answeredModel, 'requested_model' => $this->model];
        }

        try {
            $this->channelObserver->observeReturn($uri, $meta + ['usage' => $usage]);
        } catch (\Throwable) {
            // Observing a channel must never alter or interrupt it.
        }
    }

    /**
     * @param array<string, mixed> $message
     */
    private function emitReasoning(string $uri, array $message): void
    {
        if (!$this->channelObserver instanceof ReasoningObserver) {
            return;
        }

        $reasoning = $message['reasoning_content'] ?? null;
        if (!\is_string($reasoning) || $reasoning === '') {
            return;
        }

        try {
            $this->channelObserver->observeReasoning($uri, $reasoning);
        } catch (\Throwable) {
            // Observing a channel must never alter or interrupt it.
        }
    }

    /**
     * @param list<array<string, mixed>> $mcpTools
     *
     * @return list<array<string, mixed>>
     */
    private function formatToolsForOpenAi(array $mcpTools): array
    {
        return ProviderWireCodec::formatToolsForOpenAi($mcpTools);
    }

    /**
     * @param list<array<string, mixed>> $mcpTools
     *
     * @return list<array<string, mixed>>
     */
    private function formatToolsForAnthropic(array $mcpTools): array
    {
        return ProviderWireCodec::formatToolsForAnthropic($mcpTools);
    }
}
