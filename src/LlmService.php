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
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;

/**
 * Dual-provider LLM client (OpenAI + Anthropic chat-completions), translating each
 * provider's tool-call wire format to and from a single OpenAI-shaped message array.
 */
class LlmService implements LlmServiceInterface
{
    /**
     * Shared client-level timeout (seconds) for the default Guzzle client.
     *
     * Before the PSR-18 seam, the Anthropic call overrode the client's 60s default with a
     * per-request 600s timeout (`GuzzleHttp\Client::post()`'s `timeout` option) — Claude's
     * tool-use responses can run long. `ClientInterface::sendRequest()` takes only a
     * `RequestInterface`, with no per-call options bag, so that override has no PSR-18
     * equivalent. Rather than force one in, the default client now uses 600s uniformly for
     * both providers — a strictly looser ceiling for OpenAI (never fires sooner than the old
     * 60s did) at the cost of failing slower if OpenAI itself hangs. A caller who wants the
     * old per-provider split back can inject their own `ClientInterface`.
     */
    private const DEFAULT_TIMEOUT_SECONDS = 600.0;

    /**
     * Max characters of a provider's error response body kept in an exception message.
     * The body can carry the same prompt/tool-argument content the {@see SECURITY.md}
     * debug-logging warning covers, so error messages get a bounded excerpt rather than
     * the raw body — enough to diagnose, not a mechanism to bulk-exfiltrate into logs.
     */
    private const MAX_ERROR_BODY_LENGTH = 500;

    /**
     * Backoff before the single transport retry, in microseconds (~2s). Long enough for a
     * connection blip to the model host to pass, short enough that a surface watching the
     * run reads it as a pause, not a death. There is deliberately no exponential machinery
     * behind it: one retry, one backoff, then the truth surfaces.
     */
    private const TRANSPORT_RETRY_BACKOFF_MICROSECONDS = 2_000_000;

    /**
     * The narrow body signature of a provider 500 whose CAUSE is the model's own malformed
     * tool-call output (llama.cpp failing to parse what its model just generated) — measured
     * verbatim on run 10: «Failed to parse tool call arguments as JSON ... missing closing
     * quote» at column 5389 of an inline file body. That flake earns exactly ONE retry; any
     * other 5xx stays final on the first answer.
     */
    private const PROVIDER_FLAKE_SIGNATURE = 'Failed to parse tool call arguments';

    /**
     * How many times the provider-flake 5xx retries before the answer is final. One was not
     * enough: double flakes were measured twice live (runs 11 and 12 — the model breaking its
     * tool-call JSON on consecutive samples, once at column 15,248 and once at column 1,675,
     * so the failure is escape-fumbling at any size, not only length).
     */
    private const MAX_PROVIDER_FLAKE_RETRIES = 2;

    private ClientInterface $httpClient;
    private RequestFactoryInterface $requestFactory;
    private StreamFactoryInterface $streamFactory;
    private string $apiKey;
    private string $model;
    private string $provider;
    private ?string $baseUrl;
    private bool $ollamaCloud;

    /** @var array<string,string> */
    private array $extraHeaders;
    private ?LoggerInterface $logger;
    private ?ChannelObserver $channelObserver;

    /**
     * The usage the provider spoke for the LAST call, normalized, or null when it spoke none.
     * The orchestrator calibrates its size estimate against this count (greenhouse
     * decisions/0514): the provider's own number is the only ruler that cannot under-count.
     *
     * @var array{prompt_tokens: int, completion_tokens: int, total_tokens: int, cached_tokens?: int}|null
     */
    private ?array $lastUsage = null;
    private ?StructuredOutput $structuredOutput = null;
    private ?string $miniMaxThinking = null;
    private ?string $ollamaReasoningEffort = null;
    private ?bool $openAiThinking = null;

    /**
     * Fires ONCE PER REAL SSE CHUNK while the model is answering, so a live surface (the TUI
     * spinner) can advance one frame per fact rather than per clock — honest motion that STOPS
     * if the model stalls (greenhouse evidence/0307, promise `tui-says-what-it-is-doing`). Its
     * presence is also the switch: set → the OpenAI-compatible call streams; null → the call
     * stays the single buffered request it was, byte for byte.
     *
     * @var (\Closure(string, string=): void)|null
     */
    private ?\Closure $onStreamChunk;

