# shoofai/shoofai

The official PHP client for the [Shoof AI](https://shoofai.com) API: AI search,
autocomplete, AI answers with sources, recommendations and events for online
stores and content sites, in many languages. It also has an admin client for
indexing and settings.

It needs PHP 8.1 or later with the curl extension, and nothing else.

```sh
composer require shoofai/shoofai
```

## Search

Use a search key (`shf_pub_…`) or a secured key.

```php
use ShoofAI\ShoofClient;

$client = new ShoofClient('my-store', 'shf_pub_…');

$res = $client->search('waterproof jacket under 500', ['lang' => 'en', 'facets' => ['brand', 'price']]);
foreach ($res['hits'] as $hit) {
    echo $hit['title'], "\n";
}

$answer = $client->answer('what is your return policy?', [], fn (string $text) => print($text));
```

## Indexing

Use an admin key (`shf_adm_…`) on your server only.

```php
use ShoofAI\ShoofAdminClient;

$admin = new ShoofAdminClient('my-store', getenv('SHOOF_ADMIN_KEY'));
$admin->upsertAll($records);
```

## Retries and errors

Both clients retry rate-limited requests (after `Retry-After`) and requests that
failed with 502, 503, 504 or no response, up to `maxRetries` times (2 by default).
Writes carry an idempotency key, so a retried write runs once.

Failed requests throw `ShoofAI\ShoofApiError` (with `status`, `errorCode`,
`details` and `retryAfter`) or `ShoofAI\ShoofConnectionError`.

## Links

- [PHP SDK docs](https://docs.shoofai.com/sdks/php/)
- [API reference](https://docs.shoofai.com/api/)
- [OpenAPI spec](https://shoofai.com/openapi.yaml)

MIT licensed.
