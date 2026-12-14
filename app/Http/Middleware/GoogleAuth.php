<?php

namespace App\Http\Middleware;

use App\Models\Student_korean;
use Closure;
use Exception;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;

class GoogleAuth
{
    private const string _AUTH_FAILURE = '유효시간이 만료되거나, 다른 기기에서 로그인하여 로그아웃 되었습니다.';

    private const string _AUTH_NO_PERMISSION = '관리자 승인 후 서비스 이용이 가능합니다.';

    private const string _ACCESS_FAILURE = '회원 가입 후 이용 가능합니다.';

    private const string _ACCESS_ERROR = '잘못된 접근입니다.';

    private const string _STD_KOR_RGS_MAIL_FAILURE = 'G - Suite 계정만 접속 가능합니다.';

    /**
     * Handle an incoming request.
     *
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $header_token = $request->header('Authorization');

        if (empty($header_token)) {
            // 헤더에 토큰이 없는 경우
            return response()->json([
                'message' => self::_ACCESS_ERROR,
            ], 401);
        }

        try {
            $std_kor_user = Socialite::driver('google')->userFromToken((string) $header_token);
            $check_email = explode('@', $std_kor_user['email'])[1];
            $is_not_g_suite_mail = strcmp($check_email, 'g.yju.ac.kr');

            // E_Global_Zone 회원 확인
            $std_kor_info = Student_korean::where('std_kor_mail', '=', $std_kor_user['email'])->get()->first();
            // 지슈트 메일이 아닌 경우
            if ($is_not_g_suite_mail) {
                return response()->json([
                    'message' => self::_STD_KOR_RGS_MAIL_FAILURE,
                ], 422);
            } // 회원가입을 하지 않은 경우
            elseif (empty($std_kor_info)) {
                return response()->json([
                    'message' => self::_ACCESS_FAILURE,
                ], 422);
            } // 관리자 승인을 받지 않은 경우
            elseif (! $std_kor_info['std_kor_state_of_permission']) {
                return response()->json([
                    'message' => self::_AUTH_NO_PERMISSION,
                ], 422);
            }

            $request['std_kor_info'] = $std_kor_info;
        } catch (Exception) {
            // 토큰이 만료 된 경우
            return response()->json([
                'message' => self::_AUTH_FAILURE,
            ], 401);
        }

        return $next($request);
    }
}
