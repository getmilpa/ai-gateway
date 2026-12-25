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

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * HTTP request construction, bounded transport/flake retries, and PSR-18 status
 * validation shared by the OpenAI and Anthropic paths of {@see LlmService}.
 */
final readonly class LlmTransport
{
    /**
     * Max characters of a provider's error response body kept in an exception message.
     * The body can carry prompt/tool-argument content, so error messages keep a bounded
     * excerpt rather than the raw body.
     */
    private const MAX_ERROR_BODY_LENGTH = 500;

    /**
     * Backoff before the single transport retry, in microseconds (~2s). Long enough for a
     * connection blip to pass, short enough that a live surface reads it as a pause.
     */
    private const TRANSPORT_RETRY_BACKOFF_MICROSECONDS = 2_000_000;

    /**
     * Narrow body signature of a provider 500 caused by malformed model tool-call output.
     * Any other 5xx stays final on the first answer.
     */
    private const PROVIDER_FLAKE_SIGNATURE = 'Failed to parse tool call arguments';

    /**
     * Maximum retries for the narrow provider-flake 5xx signature before surfacing the error.
     */
    private const MAX_PROVIDER_FLAKE_RETRIES = 2;

    /**
     * @param array<string, string> $extraHeaders
     */
    public function __construct(
        private ClientInterface $httpClient,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        private array $extraHeaders = [],
        private ?LoggerInterface $logger = null,
        private ?ChannelObserver $channelObserver = null,
    ) {
    }

    /**
     * Build a PSR-7 JSON POST request after notifying any channel observer with the exact
     * serialized payload (never the authorization headers).
     *
     * @param array<string, string> $headers
     * @param array<string, mixed>  $payload
     */
    public function buildJsonRequest(string $uri, array $headers, array $payload): RequestInterface
    {
        $this->channelObserver?->observe($uri, $payload);

        $request = $this->requestFactory
            ->createRequest('POST', $uri)
            ->withBody($this->streamFactory->createStream((string) json_encode($payload)));

        foreach ([...$headers, ...$this->extraHeaders] as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request;
    }

    /**
     * Send one request through the single transport retry and the bounded provider-flake retry.
     *
     * @param bool $transportRetried out-param: the single transport retry was used
     * @param bool $flakeRetried     out-param: at least one provider-flake retry was used
     */
    public function sendWithRetries(
        RequestInterface $request,
        string $provider,
        bool &$transportRetried,
        bool &$flakeRetried,
        bool $stream = false,
    ): ResponseInterface {
        $flakeRetried = false;
        $response = $this->sendWithTransportRetry($request, $provider, $transportRetried, $stream);
        if ($response->getStatusCode() < 500) {
            return $response;
        }

        $body = (string) $response->getBody();
        for ($flake = 1; $flake <= self::MAX_PROVIDER_FLAKE_RETRIES; ++$flake) {
            if (!str_contains($body, self::PROVIDER_FLAKE_SIGNATURE)) {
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
            $this->truncateErrorBody($body),
        ), $response->getStatusCode(), ProviderEndpoint::shown((string) $request->getUri()));
    }

    /**
     * Guard PSR-18 responses against silent 4xx/5xx statuses, surfacing context overflow
     * as {@see ContextExceededException} and every other error as {@see ProviderRefusedException}.
     *
     * @throws ContextExceededException
     * @throws ProviderRefusedException
     */
    public function assertSuccessStatus(ResponseInterface $response, string $provider, RequestInterface $request): void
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
            $this->truncateErrorBody($body),
        );

        if ($statusCode === 400) {
            $exceeded = self::parseContextExceeded($body);
            if ($exceeded !== null) {
                throw new ContextExceededException($message, $exceeded['n_prompt_tokens'], $exceeded['n_ctx']);
            }
        }

        throw new ProviderRefusedException($message, $statusCode, ProviderEndpoint::shown((string) $request->getUri()));
    }

    /**
     * Classify whether a throwable occurred on the wire before any HTTP response existed.
     * Any exception carrying an HTTP response is the provider speaking and is never retried.
     */
    public static function isTransportFailure(\Throwable $e): bool
    {
        if ($e instanceof \Psr\Http\Client\NetworkExceptionInterface) {
            return true;
        }
        if ($e instanceof \GuzzleHttp\Exception\BadResponseException) {
            return false;
        }
        if ($e instanceof \GuzzleHttp\Exception\RequestException) {
            return $e->getResponse() === null;
        }

        return $e instanceof \GuzzleHttp\Exception\TransferException;
    }

    /**
     * Parse a 400 body for the narrow `exceed_context_size_error` discriminator and its
     * optional integer counts (`n_prompt_tokens`, `n_ctx`).
     *
     * @return array{n_prompt_tokens: int|null, n_ctx: int|null}|null
     */
    public static function parseContextExceeded(string $body): ?array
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
     * Send one request, retrying the exact same request once after a short backoff on wire failure.
     *
     * @param bool $retried out-param: true when the single transport retry was used
     *
     * @throws TransportRetryExhaustedException
     */
    private function sendWithTransportRetry(RequestInterface $request, string $provider, bool &$retried, bool $stream = false): ResponseInterface
    {
        $retried = false;

        try {
            return $this->transmit($request, $stream);
        } catch (\Throwable $first) {
            if (!self::isTransportFailure($first)) {
                throw $first;
            }

            $this->log("transport failure ({$first->getMessage()}), retrying once after backoff");
            usleep(self::TRANSPORT_RETRY_BACKOFF_MICROSECONDS);

            if ($request->getBody()->isSeekable()) {
                $request->getBody()->rewind();
            }
            $retried = true;

            try {
                return $this->transmit($request, $stream);
            } catch (\Throwable $second) {
                if (!self::isTransportFailure($second)) {
                    throw $second;
                }

                throw new TransportRetryExhaustedException(sprintf(
                    '%s API Error: transport failed on both of 2 attempts (one retry after a transient failure): %s',
                    $provider,
                    $second->getMessage(),
                ), 0, $second, ProviderEndpoint::shown((string) $request->getUri()));
            }
        }
    }

    private function transmit(RequestInterface $request, bool $stream): ResponseInterface
    {
        if ($stream && $this->httpClient instanceof \GuzzleHttp\ClientInterface) {
            return $this->httpClient->send($request, ['stream' => true]);
        }

        return $this->httpClient->sendRequest($request);
    }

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

    private function log(string $message): void
    {
        $this->logger?->debug('[LlmService] ' . $message);
    }
}
