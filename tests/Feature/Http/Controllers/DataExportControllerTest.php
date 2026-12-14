<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DataExportControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_department_export_sends_old_style_content_disposition(): void
    {
        $this->createAdminAndDepartment();

        $response = $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->get('/api/admin/export/department?guard=admin');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->assertHeader('Content-Disposition', 'attachment; filename="계열, 학과 목록.xlsx"');
    }

    public function test_department_export_is_not_cacheable_by_shared_caches(): void
    {
        $this->createAdminAndDepartment();

        $response = $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->get('/api/admin/export/department?guard=admin');

        $response->assertOk();
        $response->assertHeader('Cache-Control', 'max-age=0, private');
    }

    private function createAdminAndDepartment(): void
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
            'password' => Hash::make('admin-password-1'),
            'name' => 'Admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
