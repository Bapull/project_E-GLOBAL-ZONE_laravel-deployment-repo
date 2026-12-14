<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SectionControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_shortening_the_end_date_deletes_only_schedules_after_it(): void
    {
        $this->createAdminAndSection();
        $this->createSchedule(1, '2020-05-31 10:00:00');
        $this->createSchedule(2, '2020-06-01 10:00:00');

        $response = $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->patchJson('/api/admin/section/1', [
                'guard' => 'admin',
                'sect_start_date' => '2020-03-01',
                'sect_end_date' => '2020-05-31',
            ]);

        $response->assertOk();
        $this->assertDatabaseHas('schedules', ['sch_id' => 1]);
        $this->assertDatabaseMissing('schedules', ['sch_id' => 2]);
    }

    private function createSchedule(int $id, string $startDate): void
    {
        DB::table('schedules')->insert([
            'sch_id' => $id,
            'sch_sect' => 1,
            'sch_start_date' => $startDate,
            'sch_end_date' => $startDate,
            'sch_for_zoom_pw' => '1234',
        ]);
    }

    private function createAdminAndSection(): void
    {
        DB::table('admins')->insert([
            'id' => 1,
            'account' => 'admin',
            'password' => Hash::make('admin-password-1'),
            'name' => 'Admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('sections')->insert([
            'sect_id' => 1,
            'sect_name' => 'Test Section',
            'sect_start_date' => '2020-03-01 00:00:00',
            'sect_end_date' => '2020-06-30 00:00:00',
        ]);
    }
}
