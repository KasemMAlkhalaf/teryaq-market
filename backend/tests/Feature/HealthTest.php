<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Needs the compose stack (Postgres, Redis, Meilisearch, MinIO) running. */
class HealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_everything_up(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('data.status', 'ok')
            ->assertJsonPath('data.checks.database.status', 'up')
            ->assertJsonPath('data.checks.redis.status', 'up')
            ->assertJsonPath('data.checks.search.status', 'up')
            ->assertJsonPath('data.checks.storage.status', 'up');
    }

    public function test_a_dependency_down_gives_503_without_leaking_details(): void
    {
        Http::fake(['*/health' => Http::response('boom: internal host meili-7', 500)]);

        $response = $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('data.status', 'degraded')
            ->assertJsonPath('data.checks.search.status', 'down');
        $this->assertStringNotContainsString('meili-7', $response->getContent());
    }
}
