<?php

namespace App\Providers;

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // 관리자 / 외국인 로그인은 /api 경로만 사용하므로 Passport 기본 라우트를 등록하지 않음
        Passport::ignoreRoutes();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Passport::personalAccessTokensExpireIn(now()->addDay());

        // 휴대폰 번호 확인
        Validator::extend('phone_number', function ($attribute, $value, $parameters, $validator) {
            $regular_expression = '/^\d{3}-\d{3,4}-\d{4}$/i';

            return preg_match($regular_expression, $value);
        });

        // G-suite 계정 확인
        Validator::extend('g_suite_mail', function ($attribute, $value, $parameters, $validator) {
            if (! is_string($value) || ! str_contains($value, '@')) {
                return false;
            }

            $parse_email = explode('@', $value)[1];

            return $parse_email === 'g.yju.ac.kr';
        });

        // 카카오톡 아이디 확인
        Validator::extend('kakao_id', function ($attribute, $value, $parameters, $validator) {
            $regular_expression = '/^[A-Za-z0-9+]{4,15}$/';

            return preg_match($regular_expression, $value);
        });
    }
}
