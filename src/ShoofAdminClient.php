<?php

declare(strict_types=1);

namespace ShoofAI;

/**
 * Indexes and configures one app. Use an admin key (shf_adm_…), on a server only.
 *
 * A full resync looks like:
 *
 *     $reindexId = $admin->startReindex()['reindexId'];
 *     $admin->upsertAll($records, ['reindexId' => $reindexId]);
 *     $admin->commitReindex($reindexId); // records not re-sent are removed
 *
 * Writes carry an idempotency key, so a retried write runs once. Pass your own
 * $idempotencyKey to make a write safe to repeat across processes.
 */
final class ShoofAdminClient
{
    private Transport $t;

    /**
     * @param array{host?: string, timeout?: float, maxRetries?: int, headers?: array<string, string>, send?: callable} $options
     *   timeout is in seconds (default 120, since big batches take a while to embed).
     */
    public function __construct(public readonly string $appId, string $apiKey, array $options = [])
    {
        if ($appId === '' || $apiKey === '') {
            throw new \InvalidArgumentException('appId and apiKey are required');
        }
        $this->t = new Transport($apiKey, '/v1/apps/' . rawurlencode($appId), $options, 120.0);
    }

    public function host(): string
    {
        return $this->t->host;
    }

    /** @internal For tests: replaces the sleep between retries. */
    public function setSleep(callable $sleep): void
    {
        $this->t->sleep = $sleep;
    }

    /**
     * Upserts up to 500 records and deletes up to 1,000 by ID.
     *
     * @param array{upserts?: list<array<string, mixed>>, deletes?: list<string>, reindexId?: string} $batch
     * @return array<string, mixed> indexed, updated, skipped, deleted, embedded, errors, warnings?
     */
    public function batch(array $batch, bool $refresh = false, ?string $idempotencyKey = null): array
    {
        return $this->t->json('POST', '/records/batch', [
            'body' => (object) $batch,
            'query' => ['refresh' => $refresh ? true : null],
            'idempotencyKey' => $idempotencyKey ?? Transport::newIdempotencyKey(),
        ]);
    }

    /**
     * Sends any number of records in batches (200 by default, at most 500), and adds up the results.
     *
     * @param list<array<string, mixed>> $records
     * @param array{reindexId?: string, batchSize?: int, onProgress?: callable(int, int): void} $options
     * @return array<string, mixed>
     */
    public function upsertAll(array $records, array $options = []): array
    {
        $size = max(1, min((int) ($options['batchSize'] ?? 200), 500));
        $total = ['indexed' => 0, 'updated' => 0, 'skipped' => 0, 'deleted' => 0, 'embedded' => 0, 'errors' => []];
        $warnings = [];
        $count = count($records);
        for ($i = 0; $i < $count; $i += $size) {
            $batch = ['upserts' => array_slice($records, $i, $size)];
            if (isset($options['reindexId'])) {
                $batch['reindexId'] = $options['reindexId'];
            }
            $r = $this->batch($batch);
            foreach (['indexed', 'updated', 'skipped', 'embedded'] as $k) {
                $total[$k] += (int) ($r[$k] ?? 0);
            }
            array_push($total['errors'], ...($r['errors'] ?? []));
            foreach ($r['warnings'] ?? [] as $w) {
                if (count($warnings) < 50 && !in_array($w, $warnings, true)) {
                    $warnings[] = $w;
                }
            }
            if (isset($options['onProgress'])) {
                ($options['onProgress'])(min($i + $size, $count), $count);
            }
        }
        if ($warnings) {
            $total['warnings'] = $warnings;
        }
        return $total;
    }

    /** @return array<string, mixed> */
    public function getRecord(string $id): array
    {
        return $this->t->json('GET', '/records/' . rawurlencode($id));
    }

    /** @return array<string, mixed> */
    public function deleteRecord(string $id): array
    {
        return $this->t->json('DELETE', '/records/' . rawurlencode($id));
    }

