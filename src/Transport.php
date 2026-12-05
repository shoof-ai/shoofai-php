<?php

declare(strict_types=1);

namespace ShoofAI;

/**
 * HTTP transport: requests, retries, idempotency keys and error parsing.
 *
 * @internal
 */
final class Transport
{
    public const DEFAULT_HOST = 'https://api.shoofai.com';

    /** The longest Retry-After the client waits out itself, in seconds; past it, the 429 is thrown. */
    public const MAX_RETRY_AFTER = 60;

    public string $host;
    /** @var callable */
    private $send;
    /** @var callable(float): void */
    public $sleep;

    /**
     * @param array{host?: string, timeout?: float, maxRetries?: int, headers?: array<string, string>, send?: callable} $options
     */
    public function __construct(
        public string $apiKey,
        private string $basePath,
        private array $options,
        private float $timeout,
    ) {
        $this->host = rtrim($options['host'] ?? self::DEFAULT_HOST, '/');
        $this->timeout = (float) ($options['timeout'] ?? $timeout);
        $this->send = $options['send'] ?? [self::class, 'curl'];
        $this->sleep = static function (float $seconds): void {
            usleep((int) ($seconds * 1_000_000));
        };
    }

    /** @param array<string, mixed> $query */
    public function url(string $path, array $query = []): string
    {
        $url = $this->host . $this->basePath . $path;
        $pairs = [];
        foreach ($query as $k => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            $pairs[] = rawurlencode((string) $k) . '=' . rawurlencode(self::queryValue($v));
        }
        return $pairs ? $url . '?' . implode('&', $pairs) : $url;
    }

    /**
     * Sends a request, retrying as maxRetries says, and returns the decoded JSON.
     * `safe` marks a POST that only reads (a search), so it is retried like a GET.
     *
     * @param array{body?: mixed, query?: array<string, mixed>, idempotencyKey?: ?string, safe?: bool, onChunk?: callable(string): void} $init
     */
    public function json(string $method, string $path, array $init = []): mixed
    {
        $res = $this->request($method, $path, $init);
        if ($res['body'] === '') {
            return null;
        }
        return json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array{body?: mixed, query?: array<string, mixed>, idempotencyKey?: ?string, safe?: bool, onChunk?: callable(string): void} $init
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function request(string $method, string $path, array $init = []): array
    {
        $key = $init['idempotencyKey'] ?? null;
        $retryable = ($init['safe'] ?? false) || $method !== 'POST' || $key !== null;
        $stream = isset($init['onChunk']);
        $headers = [
            'x-shoof-api-key' => $this->apiKey,
            'user-agent' => 'shoofai-php/' . ShoofClient::VERSION,
            'accept' => $stream ? 'text/event-stream' : 'application/json',
        ];
        $body = null;
        if (array_key_exists('body', $init)) {
            $headers['content-type'] = 'application/json';
            $body = json_encode($init['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        if ($key !== null) {
            $headers['idempotency-key'] = $key;
        }
        $headers = array_merge($headers, $this->options['headers'] ?? []);
        $url = $this->url($path, $init['query'] ?? []);

        // A stream that has already delivered part of its body isn't repeated.
        $delivered = false;
        $onChunk = $stream ? static function (string $chunk) use (&$delivered, $init): void {
            $delivered = true;
            ($init['onChunk'])($chunk);
        } : null;

        for ($attempt = 0; ; $attempt++) {
            try {
                $res = ($this->send)($method, $url, $headers, $body, $stream ? null : $this->timeout, $onChunk);
                if ($res['status'] >= 400) {
                    throw self::toError($res);
                }
                return $res;
            } catch (ShoofApiError | ShoofConnectionError $e) {
                $wait = $attempt < $this->maxRetries() && !$delivered ? self::retryWait($e, $retryable, $attempt) : null;
                if ($wait === null) {
                    throw $e;
                }
                ($this->sleep)($wait);
            }
        }
    }

    private function maxRetries(): int
    {
        return max(0, (int) ($this->options['maxRetries'] ?? 2));
    }

    /**
     * Seconds to wait before retrying after $e, or null not to retry. A 429 is always
     * retried, after its Retry-After; the rest only when the request is safe to send twice.
     */
    public static function retryWait(\Throwable $e, bool $retryable, int $attempt): ?float
    {
        $backoff = min(8.0, 0.5 * 2 ** $attempt) * (0.5 + mt_rand() / mt_getrandmax() / 2);
        if ($e instanceof ShoofApiError) {
            if ($e->status === 429) {
                if ($e->retryAfter === null) {
                    return $backoff;
                }
                return $e->retryAfter <= self::MAX_RETRY_AFTER ? (float) $e->retryAfter : null;
            }
            // The first request with this idempotency key is still running: wait for it.
            if ($e->status === 409 && $e->errorCode === 'idempotency_key_in_use') {
                return $backoff;
            }
            return $retryable && in_array($e->status, [502, 503, 504], true) ? $backoff : null;
        }
        return $retryable && $e instanceof ShoofConnectionError ? $backoff : null;
    }

    /** A random idempotency key (a UUID v4). */
    public static function newIdempotencyKey(): string
    {
        $b = random_bytes(16);
        $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
        $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $res */
    private static function toError(array $res): ShoofApiError
    {
        $data = json_decode($res['body'], true);
        $e = is_array($data) && is_array($data['error'] ?? null) ? $data['error'] : [];
        $wait = (int) ($res['headers']['retry-after'] ?? 0);
        return new ShoofApiError(
            $res['status'],
            is_string($e['code'] ?? null) ? $e['code'] : 'http_' . $res['status'],
            is_string($e['message'] ?? null) ? $e['message'] : 'Request failed',
            $e['details'] ?? null,
            $wait > 0 ? $wait : null,
        );
    }

    private static function queryValue(mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_array($v) || is_object($v)) {
            return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        return (string) $v;
    }

    /**
     * The default send function, over curl. It returns error responses instead of
     * throwing, and throws ShoofConnectionError when no response came back. With
     * $onChunk, a successful response's body goes to it as it arrives.
     *
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public static function curl(string $method, string $url, array $headers, ?string $body, ?float $timeout, ?callable $onChunk = null): array
    {
        $ch = curl_init($url);
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        $resHeaders = [];
        $buffer = '';
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$resHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $resHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use (&$buffer, $onChunk): int {
                if ($onChunk !== null && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) < 400) {
                    $onChunk($data);
                } else {
                    $buffer .= $data;
                }
                return strlen($data);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        if ($timeout !== null) {
            curl_setopt($ch, CURLOPT_TIMEOUT_MS, (int) ($timeout * 1000));
        }
        $ok = curl_exec($ch);
        if ($ok === false) {
            throw new ShoofConnectionError('Couldn\'t reach the Shoof AI API: ' . curl_error($ch));
        }
        return ['status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'headers' => $resHeaders, 'body' => $buffer];
    }
}
