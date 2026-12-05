<?php

declare(strict_types=1);

namespace ShoofAI;

/**
 * Searches one app. Use a search key (shf_pub_…) or a secured key (shf_sec_…).
 *
 * Request fields are the API's, in its own spelling (hitsPerPage, filters…):
 * https://docs.shoofai.com/api/
 */
final class ShoofClient
{
    public const VERSION = '1.0.0';

    /** The visitor's ID, sent with searches and events. */
    public string $userToken;
    private Transport $t;

    /**
     * @param array{host?: string, userToken?: string, timeout?: float, maxRetries?: int, headers?: array<string, string>, send?: callable} $options
     *   timeout is in seconds (default 10); maxRetries defaults to 2, and 0 turns retries off.
     */
    public function __construct(public readonly string $appId, string $apiKey, array $options = [])
    {
        if ($appId === '' || $apiKey === '') {
            throw new \InvalidArgumentException('appId and apiKey are required');
        }
        $this->userToken = $options['userToken'] ?? 'anon-' . Transport::newIdempotencyKey();
        $this->t = new Transport($apiKey, '/v1/apps/' . rawurlencode($appId), $options, 10.0);
    }

    public function host(): string
    {
        return $this->t->host;
    }

    /** Swaps the key, such as a refreshed secured key, without a new client. */
    public function setApiKey(string $apiKey): void
    {
        $this->t->apiKey = $apiKey;
    }

    /** @internal For tests: replaces the sleep between retries. */
    public function setSleep(callable $sleep): void
    {
        $this->t->sleep = $sleep;
    }

    /**
     * Searches the app. $params are the search request's other fields: lang, filters,
     * facets, page, hitsPerPage, sort…
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function search(string $q = '', array $params = []): array
    {
        return $this->t->json('POST', '/search', ['body' => array_merge(['userToken' => $this->userToken, 'q' => $q], $params), 'safe' => true]);
    }

    /**
     * Runs several searches in one request; returns their responses in order.
     *
     * @param list<array<string, mixed>> $requests
     * @return list<array<string, mixed>>
     */
    public function multiSearch(array $requests): array
    {
        $body = ['requests' => array_map(fn (array $r) => array_merge(['userToken' => $this->userToken], $r), $requests)];
        return $this->t->json('POST', '/multi-search', ['body' => $body, 'safe' => true])['results'];
    }

    /**
     * @param array{lang?: string, hits?: int, filters?: array<string, mixed>, analytics?: bool} $options
     * @return array<string, mixed>
     */
    public function autocomplete(string $q, array $options = []): array
    {
        $query = [
            'q' => $q,
            'lang' => $options['lang'] ?? null,
            'hits' => $options['hits'] ?? null,
            'filters' => $options['filters'] ?? null,
            'analytics' => ($options['analytics'] ?? null) === false ? false : null,
            'userToken' => $this->userToken,
        ];
        return $this->t->json('GET', '/autocomplete', ['query' => $query]);
    }

    /**
     * Values of one keyword facet (brand, categories…) whose words start with facetQuery.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function searchFacetValues(string $field, array $params = []): array
    {
        return $this->t->json('POST', '/facets/' . rawurlencode($field) . '/query', ['body' => (object) $params, 'safe' => true]);
    }

    /**
     * Streams an answer: $onEvent gets each event ("sources", "delta", "done" or
     * "error") and its decoded data as it arrives.
     *
     * @param array<string, mixed> $params
     * @param callable(string, array<string, mixed>): void $onEvent
     */
    public function answerStream(string $q, array $params, callable $onEvent): void
    {
        $parser = new SseParser(static function (string $event, string $data) use ($onEvent): void {
            $parsed = json_decode($data, true);
            if (is_array($parsed)) {
                $onEvent($event, $parsed);
            }
        });
        $this->t->request('POST', '/answer', [
            'body' => array_merge(['userToken' => $this->userToken, 'q' => $q], $params),
            'safe' => true,
            'onChunk' => [$parser, 'push'],
        ]);
        $parser->end();
    }

    /**
     * Answers a question from the app's records, with sources. For a follow-up, pass
     * 'messages' => [['role' => 'user', 'content' => …], ['role' => 'assistant', …]].
     * $onDelta gets each piece of text and the text so far.
     *
     * @param array<string, mixed> $params
     * @param (callable(string, string): void)|null $onDelta
     * @return array{text: string, sources: list<array<string, mixed>>, mode: string, queryId: ?string, query: ?string}
     */
    public function answer(string $q, array $params = [], ?callable $onDelta = null): array
    {
        $out = ['text' => '', 'sources' => [], 'mode' => 'none', 'queryId' => null, 'query' => null];
        $this->answerStream($q, $params, static function (string $event, array $data) use (&$out, $onDelta): void {
            switch ($event) {
                case 'sources':
                    $out['sources'] = $data['sources'] ?? [];
                    $out['queryId'] = $data['queryId'] ?? null;
                    $out['query'] = $data['query'] ?? null;
                    break;
                case 'delta':
                    $text = (string) ($data['text'] ?? '');
                    $out['text'] .= $text;
                    if ($onDelta !== null) {
                        $onDelta($text, $out['text']);
                    }
                    break;
                case 'done':
                    $out['mode'] = (string) ($data['mode'] ?? $out['mode']);
                    break;
                case 'error':
                    throw new \RuntimeException((string) ($data['message'] ?? 'The answer failed'));
            }
        });
        return $out;
    }

    /**
     * @param array{lang?: string, limit?: int} $options
     * @return list<array<string, mixed>>
     */
    public function related(string $id, array $options = []): array
    {
        $query = ['lang' => $options['lang'] ?? null, 'limit' => $options['limit'] ?? null];
        return $this->t->json('GET', '/records/' . rawurlencode($id) . '/related', ['query' => $query])['hits'];
    }

    /**
     * Records whose activity in the last day is well above their earlier rate.
     *
     * @param array{limit?: int, lang?: string, type?: string, filters?: string} $options
     * @return list<array<string, mixed>>
     */
    public function trending(array $options = []): array
    {
        return $this->t->json('GET', '/trending', ['query' => $options])['hits'];
    }

    /**
     * Searches rising over the last day.
     *
     * @param array{limit?: int, lang?: string} $options
     * @return list<array<string, mixed>>
     */
    public function trendingQueries(array $options = []): array
    {
        return $this->t->json('GET', '/trending/queries', ['query' => $options])['queries'];
    }

    /**
     * @param array{limit?: int, lang?: string} $options
     * @return list<array<string, mixed>>
     */
    public function boughtTogether(string $id, array $options = []): array
    {
        return $this->t->json('GET', '/records/' . rawurlencode($id) . '/bought-together', ['query' => $options])['hits'];
    }

    /**
     * The app's public config: facets and the features that are on.
     *
     * @return array<string, mixed>
     */
    public function config(): array
    {
        return $this->t->json('GET', '/config');
    }

    /**
     * Sends click, view and conversion events, once each however often the request is retried.
     *
     * @param list<array<string, mixed>> $events
     */
    public function sendEvents(array $events, ?string $idempotencyKey = null): void
    {
        if (!$events) {
            return;
        }
        $now = (int) floor(microtime(true) * 1000);
        $body = ['events' => array_map(fn (array $e) => array_merge(['userToken' => $this->userToken, 'timestamp' => $now], $e), $events)];
        $this->t->json('POST', '/events', ['body' => $body, 'idempotencyKey' => $idempotencyKey ?? Transport::newIdempotencyKey()]);
    }
}
