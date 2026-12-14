<?php

namespace App\Http\Controllers;

use App\Models\Reservation;
use App\Models\Schedule;
use App\Models\Section;
use App\Models\Work_student_foreigner;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

class SectionController extends Controller
{
    /**
     * 년도별 등록된 전체 학기 목록 조회
     */
    public function index(Request $request): JsonResponse
    {
        $rules = [
            'year' => 'integer|distinct|min:2019|max:2999',
            'name' => 'string',
            'sect_id' => 'integer',
        ];

        $validated_result = self::request_validator(
            $request,
            $rules,
            Config::get('constants.kor.section.index_year.failure')
        );

        if (is_object($validated_result)) {
            return $validated_result;
        }

        if (! empty($request->input('name'))) {
            $section_data = Section::where('sect_name', $request->input('name'))->get()->first();
        } elseif (! empty($request->input('sect_id'))) {
            $section_data = Section::find($request->input('sect_id'));
        } else {
            $section_data = Section::whereYear('sect_start_date', $request->input('year'))->orderByDesc('sect_start_date')->get();
            // 학기별 등록 유학생 학생 인원수 추가.
            foreach ($section_data as $section) {
                $section['std_for_count'] = Work_student_foreigner::where('work_sect', $section->sect_id)->count();
            }
        }

        return self::response_json(Config::get('constants.kor.section.index_year.success'), 200, $section_data);
    }

    /**
     * 한국인학생 - 참석한 학기 목록 조회
     */
    public function std_kor_attendanced_index(Request $request): JsonResponse
    {
        $std_kor_id = $request->input('std_kor_info')['std_kor_id'];

        $attendanced_section_data = Reservation::select(DB::raw('count(*) as res_count'), 'sect_id', 'sect_name', 'sect_start_date', 'sect_end_date')
            ->join('schedules as sch', 'sch_id', 'res_sch')
            ->join('sections', 'sect_id', 'sch_sect')
            ->where('res_std_kor', $std_kor_id)
            ->where('res_state_of_attendance', true)
            ->groupBy('sect_id')
            ->orderByDesc('sect_start_date')
            ->get();

        $is_non_attendanced_data = $attendanced_section_data->count() == 0;

        if ($is_non_attendanced_data) {
            return self::response_json(Config::get('constants.kor.section.index_kor.failure'));
        }

        return self::response_json(Config::get('constants.kor.section.index_kor.success'), 200, $attendanced_section_data);
    }

    /**
     * 학기 등록
     */
    public function store(Request $request): JsonResponse
    {
        $rules = [
            'sect_name' => 'required|string|unique:sections,sect_name',
            'sect_start_date' => 'required|date',
            'sect_end_date' => 'required|date|after_or_equal:sect_start_date',
        ];

        $validated_result = self::request_validator(
            $request,
            $rules,
            Config::get('constants.kor.section.store.failure')
        );

        if (is_object($validated_result)) {
            return $validated_result;
        }

        $create_section = Section::create([
            'sect_name' => $request->input('sect_name'),
            'sect_start_date' => $request->input('sect_start_date'),
            'sect_end_date' => $request->input('sect_end_date'),
        ]);

        return self::response_json(Config::get('constants.kor.section.store.success'), 201, $create_section);
    }

    /**
     * 학기 수정
     */
    public function update(Request $request, Section $sect_id): JsonResponse
    {
        $rules = [
            'sect_start_date' => 'required|date',
            'sect_end_date' => 'required|date|after_or_equal:sect_start_date',
            'guard' => 'required|string|in:admin',
        ];

        $validated_result = self::request_validator(
            $request,
            $rules,
            Config::get('constants.kor.section.update.failure')
        );

        if (is_object($validated_result)) {
            return $validated_result;
        }

        /**
         * [IF] 학기 시작 후 학기 일자를 당길 경우
         * 기존 스케줄 삭제.
         * [ELSE]
         * 날짜 연장.
         */
        // 학기 시작 날짜 검사.
        $old_sect_end_date = strtotime($sect_id['sect_end_date']);
        $new_sect_end_date = $request->input('sect_end_date');

        $old_sect_start_date = strtotime($sect_id['sect_start_date']);
        $new_sect_start_date = $request->input('sect_start_date');

        $now_date = strtotime('Now');
        // dd($old_sect_start_date < $now_date, $old_sect_start_date < strtotime($new_sect_start_date));
        if (($old_sect_start_date < $now_date) && ($old_sect_start_date < strtotime($new_sect_start_date))) {
            return self::response_json_error(Config::get('constants.kor.section.update.over_date'));
        }

        if ($old_sect_end_date > strtotime($new_sect_end_date)) {
            Schedule::where('sch_sect', $sect_id['sect_id'])
                ->whereDate('sch_start_date', '>=', date('Y-m-d', strtotime($new_sect_end_date.'+1 day')))
                ->delete();
        }

        $sect_id->update([
            'sect_start_date' => $new_sect_start_date,
            'sect_end_date' => $new_sect_end_date,
        ]);

        return self::response_json(Config::get('constants.kor.section.update.success'), 200);
    }

    /**
     * 학기 삭제
     */
    public function destroy(Request $request, Section $sect_id): JsonResponse
    {
        // <<-- Request 요청 관리자 권한 검사.
        $is_admin = self::is_admin($request);

        if (is_object($is_admin)) {
            return $is_admin;
        }
        // -->>

        // 학기 시작 날짜 검사.
        $sect_start_date = strtotime($sect_id['sect_start_date']);
        $now_date = strtotime('Now');

        if ($sect_start_date < $now_date) {
            return self::response_json_error(Config::get('constants.kor.section.destroy.over_date'));
        }

        try {
            $sect_id->delete();

            return self::response_json(Config::get('constants.kor.section.destroy.success'), 200);
        } catch (Exception) {
            return self::response_json(Config::get('constants.kor.section.destroy.failure'), 200);
        }
    }

    /***
     * 해당 학기의 가장 마지막 스케줄 날짜 리턴
     */
    public function last_schedule_date_by_sect(Request $request, Section $sect_id): JsonResponse
    {
        // <<-- Request 요청 관리자 권한 검사.
        $is_admin = self::is_admin($request);

        if (is_object($is_admin)) {
            return $is_admin;
        }
        // -->>

        $last_schedule = Schedule::where('sch_sect', $sect_id['sect_id'])
            ->orderByDesc('sch_start_date')
            ->get()->first();

        $last_schedule_date = date('Y-m-d', strtotime($last_schedule['sch_start_date'] ?? ''));

        return response()->json([
            'message' => Config::get('constants.kor.section.index_date.success'),
            'data' => $last_schedule_date,
        ]);
    }

    public function validate_request_section(
        int $sect_id,
        string $sect_end_date
    ): bool {
        return empty(Section::where('sect_id', $sect_id)
            ->where('sect_end_date', $sect_end_date)
            ->where('sect_end_date', '>=', now())
            ->where('sect_start_date', '<=', now())
            ->first());
    }
}
