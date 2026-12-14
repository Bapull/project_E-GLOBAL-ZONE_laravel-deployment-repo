<?php

namespace Tests\Feature\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DailyScheduleClosuresTest extends TestCase
{
    use RefreshDatabase;

    public function test_increments_delay_input_when_unentered_schedule_has_korean_reservation(): void
    {
        $this->createFixtures();
        $this->createKoreanStudent();
        $scheduleId = $this->insertUnenteredSchedule();
        DB::table('reservations')->insert([
            'res_sch' => $scheduleId,
            'res_std_kor' => 1000001,
            'res_state_of_permission' => 0,
            'res_state_of_attendance' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->runDailyScheduleClosures();

        $this->assertSame(1, (int) DB::table('student_foreigners')->where('std_for_id', 1)->value('std_for_num_of_delay_input'));
        $this->assertFalse((bool) DB::table('schedules')->where('sch_id', $scheduleId)->value('sch_state_of_permission'));
    }

    public function test_grants_permission_when_unentered_schedule_has_no_korean_reservation(): void
    {
        $this->createFixtures();
        $scheduleId = $this->insertUnenteredSchedule();

        $this->runDailyScheduleClosures();

        $this->assertTrue((bool) DB::table('schedules')->where('sch_id', $scheduleId)->value('sch_state_of_permission'));
        $this->assertSame(0, (int) DB::table('student_foreigners')->where('std_for_id', 1)->value('std_for_num_of_delay_input'));
    }

    private function createFixtures(): void
    {
        DB::table('departments')->insert([
            'dept_id' => 1,
            'dept_name' => 'Test Department',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('sections')->insert([
            'sect_id' => 1,
            'sect_name' => 'Fall 2026',
            'sect_start_date' => '2026-09-01 00:00:00',
            'sect_end_date' => '2026-12-31 00:00:00',
        ]);

        // 결과 미입력 판정 기간(result_input_deadline)을 1일로 고정한다.
        DB::table('settings')->insert([
            'setting_date' => '2026-12-01 00:00:00',
            'result_input_deadline' => 1,
            'res_end_period' => 1,
        ]);

        DB::table('student_foreigners')->insert([
            'std_for_id' => 1,
            'password' => bcrypt('foreigner-password'),
            'std_for_dept' => 1,
            'std_for_name' => 'Foreigner',
            'std_for_lang' => 'English',
            'std_for_country' => 'USA',
            'std_for_num_of_delay_permission' => 0,
            'std_for_num_of_delay_input' => 0,
            'std_for_state_of_favorite' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createKoreanStudent(): void
    {
        DB::table('student_koreans')->insert([
            'std_kor_id' => 1000001,
            'std_kor_dept' => 1,
            'std_kor_name' => 'Hong Gildong',
            'std_kor_phone' => '010-1234-5678',
            'std_kor_mail' => 'student@g.yju.ac.kr',
            'std_kor_state_of_permission' => true,
            'std_kor_state_of_restriction' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * 어제 날짜의 결과 미입력 스케줄 (sch_state_of_result_input = 0) 을 만든다.
     * 콜백 내부가 date() / strtotime() 을 쓰므로 실제 시각 기준으로 날짜를 잡는다.
     */
    private function insertUnenteredSchedule(): int
    {
        return DB::table('schedules')->insertGetId([
            'sch_sect' => 1,
            'sch_std_for' => 1,
            'sch_start_date' => now()->subDay()->setTime(10, 0)->format('Y-m-d H:i:s'),
            'sch_end_date' => now()->subDay()->setTime(11, 0)->format('Y-m-d H:i:s'),
            'sch_state_of_result_input' => 0,
            'sch_state_of_permission' => 0,
            'sch_for_zoom_pw' => '',
        ]);
    }

    /**
     * routes/console.php 의 Schedule::call 클로저를 등록한 뒤 실행한다.
     * artisan 호출이 콘솔 커널을 부트스트랩하여 routes/console.php 를 로드한다.
     */
    private function runDailyScheduleClosures(): void
    {
        $this->artisan('schedule:list')->assertExitCode(0);

        foreach (app(Schedule::class)->events() as $event) {
            $event->run(app());
        }
    }
}
