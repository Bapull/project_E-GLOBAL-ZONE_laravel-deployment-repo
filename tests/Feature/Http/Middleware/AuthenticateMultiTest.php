<?php

namespace Tests\Feature\Http\Middleware;

use App\Models\Admin;
use App\Models\Student_foreigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Tests\TestCase;

class AuthenticateMultiTest extends TestCase
{
    use RefreshDatabase;

    private static ?array $passportKeys = null;

    protected function setUp(): void
    {
        parent::setUp();

        [$privateKey, $publicKey] = self::passportKeys();
        config([
            'passport.private_key' => $privateKey,
            'passport.public_key' => $publicKey,
        ]);

        // provider 별 personal access client 가 있어야 createToken 이 동작한다.
        $clients = app(ClientRepository::class);
        $clients->createPersonalAccessGrantClient('Admin Personal Access', 'admins');
        $clients->createPersonalAccessGrantClient('Foreigner Personal Access', 'foreigners');
    }

    public function test_returns_401_when_admin_token_calls_foreigner_guard_route(): void
    {
        $this->createAccounts();
        $adminToken = $this->adminToken();

        $response = $this->callApi(
            'GET',
            '/api/foreigner/schedule?guard=foreigner&start_date=2026-12-01&end_date=2026-12-31',
            $adminToken
        );

        $response->assertUnauthorized();
        $response->assertJsonPath('message', Config::get('constants.kor.login.log_in.illegal'));
    }

    public function test_returns_401_when_foreigner_token_calls_admin_guard_route(): void
    {
        $this->createAccounts();
        $foreignerToken = $this->foreignerToken();

        $response = $this->callApi('POST', '/api/logout?guard=admin', $foreignerToken);

        $response->assertUnauthorized();
        $response->assertJsonPath('message', Config::get('constants.kor.login.log_in.illegal'));
    }

    public function test_returns_200_when_foreigner_token_calls_foreigner_guard_route(): void
    {
        $this->createAccounts();
        $foreignerToken = $this->foreignerToken();

        $response = $this->callApi(
            'GET',
            '/api/foreigner/schedule?guard=foreigner&start_date=2026-12-01&end_date=2026-12-31',
            $foreignerToken
        );

        $response->assertOk();
    }

    public function test_returns_200_and_revokes_token_when_admin_token_logs_out_with_admin_guard(): void
    {
        $this->createAccounts();
        $adminToken = $this->adminToken();

        $response = $this->callApi('POST', '/api/logout?guard=admin', $adminToken);

        $response->assertOk();
        $this->assertTrue(DB::table('oauth_access_tokens')->where('revoked', true)->exists());
    }

    /**
     * admins.id 와 student_foreigners.std_for_id 가 모두 1 이므로,
     * provider 검사가 없다면 두 계정 간 토큰 교차 사용이 통과해 버린다.
     */
    private function createAccounts(): void
    {
        DB::table('departments')->insert([
            'dept_id' => 1,
            'dept_name' => 'Test Department',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('admins')->insert([
            'id' => 1,
            'account' => 'admin',
            'password' => bcrypt('admin-password'),
            'name' => 'Admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Student_foreigner::factory()->create([
            'std_for_id' => 1,
            'std_for_dept' => 1,
        ]);
    }

    private function adminToken(): string
    {
        return Admin::query()->findOrFail(1)->createToken('admin-test')->accessToken;
    }

    private function foreignerToken(): string
    {
        return Student_foreigner::query()->findOrFail(1)->createToken('foreigner-test')->accessToken;
    }

    /**
     * 요청 사이에 guard 가 이전 사용자를 캐시하지 않도록 초기화한다.
     */
    private function callApi(string $method, string $uri, string $token): TestResponse
    {
        Auth::forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token)->json($method, $uri);
    }

    /** @return array{0: string, 1: string} */
    private static function passportKeys(): array
    {
        if (self::$passportKeys === null) {
            $keyPair = openssl_pkey_new([
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'private_key_bits' => 2048,
            ]);
            openssl_pkey_export($keyPair, $privateKey);

            self::$passportKeys = [$privateKey, openssl_pkey_get_details($keyPair)['key']];
        }

        return self::$passportKeys;
    }
}
