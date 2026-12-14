<?php

namespace Tests\Feature\Http\Middleware;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as GoogleUser;
use Mockery;
use Tests\TestCase;

class GoogleAuthTest extends TestCase
{
    use RefreshDatabase;

    private const array AUTHORIZATION = ['Authorization' => 'Bearer google-access-token'];

    public function test_returns_ok_for_approved_g_suite_member(): void
    {
        $this->createApprovedKoreanStudent('student@g.yju.ac.kr');
        $this->fakeGoogleUser('student@g.yju.ac.kr');

        $response = $this->getJson('/api/korean/schedule', self::AUTHORIZATION);

        $response->assertOk();
    }

    public function test_returns_422_when_google_user_is_not_registered(): void
    {
        $this->fakeGoogleUser('unregistered@g.yju.ac.kr');

        $response = $this->getJson('/api/korean/schedule', self::AUTHORIZATION);

        $response->assertUnprocessable();
        $response->assertJsonPath('message', '회원 가입 후 이용 가능합니다.');
    }

    private function createApprovedKoreanStudent(string $mail): void
    {
        DB::table('departments')->insert([
            'dept_id' => 1,
            'dept_name' => 'Test Department',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('student_koreans')->insert([
            'std_kor_id' => 1000001,
            'std_kor_dept' => 1,
            'std_kor_name' => 'Hong Gildong',
            'std_kor_phone' => '010-1234-5678',
            'std_kor_mail' => $mail,
            'std_kor_state_of_permission' => true,
            'std_kor_state_of_restriction' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 한국인 학생 스케줄 조회는 환경설정 행이 있어야 동작한다.
        DB::table('settings')->insert([
            'setting_date' => '2026-12-01 00:00:00',
            'result_input_deadline' => 1,
        ]);
    }

    private function fakeGoogleUser(string $email): void
    {
        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('userFromToken')->andReturn(GoogleUser::fake(['email' => $email]));

        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }
}
