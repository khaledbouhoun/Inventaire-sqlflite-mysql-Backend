<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** Login, personal tokens, logout and rate limiting. */
class AuthTest extends ApiTestCase
{
    public function test_login_with_device_name_returns_a_personal_token(): void
    {
        $res = $this->legacyApi('POST', '/api/user/login', ['usr_nom' => 'employe', 'usr_pas' => 'secret', 'device_name' => 'phone-1'])
            ->assertStatus(200)
            ->assertJsonPath('usr_no', 7)
            ->assertJsonPath('usr_role', 'employee')
            ->assertJsonPath('usr_lemp_nom', 'Dépôt A')
            ->assertJsonPath('token_type', 'Bearer');
        $token = $res->json('token');
        $this->assertNotEmpty($token);
        $this->assertNotNull($res->json('expires_at'));

        $this->app['auth']->forgetGuards();
        $this->json('GET', '/api/user/me', [], ['X-API-KEY' => self::KEY, 'Authorization' => "Bearer {$token}"])
            ->assertStatus(200)->assertJsonPath('usr_no', 7)->assertJsonPath('usr_pntg_nom', 'Tour 1');
    }

    public function test_old_apk_login_is_unchanged_and_gets_no_token(): void
    {
        $this->legacyApi('POST', '/api/user/login', ['usr_nom' => 'employe', 'usr_pas' => 'secret'])
            ->assertStatus(200)->assertJsonMissingPath('token')->assertJsonPath('usr_no', 7);
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }

    public function test_wrong_password_is_refused(): void
    {
        $this->legacyApi('POST', '/api/user/login', ['usr_nom' => 'employe', 'usr_pas' => 'nope', 'device_name' => 'p'])
            ->assertStatus(401)->assertJsonPath('code', 'invalid_credentials')->assertJsonMissingPath('token');
    }

    public function test_one_active_token_per_device_and_logout_revokes_it(): void
    {
        $login = fn () => $this->legacyApi('POST', '/api/user/login', ['usr_nom' => 'employe', 'usr_pas' => 'secret', 'device_name' => 'phone-1'])->json('token');
        $first = $login();
        $second = $login();
        $this->assertSame(1, DB::table('personal_access_tokens')->where('name', 'phone-1')->count());
        $headers = fn ($t) => ['X-API-KEY' => self::KEY, 'Authorization' => "Bearer {$t}"];

        $this->app['auth']->forgetGuards();
        $this->json('GET', '/api/user/me', [], $headers($first))->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->json('POST', '/api/user/logout', [], $headers($second))->assertStatus(200);
        $this->app['auth']->forgetGuards();
        $this->json('GET', '/api/user/me', [], $headers($second))->assertStatus(401)->assertJsonPath('code', 'invalid_token');
    }

    public function test_expired_token_is_refused(): void
    {
        $this->tokenFor(7);
        DB::table('personal_access_tokens')->update(['expires_at' => now()->subMinute()]);
        $this->api('GET', '/api/user/me')->assertStatus(401)->assertJsonPath('code', 'invalid_token');
    }

    public function test_directory_exposes_names_only(): void
    {
        $res = $this->legacyApi('GET', '/api/user/directory')->assertStatus(200)->assertJsonCount(3);
        $this->assertSame(['usr_no', 'usr_nom'], array_keys($res->json('0')));
    }

    public function test_admins_list_exposes_admin_names_only(): void
    {
        $this->legacyApi('GET', '/api/user/admins')->assertStatus(200)
            ->assertExactJson([['usr_no' => 9, 'usr_nom' => 'chef']]);
        $this->getJson('/api/user/admins')->assertStatus(401);
    }

    public function test_rate_limit_is_per_employee_and_sends_retry_after(): void
    {
        config(['inventory.rate_limits.per_user' => 3]);
        for ($i = 0; $i < 3; $i++) {
            $this->api('GET', '/api/test')->assertStatus(200);
        }
        $this->api('GET', '/api/test')->assertStatus(429)->assertHeader('Retry-After');
        // Another employee on the same site IP has their own budget.
        $this->asEmployee(8, 'GET', '/api/test')->assertStatus(200);
    }

    public function test_login_attempts_are_limited_per_account(): void
    {
        config(['inventory.rate_limits.login_per_user' => 2]);
        for ($i = 0; $i < 2; $i++) {
            $this->legacyApi('POST', '/api/user/login', ['usr_nom' => 'employe', 'usr_pas' => 'bad'])->assertStatus(401);
        }
        $this->legacyApi('POST', '/api/user/login', ['usr_nom' => 'employe', 'usr_pas' => 'secret'])->assertStatus(429);
    }
}
