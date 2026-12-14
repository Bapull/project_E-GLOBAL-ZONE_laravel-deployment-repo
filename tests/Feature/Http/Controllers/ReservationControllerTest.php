<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Admin;
use App\Models\Student_foreigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ReservationControllerTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([[]])]
    #[TestWith([['not_permission_std_kor_id_list' => [1000001]]])]
    public function test_admin_permission_returns_500_when_the_permission_list_is_missing(array $lists): void
    {
        $this->createReservation();

        $response = $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->patchJson('/api/admin/reservation/permission/1', ['guard' => 'admin', ...$lists]);

        $response->assertInternalServerError();
        $this->assertDatabaseHas('reservations', ['res_id' => 1, 'res_state_of_permission' => 0]);
    }

    public function test_foreigner_permission_returns_500_when_the_permission_list_is_missing(): void
    {
        $this->createReservation();

        $response = $this->actingAs(Student_foreigner::query()->findOrFail(2000001), 'foreigner')
            ->patchJson('/api/foreigner/reservation/permission/1', ['guard' => 'foreigner']);

        $response->assertInternalServerError();
        $this->assertDatabaseHas('reservations', ['res_id' => 1, 'res_state_of_permission' => 0]);
    }

    public function test_foreigner_approves_students_without_the_not_permission_list(): void
    {
        $this->createReservation();

        $response = $this->actingAs(Student_foreigner::query()->findOrFail(2000001), 'foreigner')
            ->patchJson('/api/foreigner/reservation/permission/1', [
                'guard' => 'foreigner',
                'permission_std_kor_id_list' => [1000001],
            ]);

        $response->assertOk();
        $this->assertDatabaseHas('reservations', ['res_id' => 1, 'res_state_of_permission' => 1]);
    }

    private function createReservation(): void
    {
        $timestamps = ['created_at' => now(), 'updated_at' => now()];

        DB::table('departments')->insert(['dept_id' => 1, 'dept_name' => 'Test Department', ...$timestamps]);
        DB::table('admins')->insert([
            'id' => 1,
            'account' => 'admin',
            'password' => Hash::make('admin-password-1'),
            'name' => 'Admin',
            ...$timestamps,
        ]);
        DB::table('student_foreigners')->insert([
            'std_for_id' => 2000001,
            'password' => Hash::make('foreigner-password-1'),
            'std_for_dept' => 1,
            'std_for_name' => 'Foreigner',
            'std_for_lang' => 'English',
            'std_for_country' => 'USA',
            ...$timestamps,
        ]);
        DB::table('student_koreans')->insert([
            'std_kor_id' => 1000001,
            'std_kor_dept' => 1,
            'std_kor_name' => 'Korean',
            'std_kor_phone' => '01000000000',
            'std_kor_mail' => 'korean@g.yju.ac.kr',
            ...$timestamps,
        ]);
        DB::table('sections')->insert([
            'sect_id' => 1,
            'sect_name' => 'Test Section',
            'sect_start_date' => '2020-03-01 00:00:00',
            'sect_end_date' => '2020-06-30 00:00:00',
        ]);
        DB::table('schedules')->insert([
            'sch_id' => 1,
            'sch_sect' => 1,
            'sch_std_for' => 2000001,
            'sch_start_date' => '2020-04-01 10:00:00',
            'sch_end_date' => '2020-04-01 10:30:00',
            'sch_for_zoom_pw' => '1234',
        ]);
        DB::table('reservations')->insert(['res_id' => 1, 'res_sch' => 1, 'res_std_kor' => 1000001, ...$timestamps]);
    }
}
