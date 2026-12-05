<?php

// Runs the PHP SDK's tests with no dependencies: `make sdk-test`.

declare(strict_types=1);

use ShoofAI\ShoofAdminClient;
use ShoofAI\ShoofApiError;
use ShoofAI\ShoofClient;
use ShoofAI\ShoofConnectionError;
use ShoofAI\SseParser;
use ShoofAI\Transport;

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'ShoofAI\\')) {
        require __DIR__ . '/../src/' . substr($class, 8) . '.php';
    }
});

$failures = 0;
$count = 0;

function test(string $name, callable $fn): void
{
    global $failures, $count;
    $count++;
    try {
        $fn();
        echo "ok   $name\n";
    } catch (\Throwable $e) {
        $failures++;
        echo "FAIL $name\n     " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}

function eq(mixed $expected, mixed $actual, string $what = ''): void
{
    if ($expected !== $actual) {
        throw new \Exception(($what ? "$what: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function ok(bool $cond, string $what): void
{
    if (!$cond) {
        throw new \Exception($what);
    }
}

function throws(string $class, callable $fn): \Throwable
{
    try {
        $fn();
    } catch (\Throwable $e) {
        if ($e instanceof $class) {
            return $e;
        }
        throw new \Exception("expected $class, got " . get_class($e) . ': ' . $e->getMessage());
    }
    throw new \Exception("expected $class, nothing thrown");
}

/** A send function that answers with each response in turn and records the requests. */
final class Recorder
{
    /** @var list<array<string, mixed>> */
    public array $calls = [];
    /** @var list<mixed> */
    public array $responses;

    public function __construct(mixed ...$responses)
    {
        $this->responses = $responses;
    }

    public function __invoke(string $method, string $url, array $headers, ?string $body, ?float $timeout, ?callable $onChunk = null): array
    {
        $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body === null ? null : json_decode($body, true), 'raw' => $body, 'timeout' => $timeout];
        $r = $this->responses[min(count($this->calls) - 1, count($this->responses) - 1)];
        if ($r instanceof \Throwable) {
            throw $r;
        }
        if (isset($r['chunks'])) {
            foreach ($r['chunks'] as $c) {
                $onChunk($c);
            }
            return ['status' => 200, 'headers' => [], 'body' => ''];
        }
        return $r;
    }
}

function res(int $status, mixed $body = null, array $headers = []): array
{
    return ['status' => $status, 'headers' => $headers, 'body' => $body === null ? '' : (is_string($body) ? $body : json_encode($body))];
}

function err(int $status, string $code, array $headers = []): array
{
    return res($status, ['error' => ['code' => $code, 'message' => $code]], $headers);
}

function client(Recorder $send, array $options = []): ShoofClient
{
    $c = new ShoofClient('my-store', 'shf_pub_x', ['send' => $send] + $options);
    $c->setSleep(static function (float $s): void {});
    return $c;
}

function admin(Recorder $send, array $options = []): ShoofAdminClient
{
    $c = new ShoofAdminClient('my-store', 'shf_adm_x', ['send' => $send] + $options);
    $c->setSleep(static function (float $s): void {});
    return $c;
}

test('retryWait waits out a 429 up to a minute', function () {
    eq(3.0, Transport::retryWait(new ShoofApiError(429, 'rate_limited', '', null, 3), false, 0));
    eq(null, Transport::retryWait(new ShoofApiError(429, 'rate_limited', '', null, 3600), true, 0));
    ok(Transport::retryWait(new ShoofApiError(429, 'rate_limited', ''), false, 0) > 0, 'no Retry-After backs off');
});

test('retryWait retries a 503 only when safe', function () {
    ok(Transport::retryWait(new ShoofApiError(503, 'unavailable', ''), true, 0) > 0, 'safe 503');
    eq(null, Transport::retryWait(new ShoofApiError(503, 'unavailable', ''), false, 0));
    ok(Transport::retryWait(new ShoofConnectionError('x'), true, 1) > 0, 'safe network error');
    eq(null, Transport::retryWait(new ShoofConnectionError('x'), false, 1));
    eq(null, Transport::retryWait(new ShoofApiError(400, 'bad_request', ''), true, 0));
    ok(Transport::retryWait(new ShoofApiError(409, 'idempotency_key_in_use', ''), false, 0) > 0, 'key in use');
});

test('idempotency keys are UUIDs', function () {
    ok((bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', Transport::newIdempotencyKey()), 'uuid v4');
});

test('search sends the request', function () {
    $send = new Recorder(res(200, ['hits' => [['id' => '1']], 'nbHits' => 1]));
    $c = client($send, ['userToken' => 'u1']);
    $r = $c->search('حذاء', ['hitsPerPage' => 5, 'filters' => ['brand' => ['Nike']]]);
    eq(1, $r['nbHits']);
    $call = $send->calls[0];
    eq('POST', $call['method']);
    eq('https://api.shoofai.com/v1/apps/my-store/search', $call['url']);
    eq('shf_pub_x', $call['headers']['x-shoof-api-key']);
    ok(str_starts_with($call['headers']['user-agent'], 'shoofai-php/'), 'user agent');
    eq(['userToken' => 'u1', 'q' => 'حذاء', 'hitsPerPage' => 5, 'filters' => ['brand' => ['Nike']]], $call['body']);
    ok(str_contains($call['raw'], 'حذاء'), 'unescaped unicode');
    eq(10.0, $call['timeout']);
});

test('autocomplete builds the query', function () {
    $send = new Recorder(res(200, ['hits' => []]));
    client($send, ['userToken' => 'u1', 'host' => 'http://localhost:8787/'])->autocomplete('sa3a', ['lang' => 'ar', 'filters' => ['type' => 'product'], 'analytics' => false]);
    eq('http://localhost:8787/v1/apps/my-store/autocomplete?q=sa3a&lang=ar&filters=%7B%22type%22%3A%22product%22%7D&analytics=false&userToken=u1', $send->calls[0]['url']);
});

test('a search is retried after a 503', function () {
    $send = new Recorder(err(503, 'unavailable'), res(200, ['hits' => [], 'nbHits' => 0]));
    eq(0, client($send)->search('x')['nbHits']);
    eq(2, count($send->calls));
});

test('a network error is retried for a GET', function () {
    $send = new Recorder(new ShoofConnectionError('down'), res(200, ['hits' => []]));
    eq([], client($send)->related('sku-1'));
    eq(2, count($send->calls));
});

test('retries stop after maxRetries', function () {
    $send = new Recorder(err(503, 'unavailable'));
    $e = throws(ShoofApiError::class, fn () => client($send, ['maxRetries' => 1])->search('x'));
    eq(503, $e->status);
    eq(2, count($send->calls));
});

test('a long Retry-After is thrown', function () {
    $send = new Recorder(err(429, 'rate_limited', ['retry-after' => '7200']));
    $e = throws(ShoofApiError::class, fn () => client($send)->search('x'));
    eq(7200, $e->retryAfter);
    eq('rate_limited', $e->errorCode);
    eq(1, count($send->calls));
});

test('a non-JSON error gets an http_ code', function () {
    $send = new Recorder(res(400, '<html>bad</html>'));
    eq('http_400', throws(ShoofApiError::class, fn () => client($send)->config())->errorCode);
});

test('events keep their key across retries', function () {
    $send = new Recorder(err(502, 'bad_gateway'), res(202));
    client($send, ['userToken' => 'u1'])->sendEvents([['type' => 'click', 'objectId' => 'sku-1', 'queryId' => 'q1', 'position' => 1]]);
    eq(2, count($send->calls));
    $k = $send->calls[0]['headers']['idempotency-key'];
    ok($k !== '', 'has a key');
    eq($k, $send->calls[1]['headers']['idempotency-key']);
    $event = $send->calls[0]['body']['events'][0];
    eq('u1', $event['userToken']);
    ok(is_int($event['timestamp']), 'timestamp in ms');
});

test('answers stream', function () {
    $chunks = ["event: sources\ndata: {\"sources\": [{\"id\": \"1\"}], \"queryId\": \"q1\"}\n\n: keep-alive\n", "event: delta\ndata: {\"text\": \"Returns are \"}\n\nevent: del", "ta\ndata: {\"text\": \"free.\"}\n\nevent: done\ndata: {\"mode\": \"llm\"}\n\n"];
    $send = new Recorder(['chunks' => $chunks]);
    $deltas = [];
    $out = client($send)->answer('returns?', ['lang' => 'en'], function (string $t, string $full) use (&$deltas) {
        $deltas[] = $full;
    });
    eq('Returns are free.', $out['text']);
    eq('llm', $out['mode']);
    eq('q1', $out['queryId']);
    eq(['Returns are ', 'Returns are free.'], $deltas);
    eq('text/event-stream', $send->calls[0]['headers']['accept']);
    eq(null, $send->calls[0]['timeout']);
});

test('an answer error event throws', function () {
    $send = new Recorder(['chunks' => ["event: error\ndata: {\"message\": \"quota\"}\n\n"]]);
    eq('quota', throws(\RuntimeException::class, fn () => client($send)->answer('x'))->getMessage());
});

test('the SSE parser handles CRLF and a missing final blank line', function () {
    $got = [];
    $p = new SseParser(function (string $e, string $d) use (&$got) {
        $got[] = [$e, $d];
    });
    $p->push("event: a\r\ndata: 1\r\ndata: 2\r\n\r\nevent: b\r\ndata: 3");
    $p->end();
    eq([['a', "1\n2"], ['b', '3']], $got);
});

test('admin batch keeps its key; a custom key is sent', function () {
    $ok = ['indexed' => 1, 'updated' => 0, 'skipped' => 0, 'deleted' => 0, 'embedded' => 0, 'errors' => []];
    $send = new Recorder(err(503, 'unavailable'), res(200, $ok));
    $a = admin($send);
    $a->batch(['upserts' => [['id' => '1', 'title' => 'T']]], true);
    eq(2, count($send->calls));
    eq($send->calls[0]['headers']['idempotency-key'], $send->calls[1]['headers']['idempotency-key']);
    ok(str_ends_with($send->calls[0]['url'], '/records/batch?refresh=true'), 'refresh query');
    eq(120.0, $send->calls[0]['timeout']);

    $send->calls = [];
    $send->responses = [res(200, ['deleted' => 3])];
    $a->clear('nightly-2026-11-06');
    eq('nightly-2026-11-06', $send->calls[0]['headers']['idempotency-key']);
    eq('{}', $send->calls[0]['raw']);
});

test('admin PUTs are retried without a key, and lists stay lists', function () {
    $send = new Recorder(err(504, 'timeout'), res(200, ['synonyms' => []]));
    eq([], admin($send)->setSynonyms([]));
    eq(2, count($send->calls));
    ok(!isset($send->calls[0]['headers']['idempotency-key']), 'no key');
    eq('[]', $send->calls[0]['raw']);
});

test('upsertAll batches and adds up', function () {
    $send = new Recorder(res(200, ['indexed' => 2, 'updated' => 1, 'skipped' => 0, 'deleted' => 0, 'embedded' => 2, 'errors' => [], 'warnings' => ['w']]));
    $progress = [];
    $records = array_map(fn ($i) => ['id' => (string) $i], range(0, 4));
    $total = admin($send)->upsertAll($records, ['reindexId' => 'r1', 'batchSize' => 2, 'onProgress' => function ($d, $t) use (&$progress) {
        $progress[] = [$d, $t];
    }]);
    eq(3, count($send->calls));
    eq(6, $total['indexed']);
    eq(['w'], $total['warnings']);
    eq([[2, 5], [4, 5], [5, 5]], $progress);
    eq('r1', $send->calls[0]['body']['reindexId']);
    eq(3, count(array_unique(array_map(fn ($c) => $c['headers']['idempotency-key'], $send->calls))));
});

// The real curl transport, against a local API when one is running (make api).
$local = getenv('SHOOF_TEST_HOST') ?: 'http://host.docker.internal:8787';
test('curl: an error response and an unreachable host', function () use ($local) {
    $c = new ShoofClient('nope', 'shf_pub_invalid', ['host' => $local, 'maxRetries' => 0]);
    try {
        $c->search('x');
        throw new \Exception('expected an error');
    } catch (ShoofApiError $e) {
        eq(401, $e->status);
        echo "     (a local API answered: {$e->errorCode})\n";
    } catch (ShoofConnectionError) {
        echo "     (no local API at $local: skipped the error response)\n";
    }
    $d = new ShoofClient('nope', 'k', ['host' => 'http://127.0.0.1:1', 'maxRetries' => 0]);
    throws(ShoofConnectionError::class, fn () => $d->config());
});

echo "\n$count tests, $failures failed\n";
exit($failures ? 1 : 0);