    /**
     * @param string|null          $baseUrl      Dónde vive el modelo. `null` es el proveedor público —
     *                                           `api.openai.com` o `api.anthropic.com`— y cualquier otra cosa
     *                                           es un endpoint compatible: un Ollama en la LAN, un vLLM, un
     *                                           proxy corporativo. Sin esto, la única forma de probar el bucle
     *                                           del agente era gastarle tokens a un proveedor público, y la
     *                                           única forma de correrlo con datos que no pueden salir de la
     *                                           casa era no correrlo.
     * @param array<string,string> $extraHeaders Encabezados adicionales para cada llamada — un `Authorization:
     *                                           Basic …` cuando el endpoint local está detrás de auth básica,
     *                                           por ejemplo. Se aplican DESPUÉS de los propios, así que pueden
     *                                           reemplazar el `Authorization` del proveedor a propósito.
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
        // One reading of the base URL for every door (greenhouse decisions/0536): `…/v1` and `…` are one server.
        $root = $baseUrl === null ? null : ProviderEndpoint::root($baseUrl);
        $this->ollamaCloud = strtolower($root ?? '') === 'https://ollama.com';
        $this->baseUrl = $this->ollamaCloud ? 'https://ollama.com' : $root;
        $this->extraHeaders = $extraHeaders;
        $this->logger = $logger;
        $this->channelObserver = $channelObserver;
        $this->onStreamChunk = $onStreamChunk;
        $this->httpClient = $httpClient ?? new Client([
            'timeout' => self::DEFAULT_TIMEOUT_SECONDS,
        ]);

        $psr17Factory = new HttpFactory();
        $this->requestFactory = $requestFactory ?? $psr17Factory;
        $this->streamFactory = $streamFactory ?? $psr17Factory;
    }

    /** Clone the client with an explicit format while retaining its transport and observers.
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
            || !in_array($mode, ['disabled', 'adaptive'], true)) {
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
     * a hostname. That includes Ollama Cloud and local llama.cpp servers with a compatible chat
     * template.
     */
    public function withOllamaReasoningEffort(string $effort): self
    {
        if ($this->provider !== 'openai' || !in_array($effort, ['low', 'medium', 'high', 'max'], true)) {
            throw new \InvalidArgumentException('Reasoning effort requires an OpenAI-compatible endpoint and low, medium, high or max.');
        }
        $client = clone $this;
        $client->ollamaReasoningEffort = $effort;
        return $client;
    }

    /**
     * Explicitly enable or disable thinking in a compatible OpenAI chat template.
     *
     * The gateway does not infer support: omission preserves the endpoint's default, while an
     * explicit choice sends the llama.cpp-compatible `chat_template_kwargs.enable_thinking`
     * value unchanged.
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

    private function log(string $message): void
    {
        $this->logger?->debug("[LlmService] " . $message);
    }

    /**
     * Send a prompt (or a full message history) to the configured provider and
     * return a single OpenAI-shaped assistant message, translating request and
     * response tool-call formats to and from Anthropic's shape when needed.
     *
     * @param list<array<string, mixed>> $tools     Tool summaries in MCP/OpenAI shape
     *                                              (`name`, `description`, `inputSchema`)
     * @param list<array<string, mixed>> $messages  Full conversation so far; when empty,
     *                                              a single `user` message is built from
     *                                              `$prompt`
     * @param int                        $maxTokens Positive output-token limit sent to either provider.
     *
     * @return array<string, mixed> An OpenAI-shaped assistant message (`role`, `content`,
     *                              and optionally `tool_calls`)
     *
     * @throws OutputTruncatedException  When the provider declares an incomplete response.
     * @throws ContextExceededException  When the provider rejects an oversized input context.
     * @throws \RuntimeException         On provider or transport failures.
     * @throws \InvalidArgumentException When the requested limit is not positive.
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
     * Budgeting and transport share this projection: registry metadata such as outputSchema
     * or version does not consume input, while provider wrappers and schema defaults do.
     * This is a pure projection; it neither sends a request nor changes the summaries.
     *
     * @param list<array<string, mixed>> $tools Native registry summaries.
     *
     * @return list<array<string, mixed>> The provider's tool input.
     */
    public function toolsForRequest(array $tools): array
    {
        return $this->provider === 'anthropic' || str_contains($this->model, 'claude')
            ? $this->formatToolsForAnthropic($tools)
            : $this->formatToolsForOpenAi($tools);
    }

