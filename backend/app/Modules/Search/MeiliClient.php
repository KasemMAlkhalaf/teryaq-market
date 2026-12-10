<?php

namespace App\Modules\Search;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The few Meilisearch REST calls we need, over Laravel's HTTP client (no
 * SDK dependency). Index names get MEILISEARCH_PREFIX, so tests use their
 * own indexes and never touch development data.
 */
class MeiliClient
{
    public function index(string $name): string
    {
        return config('services.meilisearch.prefix').$name;
    }

    /** @param array<string, mixed> $settings */
    public function configure(string $index, array $settings): void
    {
        $this->wait($this->request()->post('/indexes', ['uid' => $this->index($index), 'primaryKey' => 'id'])->json('taskUid'));
        $this->wait($this->request()->patch("/indexes/{$this->index($index)}/settings", $settings)->throw()->json('taskUid'));
    }

    /** @param list<array<string, mixed>> $documents */
    public function upsert(string $index, array $documents): void
    {
        if ($documents === []) {
            return;
        }
        $this->wait($this->request()->post("/indexes/{$this->index($index)}/documents", $documents)->throw()->json('taskUid'));
    }

    /** @param list<int|string> $ids */
    public function delete(string $index, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $this->wait($this->request()->post("/indexes/{$this->index($index)}/documents/delete-batch", array_values($ids))->throw()->json('taskUid'));
    }

    public function clear(string $index): void
    {
        $response = $this->request()->delete("/indexes/{$this->index($index)}/documents");
        if ($response->status() !== 404) {
            $this->wait($response->throw()->json('taskUid'));
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function search(string $index, array $params): array
    {
        return $this->request()->post("/indexes/{$this->index($index)}/search", $params)->throw()->json();
    }

    /**
     * Writes are asynchronous in Meilisearch; waiting keeps "saved, then
     * searchable" true for the next request, and makes failures visible.
     */
    private function wait(?int $taskUid): void
    {
        if ($taskUid === null) {
            return;
        }
        $deadline = microtime(true) + 10;
        do {
            $task = $this->request()->get("/tasks/{$taskUid}")->throw()->json();
            if (in_array($task['status'] ?? null, ['succeeded', 'failed', 'canceled'], true)) {
                if ($task['status'] !== 'succeeded' && ($task['error']['code'] ?? null) !== 'index_already_exists') {
                    throw new RuntimeException('Meilisearch task failed: '.json_encode($task['error'] ?? $task['status']));
                }

                return;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException("Meilisearch task {$taskUid} did not finish in time.");
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.meilisearch.host'), '/'))
            ->withToken((string) config('services.meilisearch.key'))
            ->acceptJson()
            ->timeout(5);
    }
}
