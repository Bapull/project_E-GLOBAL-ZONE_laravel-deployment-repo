<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AddCorsHeaders
{
    /**
     * Laravel 6 의 bootstrap/app.php 가 모든 응답에 붙이던 CORS 헤더.
     */
    private const array CORS_HEADERS = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => '*',
        'Access-Control-Allow-Headers' => '*',
        'Access-Control-Expose-Headers' => 'content-disposition',
    ];

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        return self::addHeaders($next($request));
    }

    /**
     * 예외로 렌더링된 응답은 전역 미들웨어를 거치지 않으므로 bootstrap/app.php 의 respond 에서도 호출한다.
     */
    public static function addHeaders(Response $response): Response
    {
        foreach (self::CORS_HEADERS as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }
}
