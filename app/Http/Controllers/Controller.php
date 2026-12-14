<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;

class Controller extends BaseController
{
    use AuthorizesRequests, ValidatesRequests;

    public static function response_json(
        string $message,
        int $http_response_code = 202,
        ?object $data = null
    ): JsonResponse {
        $is_no_data = ! (bool) $data;

        if ($is_no_data) {
            return response()->json([
                'message' => $message,
            ], $http_response_code);
        }

        return response()->json([
            'message' => $message,
            'data' => $data,
        ], $http_response_code);
    }

    /**
     * 페이지네이션 결과를 응답 데이터로 변환한다. 라라벨 6 응답과 동일하도록 links 키는 제외한다.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function paginator_to_response_data(
        LengthAwarePaginator $paginator,
        array $overrides = []
    ): object {
        return (object) array_merge(
            Arr::except($paginator->toArray(), ['links']),
            $overrides
        );
    }

    public static function response_json_error(
        string $message
    ): JsonResponse {
        return self::response_json($message);
    }

    public static function request_validator(
        Request $request,
        array $rules,
        string $error_msg
    ) {
        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json([
                'message' => $error_msg,
                'error' => $validator->errors(),
            ], 422);
        }

        return true;
    }

    public static function is_admin(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'guard' => 'required|string|in:admin',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => Config::get('constants.kor.access.admin'),
            ], 422);
        }

        return true;
    }

    public static function get_http_accept_language(Request $request): string
    {
        $language_arr = ['kor', 'eng', 'jp'];

        $language = 'kor';

        if (! empty($request->server('HTTP_ACCEPT_LANGUAGE')) && in_array($request->server('HTTP_ACCEPT_LANGUAGE'), $language_arr)) {
            $language = $request->server('HTTP_ACCEPT_LANGUAGE');
        }

        return $language;
    }

    public static function custom_msg($language, $config_msg)
    {
        return Config::get("constants.{$language}.{$config_msg}");
    }
}
