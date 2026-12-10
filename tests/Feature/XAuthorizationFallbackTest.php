<?php

namespace Tests\Feature;

/**
 * Hosts that strip "Authorization" before PHP: the apps also send
 * "X-Authorization: Bearer <token>" and it must work the same way.
 */
class XAuthorizationFallbackTest extends ApiTestCase
{
    private function token(): string
    {
        return $this->legacyApi('POST', '/api/user/login', ['usr_nom' => 'employe', 'usr_pas' => 'secret', 'device_name' => 'phone-x'])
            ->assertStatus(200)->json('token');
    }

    public function test_x_authorization_alone_authenticates(): void
    {
        $token = $this->token();
        $this->app['auth']->forgetGuards();
        $this->json('GET', '/api/user/me', [], ['X-API-KEY' => self::KEY, 'X-Authorization' => "Bearer {$token}"])
            ->assertStatus(200)->assertJsonPath('usr_no', 7);
    }

    public function test_real_authorization_header_wins(): void
    {
        $token = $this->token();
        $this->app['auth']->forgetGuards();
        $this->json('GET', '/api/user/me', [], [
            'X-API-KEY' => self::KEY,
            'Authorization' => 'Bearer 999|forged',
            'X-Authorization' => "Bearer {$token}",
        ])->assertStatus(401)->assertJsonPath('code', 'invalid_token');
    }

    public function test_bad_x_authorization_is_ignored(): void
    {
        $this->app['auth']->forgetGuards();
        $this->json('GET', '/api/user/me', [], ['X-API-KEY' => self::KEY, 'X-Authorization' => 'Basic abc'])
            ->assertStatus(401);
        $this->json('GET', '/api/user/me', [], ['X-API-KEY' => self::KEY, 'X-Authorization' => 'Bearer 999|forged'])
            ->assertStatus(401)->assertJsonPath('code', 'invalid_token');
    }
}