    /**
     * Deletes every record.
     *
     * @return array{deleted: int}
     */
    public function clear(?string $idempotencyKey = null): array
    {
        return $this->t->json('POST', '/records/clear', ['body' => new \stdClass(), 'idempotencyKey' => $idempotencyKey ?? Transport::newIdempotencyKey()]);
    }

    /**
     * Starts a full resync.
     *
     * @param array{copy?: bool, restart?: bool} $options
     * @return array{reindexId: string, startedAt: string, resumed: bool}
     */
    public function startReindex(array $options = [], ?string $idempotencyKey = null): array
    {
        return $this->t->json('POST', '/reindex', ['body' => (object) $options, 'idempotencyKey' => $idempotencyKey ?? Transport::newIdempotencyKey()]);
    }

    /** @return array<string, mixed> */
    public function reindexStatus(): array
    {
        return $this->t->json('GET', '/reindex');
    }

    /**
     * Swaps in the new index and removes records that weren't re-sent. Waits up to 20s
     * for the copy of the live index; past that, throws a 409 reindex_copying.
     *
     * @return array{version: int, swept: int, count: int}
     */
    public function commitReindex(string $reindexId, ?string $idempotencyKey = null): array
    {
        return $this->t->json('POST', '/reindex/commit', ['body' => ['reindexId' => $reindexId], 'idempotencyKey' => $idempotencyKey ?? Transport::newIdempotencyKey()]);
    }

    /** @return array{aborted: bool} */
    public function cancelReindex(): array
    {
        return $this->t->json('DELETE', '/reindex');
    }

    /**
     * Record counts by type and language, embeddings, and any resync.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        return $this->t->json('GET', '/status');
    }

    /**
     * The settings with every default applied, and their version.
     *
     * @return array<string, mixed>
     */
    public function getSettings(): array
    {
        return $this->t->json('GET', '/settings');
    }

    /**
     * Replaces all settings; anything left out goes back to its default.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public function setSettings(array $settings): array
    {
        return $this->t->json('PUT', '/settings', ['body' => (object) $settings]);
    }

    /**
     * Replaces only the top-level settings given.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public function patchSettings(array $settings): array
    {
        return $this->t->json('PATCH', '/settings', ['body' => (object) $settings]);
    }

    /**
     * Sets the facets for a kind of site: "store" or "blog". With $ifUnchanged, only
     * while the facets are still a preset's.
     *
     * @return array<string, mixed>
     */
    public function applyPreset(string $preset, bool $ifUnchanged = false, ?string $idempotencyKey = null): array
    {
        $body = ['preset' => $preset];
        if ($ifUnchanged) {
            $body['ifUnchanged'] = true;
        }
        return $this->t->json('POST', '/settings/preset', ['body' => $body, 'idempotencyKey' => $idempotencyKey ?? Transport::newIdempotencyKey()]);
    }

    /**
     * How many records have each field the settings can name.
     *
     * @return array{records: int, fields: array<string, int>}
     */
    public function fieldCoverage(): array
    {
        return $this->t->json('GET', '/fields/coverage');
    }

    /** @return list<array<string, mixed>> */
    public function getSynonyms(): array
    {
        return $this->t->json('GET', '/synonyms')['synonyms'];
    }

    /**
     * @param list<array<string, mixed>> $synonyms
     * @return list<array<string, mixed>>
     */
    public function setSynonyms(array $synonyms): array
    {
        return $this->t->json('PUT', '/synonyms', ['body' => array_values($synonyms)])['synonyms'];
    }

    /** @return list<array<string, mixed>> */
    public function getRules(): array
    {
        return $this->t->json('GET', '/rules')['rules'];
    }

    /**
     * @param list<array<string, mixed>> $rules
     * @return list<array<string, mixed>>
     */
    public function setRules(array $rules): array
    {
        return $this->t->json('PUT', '/rules', ['body' => array_values($rules)])['rules'];
    }
}
