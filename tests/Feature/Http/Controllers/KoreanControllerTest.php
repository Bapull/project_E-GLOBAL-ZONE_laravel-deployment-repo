<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as GoogleUser;
use Mockery;
use Tests\TestCase;

class KoreanControllerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 이용 제한 학생 목록 페이지네이션 응답에 links 키가 포함되지 않아야 한다.
     */
    public function test_paginated_list_has_no_links(): void
    {
        $this->createAdmin();
        DB::table('departments')->insert([
            'dept_id' => 1,
            'dept_name' => 'Computer Science',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('student_koreans')->insert([
            'std_kor_id' => 1000002,
            'std_kor_dept' => 1,
            'std_kor_name' => 'Hong Gildong',
            'std_kor_phone' => '010-1234-5678',
            'std_kor_mail' => 'student@g.example.com',
            'std_kor_state_of_permission' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->getJson('/api/admin/korean?guard=admin&orderby=std_kor_dept');

        $response->assertOk();
        $this->assertArrayNotHasKey('links', $response->json('data'));
        $this->assertSame(10, $response->json('data.per_page'));
    }

    private function createAdmin(): void
    {
        DB::table('admins')->insert([
            'id' => 1,
            'account' => 'admin',
            'password' => Hash::make('admin-password-1'),
            'name' => 'Admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_rejects_non_g_suite_mail_with_422_and_creates_no_account(): void
    {
        $this->fakeGoogleUser('student@gmail.com');

        $response = $this->postJson('/api/korean/account', [
            'std_kor_id' => 1000002,
            'std_kor_dept' => 1,
            'std_kor_name' => 'Hong Gildong',
            'std_kor_phone' => '010-1234-5678',
        ], ['Authorization' => 'Bearer google-access-token']);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['std_kor_mail'], 'error');
        $this->assertDatabaseMissing('student_koreans', ['std_kor_id' => 1000002]);
    }

    private function fakeGoogleUser(string $email): void
    {
        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('userFromToken')->andReturn(GoogleUser::fake(['email' => $email]));

        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }
}
