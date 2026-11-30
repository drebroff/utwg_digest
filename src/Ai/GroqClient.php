<?php

declare(strict_types=1);

namespace App\Ai;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use RuntimeException;

class GroqClient implements AiClientInterface
{
    private const GROQ_ENDPOINT = 'https://api.groq.com/openai/v1/chat/completions';
    private const MAX_RAW_BODY_LOG_LENGTH = 1000;

    private Client $httpClient;
    private string $apiKey;
    private string $model;

    public function __construct(string $apiKey, string $model = 'openai/gpt-oss-20b', ?Client $client = null)
    {
        if (empty($apiKey)) {
            throw new RuntimeException('GROQ_API_KEY is required for Groq client.');
        }

        $this->apiKey = $apiKey;
        $this->model = $model;
        $this->httpClient = $client ?? new Client([
            'timeout' => 90.0,
        ]);
    }

    public function generateDigest(string $systemPrompt, string $userPrompt): string
    {
        $rawBody = '';
        $statusCode = null;

        try {
            $response = $this->httpClient->post(self::GROQ_ENDPOINT, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->apiKey,
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'model' => $this->model,
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => $systemPrompt,
                        ],
                        [
                            'role' => 'user',
                            'content' => $userPrompt,
                        ],
                    ],
                    'temperature' => 0.7,
                    'max_tokens' => 4096,
                ],
            ]);

            $statusCode = $response->getStatusCode();
            $rawBody = $response->getBody()->getContents();
            $body = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);

            if (!is_array($body)) {
                throw new RuntimeException(
                    'Unexpected non-array JSON response from Groq API. ' . $this->formatRawBody($rawBody)
                );
            }

            $text = $body['choices'][0]['message']['content'] ?? '';
            if (!is_string($text) || trim($text) === '') {
                throw new RuntimeException(
                    'Empty response received from Groq API. ' . $this->formatEmptyResponseDetails($statusCode, $body, $rawBody)
                );
            }

            return trim($text);
        } catch (GuzzleException $e) {
            $details = $e->getMessage();
            if ($e instanceof RequestException && $e->hasResponse()) {
                $errorResponse = $e->getResponse();
                $errorBody = (string) $errorResponse->getBody();
                if ($errorBody !== '') {
                    $details .= ' | Response (HTTP ' . $errorResponse->getStatusCode() . '): ' . $this->truncate($errorBody);
                }
            }
            throw new RuntimeException('Groq API request failed: ' . $details, 0, $e);
        } catch (\JsonException $e) {
            $statusInfo = $statusCode !== null ? "HTTP {$statusCode}, " : '';
            throw new RuntimeException(
                'Failed to parse Groq API response (' . $statusInfo . $e->getMessage() . '). ' . $this->formatRawBody($rawBody),
                0,
                $e
            );
        }
    }

    /**
     * Format diagnostic details when Groq returns an empty message content.
     *
     * @param array<string, mixed> $body
     */
    private function formatEmptyResponseDetails(int $statusCode, array $body, string $rawBody): string
    {
        $choices = is_array($body['choices'] ?? null) ? $body['choices'] : [];
        $firstChoice = is_array($choices[0] ?? null) ? $choices[0] : [];
        $message = is_array($firstChoice['message'] ?? null) ? $firstChoice['message'] : [];

        $details = [
            'status=' . $statusCode,
            'model=' . (is_string($body['model'] ?? null) ? $body['model'] : $this->model),
            'choices_count=' . count($choices),
            'finish_reason=' . (is_string($firstChoice['finish_reason'] ?? null) ? $firstChoice['finish_reason'] : 'none'),
        ];

        if (is_string($message['refusal'] ?? null) && $message['refusal'] !== '') {
            $details[] = 'refusal=' . $this->truncate($message['refusal'], 300);
        }

        if (is_string($message['reasoning'] ?? null) && $message['reasoning'] !== '') {
            $details[] = 'reasoning_length=' . mb_strlen($message['reasoning']);
        }

        if (is_array($message['tool_calls'] ?? null) && count($message['tool_calls']) > 0) {
            $details[] = 'tool_calls=' . count($message['tool_calls']);
        }

        if (isset($body['usage'])) {
            $details[] = 'usage=' . json_encode($body['usage'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if (isset($body['error'])) {
            $details[] = 'error=' . json_encode($body['error'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return 'Details: ' . implode(', ', $details) . '. ' . $this->formatRawBody($rawBody);
    }

    private function formatRawBody(string $rawBody): string
    {
        if (trim($rawBody) === '') {
            return 'Raw response: <empty>';
        }

        return 'Raw response: ' . $this->truncate($rawBody);
    }

    private function truncate(string $value, int $limit = self::MAX_RAW_BODY_LOG_LENGTH): string
    {
        if (mb_strlen($value) <= $limit) {
            return $value;
        }

        return mb_substr($value, 0, $limit) . '... [truncated]';
    }
}
