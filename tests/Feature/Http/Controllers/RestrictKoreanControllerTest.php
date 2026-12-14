<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RestrictKoreanControllerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 이용 제한 기록이 없는 학생은 500 이 아니라 202 실패 응답을 받아야 한다.
     */
    public function test_index_returns_202_when_student_has_no_restriction(): void
    {
        $this->createAdmin();

        $response = $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->getJson('/api/admin/korean/restrict?guard=admin&std_kor_id=1000002');

        $response->assertStatus(202);
        $response->assertJsonPath('message', Config::get('constants.kor.restrict.index.failure'));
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
}
