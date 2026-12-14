<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Admin;
use App\Models\Student_foreigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Js;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Tests\TestCase;

class LoginControllerTest extends TestCase
{
    use RefreshDatabase;

    private const string OLD_PASSWORD = 'old-password-1';

    private const string NEW_PASSWORD = 'new-password-1';

    private const string INITIAL_PASSWORD = 'initial-password-1';

    private const string FAILURE_ALERT = "비밀번호 변경을 실패하였습니다.\n다시 로그인해주세요.";

    private const string SUCCESS_ALERT = "비밀번호 변경을 성공하였습니다.\n다시 로그인해주세요.";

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

    public function test_keeps_password_and_fails_when_token_is_missing(): void
    {
        $this->createAccounts();

        $response = $this->postPasswordUpdate([
            'provider' => 'foreigners',
            'account' => '1',
        ]);

        $this->assertPasswordUpdateMessage($response, self::FAILURE_ALERT);
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, Student_foreigner::find(1)->password));
    }

    public function test_keeps_password_and_fails_when_token_is_garbage(): void
    {
        $this->createAccounts();

        $response = $this->postPasswordUpdate([
            'provider' => 'foreigners',
            'account' => '1',
            'token' => 'garbage-token',
        ]);

        $this->assertPasswordUpdateMessage($response, self::FAILURE_ALERT);
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, Student_foreigner::find(1)->password));
    }

    public function test_keeps_password_and_fails_when_token_belongs_to_another_account(): void
    {
        $this->createAccounts();
        $otherForeignerToken = $this->createForeigner(2)->createToken('other-test')->accessToken;

        $response = $this->postPasswordUpdate([
            'provider' => 'foreigners',
            'account' => '1',
            'token' => $otherForeignerToken,
        ]);

        $this->assertPasswordUpdateMessage($response, self::FAILURE_ALERT);
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, Student_foreigner::find(1)->password));
    }

    /**
     * 관리자 토큰(admins.id = 1)은 std_for_id = 1 인 외국인과 id 가 같다.
     * provider 검사가 빠지면 이 요청이 외국인 1 의 비밀번호를 바꿔 버린다.
     */
    public function test_keeps_password_and_fails_when_admin_token_is_sent_for_foreigner_provider(): void
    {
        $this->createAccounts();
        $adminToken = Admin::query()->findOrFail(1)->createToken('admin-test')->accessToken;

        $response = $this->postPasswordUpdate([
            'provider' => 'foreigners',
            'account' => '1',
            'token' => $adminToken,
        ]);

        $this->assertPasswordUpdateMessage($response, self::FAILURE_ALERT);
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, Student_foreigner::find(1)->password));
    }

    public function test_changes_foreigner_password_when_own_token_is_sent(): void
    {
        $this->createAccounts();
        $foreignerToken = Student_foreigner::query()->findOrFail(1)->createToken('foreigner-test')->accessToken;

        $response = $this->postPasswordUpdate([
            'provider' => 'foreigners',
            'account' => '1',
            'token' => $foreignerToken,
        ]);

        $this->assertPasswordUpdateMessage($response, self::SUCCESS_ALERT);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, Student_foreigner::find(1)->password));
    }

    public function test_changes_admin_password_when_own_token_is_sent(): void
    {
        $this->createAccounts();
        $adminToken = Admin::query()->findOrFail(1)->createToken('admin-test')->accessToken;

        $response = $this->postPasswordUpdate([
            'provider' => 'admins',
            'account' => 'admin',
            'token' => $adminToken,
        ]);

        $this->assertPasswordUpdateMessage($response, self::SUCCESS_ALERT);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, Admin::query()->findOrFail(1)->password));
    }

    /**
     * ADMIN_URL, MAIN_URL 이 비어 있어도 변경 성공 알림이 출력되어야 한다.
     */
    public function test_renders_success_alert_when_uri_config_is_null(): void
    {
        config([
            'constants.uri.main' => null,
            'constants.uri.admin' => null,
        ]);
        $this->createAccounts();
        $foreignerToken = Student_foreigner::query()->findOrFail(1)->createToken('foreigner-test')->accessToken;

        $response = $this->postPasswordUpdate([
            'provider' => 'foreigners',
            'account' => '1',
            'token' => $foreignerToken,
        ]);

        $response->assertViewIs('password_update');
        $response->assertSee('go_main_page('.Js::from(self::SUCCESS_ALERT).', ', false);
        $response->assertDontSee('잘못된 접근입니다.');
    }

    public function test_renders_password_update_form_with_token_on_initial_foreigner_login(): void
    {
        config(['auth.initial_password.foreigners' => self::INITIAL_PASSWORD]);
        $this->createAccounts(self::INITIAL_PASSWORD);

        $response = $this->post('/api/login/foreigner', [
            'std_for_id' => '1',
            'password' => self::INITIAL_PASSWORD,
            'provider' => 'foreigners',
        ]);

        $response->assertViewIs('password_update');
        $response->assertSee('name="token" value="'.$response->viewData('token').'"', false);
    }

    public function test_renders_password_update_form_with_token_on_initial_admin_login(): void
    {
        config(['auth.initial_password.admins' => self::INITIAL_PASSWORD]);
        $this->createAccounts(self::INITIAL_PASSWORD);

        $response = $this->post('/api/login/admin', [
            'account' => 'admin',
            'password' => self::INITIAL_PASSWORD,
            'provider' => 'admins',
        ]);

        $response->assertViewIs('password_update');
        $response->assertSee('name="token" value="'.$response->viewData('token').'"', false);
    }

    /**
     * 관리자 1 과 외국인 1 을 함께 만들어 두 계정의 id 가 겹치도록 한다.
     */
    private function createAccounts(string $password = self::OLD_PASSWORD): void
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
            'password' => Hash::make($password),
            'name' => 'Admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->createForeigner(1, $password);
    }

    private function createForeigner(int $stdForId, string $password = self::OLD_PASSWORD): Student_foreigner
    {
        return Student_foreigner::factory()->create([
            'std_for_id' => $stdForId,
            'std_for_dept' => 1,
            'password' => Hash::make($password),
        ]);
    }

    /**
     * @param  array<string, string>  $payload
     */
    private function postPasswordUpdate(array $payload): TestResponse
    {
        Auth::forgetGuards();

        return $this->post('/api/password/update', array_merge([
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ], $payload));
    }

    private function assertPasswordUpdateMessage(TestResponse $response, string $message): void
    {
        $response->assertViewIs('password_update');
        $response->assertViewHas('alert_message', $message);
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
