<?php

namespace Tests\Feature;

class ApiKeyTest extends ApiTestCase
{
    public function test_valid_key_is_accepted(): void
    {
        $this->api('GET', '/api/test')->assertStatus(200);
    }

    public function test_missing_key_returns_401_with_code(): void
    {
        // e.g. an APK built without --dart-define-from-file=env.json
        $this->api('GET', '/api/test', [], null)
            ->assertStatus(401)
            ->assertJsonPath('code', 'missing_api_key');
        $this->api('GET', '/api/test', [], '')
            ->assertStatus(401)
            ->assertJsonPath('code', 'missing_api_key');
    }

    public function test_rotated_server_key_rejects_old_clients_with_invalid_code(): void
    {
        config(['app.api_key' => 'new-rotated-key']);
        $this->api('GET', '/api/test')
            ->assertStatus(401)
            ->assertJsonPath('code', 'invalid_api_key');
        $this->api('GET', '/api/test', [], 'new-rotated-key')->assertStatus(200);
    }

    public function test_unconfigured_server_key_is_a_server_error(): void
    {
        config(['app.api_key' => '']);
        $this->api('GET', '/api/test')
            ->assertStatus(500)
            ->assertJsonPath('code', 'server_api_key_missing');
    }
}
