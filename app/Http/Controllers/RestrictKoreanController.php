<?php

namespace App\Http\Controllers;

use App\Models\Restricted_student_korean;
use App\Models\Section;
use App\Models\Student_korean;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;

class RestrictKoreanController extends Controller
{
    private Restricted_student_korean $restrict;

    public function __construct()
    {
        $this->restrict = new Restricted_student_korean;
    }

    // 한국인학생 이용제한 사유 조회
    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'std_kor_id' => 'required|integer|min:1000000|max:9999999',
            'guard' => 'required|string|in:admin',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors(),
            ], 422);
        }

        $restricted_kor_data = $this->restrict->get_korean_restricted_info($request['std_kor_id']);

        if (empty($restricted_kor_data)) {
            return response()->json([
                'message' => Config::get('constants.kor.restrict.index.failure'),
            ], 202);
        }

        return response()->json([
            'message' => $restricted_kor_data['std_kor_name'].Config::get('constants.kor.restrict.index.success'),
            'data' => $restricted_kor_data,
        ]);
    }

    // 한국인학생 이용제한 등록
    public function register(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'std_kor_id' => 'required|integer|min:1000000|max:9999999',
            'restrict_reason' => 'required|string|max:300',
            'restrict_period' => 'required|integer|min:1|max:999',
            'guard' => 'required|string|in:admin',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors(),
            ], 422);
        }

        // 해당 학생 이용 제한 등록 여부 검사.
        $student = Student_korean::find($request['std_kor_id']);

        if ($student['std_kor_state_of_restriction'] === 1) {
            return response()->json([
                'message' => Config::get('constants.kor.restrict.store.failure'),
            ], 202);
        }

        // 학기 전체 이용 제한
        if ((int) $request['restrict_period'] === 999) {
            // 현재 학기 정보 조회
            $sect_data = Section::whereDate('sect_end_date', '>=', date('Y-m-d'))
                ->get()
                ->first();

            if (empty($sect_data)) {
                return response()->json([
                    'message' => Config::get('constants.kor.restrict.store.section_err'),
                ], 422);
            }
            $this->restrict->set_korean_restrict($request['std_kor_id'], $request['restrict_reason'], $sect_data['sect_end_date']);
        }
        // 현재 날짜 기준 +N day 이용 제한
        else {
            $restrict_period = (int) $request['restrict_period'];
            $restrict_end_date = date('Y-m-d', strtotime("+$restrict_period days"));

            $this->restrict->set_korean_restrict($request['std_kor_id'], $request['restrict_reason'], $restrict_end_date);
        }

        // 한국인 학생 이용 제한 상태 변경.
        $student->update([
            'std_kor_state_of_restriction' => 1,
        ]);

        $restricted_kor_data = $this->restrict->get_korean_restricted_info($request['std_kor_id']);

        return response()->json([
            'message' => $restricted_kor_data['std_kor_name'].Config::get('constants.kor.restrict.store.success'),
            'restrict_date' => $restricted_kor_data['restrict_start_date'].' ~ '.$restricted_kor_data['restrict_end_date'],
            'restrict_reason' => $restricted_kor_data['restrict_reason'],
        ], 201);
    }

    // 한국인 학생 이용제한 해제
    public function update(
        Request $request,
        Restricted_student_korean $restrict_id
    ): JsonResponse {
        // <<-- Request 요청 관리자 권한 검사.
        $is_admin = self::is_admin($request);

        if (is_object($is_admin)) {
            return $is_admin;
        }
        // -->>

        $std_kor_id = $restrict_id['restrict_std_kor'];
        $student = Student_korean::find($std_kor_id);

        if ($student['std_kor_state_of_restriction'] === 0) {
            return response()->json([
                'message' => Config::get('constants.kor.restrict.index.failure'),
            ], 202);
        }

        $student->update([
            'std_kor_state_of_restriction' => 0,
        ]);

        $restrict_id->update([
            'restrict_end_date' => now(),
        ]);

        return response()->json([
            'message' => $student['std_kor_name'].Config::get('constants.kor.restrict.update.success'),
        ]);
    }
}