    /**
     * The usage the provider reported for the most recent call — its own token count — or null
     * when that call reported none (or failed before a response). Reset at the start of every
     * {@see generateResponse()}, so a stale count never describes a newer request.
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
        // Ollama Cloud exposes the OpenAI chat shape with a smaller request vocabulary. Keep
        // the provider-specific projection at the transport seam so the orchestrator's native
        // conversation and tool catalogue remain unchanged (greenhouse 0952/0953).
        $wireMessages = $this->ollamaCloud
            ? array_map(static fn (array $message): array => array_intersect_key(
                $message,
                array_flip(['role', 'content', 'tool_calls', 'tool_call_id'])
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

        // STREAMING SÓLO CUANDO ALGUIEN MIRA. Con un `onStreamChunk` la respuesta llega por SSE y
        // el callback late una vez por delta real — así el spinner de una superficie viva avanza por
        // hecho, no por reloj (evidence/0307). Sin él, el camino queda IDÉNTICO: una sola petición
        // buffereada. Pedir `stream` sin consumir en vivo no gana nada, así que sólo se pide aquí.
        $onStreamChunk = $this->onStreamChunk;
        if ($onStreamChunk !== null) {
            $payload['stream'] = true;
            // Ask for the usage-only final chunk, so a streamed call reports its token cost the way a buffered
            // one does (greenhouse decisions/0192). Without it a provider may stream the answer and never say
            // what it cost, and a token bar reading the recorded facts finds nothing to count. OpenAI needs
            // this flag; llama.cpp honours it too.
            $payload['stream_options'] = ['include_usage' => true];

            try {
                $request = $this->buildJsonRequest($this->uri('https://api.openai.com', '/v1/chat/completions'), [
                    'Authorization' => 'Bearer ' . $this->apiKey,
                    'Content-Type' => 'application/json',
                ], $payload);

                // PSR-18 `sendRequest()` NO PUEDE STREAMEAR EN VIVO: Guzzle buffea el cuerpo entero
                // antes de volver (su bolsa de opciones no viaja por PSR-18). El streaming vivo exige
                // `GuzzleHttp\ClientInterface::send($req, ['stream' => true])`. Un cliente inyectado
                // que no sea Guzzle (las pruebas) cae al `sendRequest` buffereado: el parser corre
                // igual sobre el cuerpo ya descargado —correcto, sólo que no en vivo—. La división
                // vive en `transmit()`, detrás del reintento de transporte.
                $transportRetried = false;
                $flakeRetried = false;
                $response = $this->sendWithRetries($request, 'OpenAI', $transportRetried, $flakeRetried, stream: true);

                $this->assertSuccessStatus($response, 'OpenAI', $request);

                $streamUsage = null;
                $streamUri = $this->uri('https://api.openai.com', '/v1/chat/completions');
                $finishReason = null;
                $answeredModel = null;
                $streamMessage = $this->consumeOpenAiStream($response->getBody(), $onStreamChunk, $streamUsage, $finishReason, $answeredModel);
                $this->emitReturn($streamUri, $streamUsage, $answeredModel);
                if ($finishReason === 'length') {
                    throw new OutputTruncatedException('openai', $maxTokens);
                }
                $this->emitReasoning($streamUri, $streamMessage);

                if ($transportRetried) {
                    $streamMessage['transport_retried'] = true;
                }
                if ($flakeRetried) {
                    $streamMessage['provider_flake_retried'] = true;
                }

                return $streamMessage;
            } catch (OutputTruncatedException|InputBudgetException $e) {
                throw $e;
            } catch (TransportRetryExhaustedException $e) {
                // Already carries the provider prefix AND the attempt count; wrapping it again
                // would stutter the prefix and bury the count.
                throw $e;
            } catch (ContextExceededException $e) {
                // The type IS the contract: the orchestrator heals on it. Wrapping it in a plain
                // RuntimeException here would blind the streaming path to the one governable 4xx.
                throw $e;
            } catch (\Throwable $e) {
                // `send()` lanza `GuzzleException`, que NO es `ClientExceptionInterface`; se atrapa
                // ancho para conservar el contrato del mensaje que los llamadores esperan.
                throw new \RuntimeException("OpenAI API Error: " . $e->getMessage(), 0, $e);
            }
        }

        try {
            $openAiUri = $this->uri('https://api.openai.com', '/v1/chat/completions');
            $request = $this->buildJsonRequest($openAiUri, [
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Content-Type' => 'application/json',
            ], $payload);

            $transportRetried = false;
            $flakeRetried = false;
            $response = $this->sendWithRetries($request, 'OpenAI', $transportRetried, $flakeRetried);

            $this->assertSuccessStatus($response, 'OpenAI', $request);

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
            if ($transportRetried) {
                $message['transport_retried'] = true;
            }
            if ($flakeRetried) {
                $message['provider_flake_retried'] = true;
            }

            return $message;

        } catch (ClientExceptionInterface $e) {
            throw new \RuntimeException("OpenAI API Error: " . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Reads an OpenAI-compatible SSE body incrementally, firing `$onChunk` once per delta that
     * carries a real fragment, and assembles the SAME `{role, content, tool_calls?}` array the
     * buffered path returns. Tool-call fragments are grouped by their `index`: `function.name`
     * arrives once, `function.arguments` in pieces to concatenate.
     *
     * @param \Closure(string, string=): void $onChunk      Fired per delta: `(piece, kind)` where kind is
     *                                                      'content' (the answer) or 'reasoning' (the thinking).
     * @param array<string, mixed>|null       $usage        Out-param: the provider's own usage block from the
     *                                                      final chunk, when one carried it, else left null.
     * @param string|null                     $finishReason Out-param: the final choice reason, never overwritten by usage-only chunks.
     *
     * @return array<string, mixed>
     */
    private function consumeOpenAiStream(StreamInterface $body, \Closure $onChunk, ?array &$usage = null, ?string &$finishReason = null, ?string &$answeredModel = null): array
    {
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
                return; // comments (':' keep-alive) and blank separators
            }
            $data = trim(substr($line, \strlen('data:')));
            if ($data === '' || $data === '[DONE]') {
                return;
            }
            $json = json_decode($data, true);
            if (!\is_array($json)) {
                return;
            }
            // The usage-only final chunk (OpenAI's `stream_options.include_usage`, and what
            // llama.cpp emits unprompted) carries an empty `choices` and a top-level `usage`. It
            // reaches here before the delta guard would drop it for having no delta.
            if (isset($json['usage']) && \is_array($json['usage'])) {
                $usage = $json['usage'];
            }
            // Every chunk names the model that is answering (greenhouse decisions/0542).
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
                // Fire the chunk callback for the REASONING delta too, tagged so a surface can stream the
                // model's thinking token by token (greenhouse decisions/0190). A callback declared `(string)`
                // ignores the second argument, so this stays backward-compatible with content-only consumers.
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
     * @param list<array<string, mixed>> $tools
     * @param list<array<string, mixed>> $messages
     *
     * @return array<string, mixed>
     */
    private function callAnthropic(array $tools, array $messages, int $maxTokens = 4096): array
    {
        // Adapt messages for Anthropic
        // 1. System prompt is a top-level parameter, not in messages
        // 2. 'tool' role messages must be converted to 'user' with tool_result content blocks
        // 3. Anthropic requires alternating user/assistant messages

        $systemPrompt = '';
        $filteredMessages = [];

        foreach ($messages as $msg) {
            if ($msg['role'] === 'system') {
                $systemPrompt .= $msg['content'] . "\n";
            } elseif ($msg['role'] === 'tool') {
                // Convert OpenAI tool response to Anthropic format
                // Anthropic expects: {role: 'user', content: [{type: 'tool_result', tool_use_id: '...', content: '...'}]}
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
                // Assistant message with tool_calls - convert to Anthropic format
                $content = [];
                if (!empty($msg['content'])) {
                    $content[] = ['type' => 'text', 'text' => $msg['content']];
                }
                foreach ($msg['tool_calls'] as $toolCall) {
                    $input = json_decode($toolCall['function']['arguments'], true);
                    if (empty($input) || !is_array($input)) {
                        $input = new \stdClass(); // Empty object {} for Anthropic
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
                // Regular user/assistant message
                $filteredMessages[] = $msg;
            }
        }

        $payload = [
            'model' => $this->model,
            'messages' => $filteredMessages,
            'max_tokens' => $maxTokens,
        ];

        if (!empty($systemPrompt)) {
            $payload['system'] = trim($systemPrompt);
        }

        if (!empty($tools)) {
            $payload['tools'] = $this->toolsForRequest($tools);
        }

        try {
            $anthropicUri = $this->uri('https://api.anthropic.com', '/v1/messages');
            $request = $this->buildJsonRequest($anthropicUri, [
                'x-api-key' => $this->apiKey,
                'anthropic-version' => '2023-06-01',
                'content-type' => 'application/json',
            ], $payload);

            $transportRetried = false;
            $flakeRetried = false;
            $response = $this->sendWithRetries($request, 'Anthropic', $transportRetried, $flakeRetried);

            $this->assertSuccessStatus($response, 'Anthropic', $request);

            $rawBody = (string) $response->getBody();
            $body = json_decode($rawBody, true);
            $this->emitReturn($anthropicUri, \is_array($body) ? ($body['usage'] ?? null) : null, \is_array($body) ? ($body['model'] ?? null) : null);
            $stopReason = $body['stop_reason'] ?? null;
            if ($stopReason === 'max_tokens' || $stopReason === 'model_context_window_exceeded') {
                throw new OutputTruncatedException('anthropic', $maxTokens, $stopReason);
            }

            // DEBUG: Log raw Anthropic response
            $this->log("RAW ANTHROPIC RESPONSE: " . substr($rawBody, 0, 5000));

            // Map Anthropic response to OpenAI format for consistency in Orchestrator
            // Anthropic returns content: [{type: text, text: ...}, {type: tool_use, ...}]

            $content = '';
            $toolCalls = [];

            foreach ($body['content'] as $block) {
                if ($block['type'] === 'text') {
                    $content .= $block['text'];
                } elseif ($block['type'] === 'tool_use') {
                    // DEBUG: Log the raw input from Anthropic
                    $inputJson = json_encode($block['input'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $this->log("TOOL_USE block: name={$block['name']}, input_length=" . strlen($inputJson));
                    $this->log("TOOL_USE input keys: " . implode(', ', array_keys($block['input'] ?? [])));
                    $this->log("TOOL_USE full input: " . $inputJson);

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
            if (!empty($toolCalls)) {
                $message['tool_calls'] = $toolCalls;
            }
            if ($transportRetried) {
                $message['transport_retried'] = true;
            }
            if ($flakeRetried) {
                $message['provider_flake_retried'] = true;
            }

            return $message;

        } catch (ClientExceptionInterface $e) {
            throw new \RuntimeException("Anthropic API Error: " . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Guard shared by {@see callOpenAi()} and {@see callAnthropic()} against a PSR-18 gap the
     * Guzzle `->post()` call this replaced didn't have: `ClientInterface::sendRequest()` never
     * throws on a 4xx/5xx status — Guzzle's own PSR-18 adapter hardcodes `http_errors => false`
     * for that method — so an HTTP error comes back as an ordinary `ResponseInterface` instead
     * of a `ClientExceptionInterface`. Left unchecked, callers silently got a malformed/empty
     * completion instead of a failure. Mirrors the status check in the sibling transport
     * {@see \Milpa\McpClient\Transports\HttpSseTransport::request()}, adapted to preserve the
     * `"$provider API Error: ..."` message contract this class's callers depend on (see
     * `callOpenAi()`'s and `callAnthropic()`'s `ClientExceptionInterface` catches).
     *
     * @throws ContextExceededException when the status is 400 and the body carries the narrow
     *                                  exceed-context signature — same message, typed so the
     *                                  orchestrator can heal it
     * @throws ProviderRefusedException for every other response status >= 400 — a RuntimeException
     *                                  with the same message, carrying the status and the endpoint
     */
    private function assertSuccessStatus(ResponseInterface $response, string $provider, RequestInterface $request): void
    {
        $statusCode = $response->getStatusCode();
        if ($statusCode < 400) {
            return;
        }

        $reason = trim($response->getReasonPhrase());
        $status = $reason !== '' ? "{$statusCode} {$reason}" : (string) $statusCode;
        $body = (string) $response->getBody();

        $message = sprintf(
            '%s API Error: HTTP %s - %s',
            $provider,
            $status,
            $this->truncateErrorBody($body)
        );

        // THE ONE GOVERNABLE 4xx GETS A TYPE, NOTHING ELSE CHANGES. A 400 whose body carries
        // the exceed-context signature is the provider MEASURING the request — the orchestrator
        // owns re-projection and can act on those numbers (greenhouse fixture run 12). The
        // message is byte-identical to the untyped path, and every other status keeps the plain
        // RuntimeException, so consumers catching the base class see zero change.
        if ($statusCode === 400) {
            $exceeded = $this->parseContextExceeded($body);
            if ($exceeded !== null) {
                throw new ContextExceededException($message, $exceeded['n_prompt_tokens'], $exceeded['n_ctx']);
            }
        }

        throw new ProviderRefusedException($message, $statusCode, ProviderEndpoint::shown((string) $request->getUri()));
    }

    /**
     * Parse a 400 body for the NARROW exceed-context signature and nothing wider: the decoded
     * error object (nested under `error`, or the body itself) must declare
     * `"type":"exceed_context_size_error"` — the discriminator llama.cpp's OpenAI-compat layer
     * speaks, measured verbatim on run 12. `n_prompt_tokens`/`n_ctx` are carried when present
     * and integer; anything the provider did not say stays `null`, never a fabricated number.
     * Any other body — a different type, a non-JSON error page — is not this failure.
     *
     * @return array{n_prompt_tokens: int|null, n_ctx: int|null}|null the provider's numbers, or
     *                                                                `null` when the body is not
     *                                                                the exceed-context error
     */
    private function parseContextExceeded(string $body): ?array
    {
        $decoded = json_decode($body, true);
        if (!\is_array($decoded)) {
            return null;
        }

        $error = \is_array($decoded['error'] ?? null) ? $decoded['error'] : $decoded;
        if (($error['type'] ?? null) !== 'exceed_context_size_error') {
            return null;
        }

        $nPrompt = $error['n_prompt_tokens'] ?? null;
        $nCtx = $error['n_ctx'] ?? null;

        return [
            'n_prompt_tokens' => \is_int($nPrompt) ? $nPrompt : null,
            'n_ctx' => \is_int($nCtx) ? $nCtx : null,
        ];
    }

    /**
     * Put one request on the wire, honoring the streaming split {@see callOpenAi()} needs:
     * live streaming requires Guzzle's own `send($request, ['stream' => true])` (PSR-18 has
     * no options bag), and any other client falls back to the buffered `sendRequest()`.
     */
    private function transmit(RequestInterface $request, bool $stream): ResponseInterface
    {
        if ($stream && $this->httpClient instanceof \GuzzleHttp\ClientInterface) {
            return $this->httpClient->send($request, ['stream' => true]);
        }

        return $this->httpClient->sendRequest($request);
    }

    /**
     * Did this throwable happen on the WIRE, before any HTTP response existed?
     *
     * Only that shape is retryable: PSR-18 reserves {@see \Psr\Http\Client\NetworkExceptionInterface}
     * for it, and Guzzle's default client surfaces connection refused/reset, timeout and DNS
     * failures as `ConnectException` (which implements that interface). The streaming path's
     * `send()` speaks Guzzle's own hierarchy, so a Guzzle exception that never carried a
     * response counts too. Anything carrying an HTTP response — a `BadResponseException`, or
     * the plain `ResponseInterface` the buffered path checks via {@see assertSuccessStatus()} —
     * is the provider SPEAKING, not the wire failing, and is never classified as transport:
     * retrying a 400 context-exceeded is waste that masks truth.
     */
    private function isTransportFailure(\Throwable $e): bool
    {
        if ($e instanceof \Psr\Http\Client\NetworkExceptionInterface) {
            return true;
        }
        if ($e instanceof \GuzzleHttp\Exception\BadResponseException) {
            return false; // an HTTP response arrived; its status is the provider's answer
        }
        if ($e instanceof \GuzzleHttp\Exception\RequestException) {
            return $e->getResponse() === null;
        }

        return $e instanceof \GuzzleHttp\Exception\TransferException;
    }

    /**
     * Send one request through the transport retry AND the provider-flake retry: a 5xx whose
     * body carries {@see self::PROVIDER_FLAKE_SIGNATURE} (the model's own malformed tool-call
     * output) is retried exactly once — new sampling usually yields well-formed output — while
     * any other 5xx throws immediately in the same format {@see assertSuccessStatus()} uses,
     * and every 4xx returns untouched for the caller's own status guard (a context-exceeded
     * 400 must surface verbatim, never retried). Out-params report both retries so the caller
     * can note them on the result and the record stays honest.
     *
     * @param bool $transportRetried out-param: the single transport retry was used
     * @param bool $flakeRetried     out-param: the single provider-flake retry was used
     */
    private function sendWithRetries(RequestInterface $request, string $provider, bool &$transportRetried, bool &$flakeRetried, bool $stream = false): ResponseInterface
    {
        $flakeRetried = false;
        $response = $this->sendWithTransportRetry($request, $provider, $transportRetried, $stream);
        if ($response->getStatusCode() < 500) {
            return $response;
        }

        $body = (string) $response->getBody();
        for ($flake = 1; $flake <= self::MAX_PROVIDER_FLAKE_RETRIES; ++$flake) {
            if (! str_contains($body, self::PROVIDER_FLAKE_SIGNATURE)) {
                break;
            }
            $this->log("provider output flake ({$provider} 5xx: malformed model tool-call), retry {$flake} of " . self::MAX_PROVIDER_FLAKE_RETRIES . ' after backoff');
            usleep(self::TRANSPORT_RETRY_BACKOFF_MICROSECONDS);
            if ($request->getBody()->isSeekable()) {
                $request->getBody()->rewind();
            }
            $flakeRetried = true;

            $nextTransport = false;
            $response = $this->sendWithTransportRetry($request, $provider, $nextTransport, $stream);
            $transportRetried = $transportRetried || $nextTransport;
            if ($response->getStatusCode() < 500) {
                return $response;
            }
            $body = (string) $response->getBody();
        }

        $reason = trim($response->getReasonPhrase());
        $status = $reason !== '' ? "{$response->getStatusCode()} {$reason}" : (string) $response->getStatusCode();

        throw new ProviderRefusedException(sprintf(
            '%s API Error: HTTP %s - %s',
            $provider,
            $status,
            $this->truncateErrorBody($body)
        ), $response->getStatusCode(), ProviderEndpoint::shown((string) $request->getUri()));
    }

    /**
     * Send one request, retrying the SAME request exactly once after a short backoff when the
     * first attempt failed at the TRANSPORT level — the measured Desktop death where a
     * connection blip mid-call surfaced as a dead stop although the session resumed fine
     * seconds later. `$retried` reports (out-param) whether the retry happened, so the caller
     * can note it on the result and the record stays honest. Never more than one retry: both
     * attempts failing raises {@see TransportRetryExhaustedException}, whose message names
     * that two attempts were made. A non-transport throwable is rethrown untouched on either
     * attempt, and an HTTP response of any status returns as-is for the caller's own status
     * guard — this seam never eats a provider's answer.
     *
     * @param bool $retried out-param: true when the single transport retry was used
     *
     * @throws TransportRetryExhaustedException when both attempts fail at the transport level
     */
    private function sendWithTransportRetry(RequestInterface $request, string $provider, bool &$retried, bool $stream = false): ResponseInterface
    {
        $retried = false;

        try {
            return $this->transmit($request, $stream);
        } catch (\Throwable $first) {
            if (!$this->isTransportFailure($first)) {
                throw $first;
            }

            $this->log("transport failure ({$first->getMessage()}), retrying once after backoff");
            usleep(self::TRANSPORT_RETRY_BACKOFF_MICROSECONDS);

            // The same request goes out again; a consumed body stream is rewound so the
            // retry carries the same bytes, not an empty POST.
            if ($request->getBody()->isSeekable()) {
                $request->getBody()->rewind();
            }
            $retried = true;

            try {
                return $this->transmit($request, $stream);
            } catch (\Throwable $second) {
                if (!$this->isTransportFailure($second)) {
                    throw $second;
                }

                throw new TransportRetryExhaustedException(sprintf(
                    '%s API Error: transport failed on both of 2 attempts (one retry after a transient failure): %s',
                    $provider,
                    $second->getMessage()
                ), 0, $second, ProviderEndpoint::shown((string) $request->getUri()));
            }
        }
    }

    /**
     * Bound an HTTP error body to {@see MAX_ERROR_BODY_LENGTH} characters for inclusion in an
     * exception message — enough to diagnose the failure without dumping a potentially large
     * (or, per `SECURITY.md`, sensitive) response body wholesale into whatever catches and logs
     * the exception.
     */
    private function truncateErrorBody(string $body): string
    {
        $body = trim($body);
        if ($body === '') {
            return '(empty response body)';
        }

        if (mb_strlen($body) > self::MAX_ERROR_BODY_LENGTH) {
            return mb_substr($body, 0, self::MAX_ERROR_BODY_LENGTH) . '... (truncated)';
        }

        return $body;
    }

    /**
     * Build a PSR-7 JSON POST request shared by {@see callOpenAi()} and {@see callAnthropic()}.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed>  $payload
     */
    /** El endpoint: el del proveedor, o el que el host haya dicho. */
    private function uri(string $porDefecto, string $ruta): string
    {
        return ($this->baseUrl ?? $porDefecto) . $ruta;
    }

    /**
     * Reports one call's cost to a return-aware observer, once — and only what the provider spoke.
     *
     * Silent when nobody opted into {@see ReturnObserver} or the provider reported no usage: a return
     * this seam cannot substantiate is not one it invents. The observer contract forbids throwing,
     * but a broken implementation must not take the run down with it either, so this stays defensive.
     *
     * @param array<string, mixed>|null $rawUsage      The provider's own usage block, unnormalized.
     * @param mixed                     $answeredModel The `model` the response named, when it named one.
     */
    private function emitReturn(string $uri, ?array $rawUsage, mixed $answeredModel = null): void
    {
        $usage = $this->normalizeUsage($rawUsage);
        $this->lastUsage = $usage;
        if (!$this->channelObserver instanceof ReturnObserver || $usage === null) {
            return;
        }

        // THE RETURN NAMES WHO ANSWERED (greenhouse decisions/0542). A llama.cpp server ignores the requested name
        // and serves its own model; recording the request alone wrote a model that never ran in 48 of 48 returns
        // (evidence/1071). The request stays on the fact as `requested_model` when the two differ.
        $meta = ['model' => $this->model];
        if (\is_string($answeredModel) && $answeredModel !== '' && $answeredModel !== $this->model) {
            $meta = ['model' => $answeredModel, 'requested_model' => $this->model];
        }

        try {
            $this->channelObserver->observeReturn($uri, $meta + ['usage' => $usage]);
        } catch (\Throwable) {
            // Observing a channel may not change it — and that includes not being able to fell it.
        }
    }

    /**
     * Reports one call's reasoning to a reasoning-aware observer, once — and only what the provider spoke.
     *
     * Silent when nobody opted into {@see ReasoningObserver} or the message carries no `reasoning_content`:
     * a model that reasons silently produces no call here, never an empty one. The observer contract forbids
     * throwing, but a broken implementation must not take the run down with it either, so this stays defensive.
     *
     * @param array<string, mixed> $message The decoded assistant message, which on a reasoning model carries
     *                                      `reasoning_content` alongside `content`/`tool_calls`.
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
            // Observing a channel may not change it — and that includes not being able to fell it.
        }
    }

    /**
     * Collapses either provider's usage block to one shape, or `null` when neither is recognizable.
     *
     * OpenAI counts `prompt_tokens`/`completion_tokens`/`total_tokens` and nests any cache hit under
     * `prompt_tokens_details.cached_tokens`; Anthropic counts `input_tokens`/`output_tokens` with no
     * total and names its cache read `cache_read_input_tokens`. Both become
     * `prompt_tokens`/`completion_tokens`/`total_tokens`, plus `cached_tokens` only when the provider
     * declared one — an absent cache figure is «not said», never a fabricated zero. The total is
     * taken as reported and only summed when the provider omitted it.
     *
     * @param array<string, mixed>|null $raw
     *
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int, cached_tokens?: int}|null
     */
    private function normalizeUsage(?array $raw): ?array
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
     * @param array<string,string> $headers
     * @param array<string,mixed>  $payload
     */
    private function buildJsonRequest(string $uri, array $headers, array $payload): RequestInterface
    {
        // AQUI, y no donde el llamador arma las cosas. Las dos ramas de proveedor convergen en esta
        // funcion para serializar, y `callAnthropic` REESCRIBE la conversacion antes de llegar:
        // saca el `system` de los mensajes y convierte los roles `tool`. Observar rio arriba
        // ensenaria mensajes que nunca viajaron con esa forma — que es la propiedad dura fallando en
        // el primer intento, y con la vista creyendose fiel.
        //
        // Los encabezados NO se pasan. Ahi vive el `Authorization`, y una superficie de depuracion
        // que graba credenciales deja de ser una superficie de depuracion.
        $this->channelObserver?->observe($uri, $payload);

        $request = $this->requestFactory
            ->createRequest('POST', $uri)
            ->withBody($this->streamFactory->createStream((string) json_encode($payload)));

        // Los propios primero y los del host después, para que un `Authorization` explícito gane: un
        // endpoint local detrás de auth básica no acepta el Bearer del proveedor, y quien lo cableó
        // sabe cuál de los dos vale.
        foreach ([...$headers, ...$this->extraHeaders] as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request;
    }

    /**
     * @param list<array<string, mixed>> $mcpTools
     *
     * @return list<array<string, mixed>>
     */
    private function formatToolsForOpenAi(array $mcpTools): array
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
     * @param list<array<string, mixed>> $mcpTools
     *
     * @return list<array<string, mixed>>
     */
    private function formatToolsForAnthropic(array $mcpTools): array
    {
        // Anthropic tools format: { name, description, input_schema }
        // Anthropic requires input_schema to be a valid JSON Schema with type and properties
        $formatted = [];
        foreach ($mcpTools as $tool) {
            $inputSchema = $tool['inputSchema'] ?? [];

            // Ensure inputSchema has required fields for Anthropic
            if (!isset($inputSchema['type'])) {
                $inputSchema['type'] = 'object';
            }
            if (!isset($inputSchema['properties']) || empty($inputSchema['properties'])) {
                // Anthropic requires properties, even if empty it should be a proper object
                // For tools with no parameters, we still need a valid schema
                $inputSchema['properties'] = new \stdClass(); // Empty object {}, not empty array []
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
