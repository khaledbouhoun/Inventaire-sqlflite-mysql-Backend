<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/**
 * The production acceptance scenario, in order, with real login tokens
 * (no test shortcut for authentication):
 *
 *  1. an employee logs in;
 *  2. creates records offline (the phone assigns inv_uuid + client revision);
 *  3. reconnects;  4. the records sync (a lost-response retry adds nothing);
 *  5. another employee cannot read or write them;
 *  6. an administrator corrects a line;
 *  7. old clients (stale phone copy, legacy APK) cannot overwrite it;
 *  8. the conflict answer carries the server value while the phone keeps its
 *     own (both values preserved; the phone side is covered by the Flutter
 *     tests of conflict_history);
 *  9. logout, then another employee on the same phone sees nothing of the
 *     first one, whose token no longer works.
 */
class EndToEndFlowTest extends ApiTestCase
{
    private function send(?string $token, string $method, string $uri, array $data = [])
    {
        $headers = ['Accept' => 'application/json', 'X-API-KEY' => self::KEY, 'X-Device-Id' => 'phone-1'];
        if ($token !== null) {
            $headers['Authorization'] = "Bearer {$token}";
        }
        $this->app['auth']->forgetGuards();
        return $this->json($method, $uri, $data, $headers);
    }

    private function login(string $name): string
    {
        $token = $this->send(null, 'POST', '/api/user/login', [
            'usr_nom' => $name, 'usr_pas' => 'secret', 'device_name' => 'mobile-phone-1',
        ])->assertOk()->json('token');
        $this->assertNotEmpty($token);
        return $token;
    }

    private function offlineLine(string $uuid, string $prd, string $exp, float $qte): array
    {
        return [
            'inv_uuid' => $uuid, 'inv_client_rev' => 1,
            'inv_lemp_no' => 1, 'inv_pntg_no' => 1, 'inv_prd_no' => $prd,
            'inv_exp' => $exp, 'inv_qte' => $qte, 'inv_date' => '2026-12-07T09:00:00',
        ];
    }

    public function test_production_acceptance_flow(): void
    {
        // 1. Employee logs in.
        $employee = $this->login('employe');

        // 2. Records created offline, queued on the phone.
        $queued = [
            $this->offlineLine('e7-p1', 'P1', '3*4', 12),
            $this->offlineLine('e7-p2', 'P2', '2,5+0,5', 3),
        ];

        // 3-4. Reconnect: the queue is sent; the first answer is "lost" and resent.
        $first = $this->send($employee, 'POST', '/api/invontaies', $queued[0])->assertCreated();
        $this->send($employee, 'POST', '/api/invontaies', $queued[0])->assertOk()->assertJsonPath('code', 'already_applied');
        $this->send($employee, 'POST', '/api/invontaies', $queued[1])->assertCreated();
        $this->assertSame(2, DB::table('invontaie')->where('inv_usr_no', self::EMPLOYEE)->count());
        $invNo = $first->json('data.inv_no');
        $this->assertSame(self::EMPLOYEE, (int) DB::table('invontaie')->where('inv_no', $invNo)->value('inv_usr_no'));

        // 5. Another employee cannot access them.
        $other = $this->login('autre');
        $this->send($other, 'GET', "/api/invontaies/{$invNo}")->assertForbidden();
        $this->send($other, 'GET', '/api/invontaies?usr_no=' . self::EMPLOYEE)->assertForbidden()->assertJsonPath('code', 'forbidden_employee');
        $this->send($other, 'POST', '/api/invontaies', ['inv_usr_no' => self::EMPLOYEE] + $this->offlineLine('x', 'P1', '1', 1))
            ->assertForbidden()->assertJsonPath('code', 'forbidden_employee');
        $this->send($other, 'POST', "/api/invontaies/{$invNo}", ['inv_exp' => '1'])->assertForbidden();
        $this->assertEmpty(collect($this->send($other, 'GET', '/api/invontaies')->json('data') ?? [])
            ->where('inv_usr_no', self::EMPLOYEE));

        // 6. Administrator corrects the line.
        $admin = $this->login('chef');
        $this->send($admin, 'POST', "/api/invontaies/{$invNo}", ['inv_exp' => '50', 'inv_qte' => 50])
            ->assertOk()->assertJsonPath('data.inv_corrected', true)->assertJsonPath('data.inv_rev', 2);

        // 7. Old clients cannot overwrite the correction.
        //    a) the employee's phone edits its copy based on revision 1:
        $stale = ['inv_client_rev' => 2, 'base_rev' => 1, 'inv_exp' => '13', 'inv_qte' => 13] + $queued[0];
        $conflict = $this->send($employee, 'POST', '/api/invontaies', $stale)->assertStatus(409);
        //    b) a 1.0.0 APK during the transition (shared key only):
        $this->allowLegacyClients();
        $legacy = ['inv_usr_no' => self::EMPLOYEE] + $this->offlineLine('', 'P1', '9', 9);
        unset($legacy['inv_uuid'], $legacy['inv_client_rev']); // 1.0.0 sends neither
        $this->send(null, 'POST', '/api/invontaies', $legacy)
            ->assertStatus(409)->assertJsonPath('code', 'correction_protected');
        $this->allowLegacyClients(false);
        $this->assertEquals(50.0, (float) DB::table('invontaie')->where('inv_no', $invNo)->value('inv_qte'));

        // 8. Both values are preserved: the server keeps the correction and
        //    tells the phone what it is; the phone's 13 was not written over it
        //    and stays on the phone for the employee to decide.
        $conflict->assertJsonPath('data.inv_qte', 50)->assertJsonPath('data.inv_rev', 2)->assertJsonPath('data.inv_corrected', true);
        $this->assertSame(1, DB::table('invontaie')->where('inv_usr_no', self::EMPLOYEE)->where('inv_prd_no', 'P1')->count());

        // 9. Logout; another employee logs in on the same phone.
        $this->send($employee, 'POST', '/api/user/logout')->assertOk();
        $this->send($employee, 'GET', '/api/user/me')->assertStatus(401)->assertJsonPath('code', 'invalid_token');
        $next = $this->login('autre');
        $this->send($next, 'GET', '/api/user/me')->assertOk()->assertJsonPath('usr_no', self::OTHER_EMPLOYEE);
        $res = $this->send($next, 'GET', '/api/invontaies');
        $this->assertContains($res->status(), [200, 404]);
        $this->assertEmpty(collect($res->json('data') ?? [])->where('inv_usr_no', self::EMPLOYEE));
        $this->send($next, 'GET', "/api/invontaies/{$invNo}")->assertForbidden();
    }
}
