<?php

use App\Http\Middleware\AddCorsHeaders;
use App\Http\Middleware\AuthenticateMulti;
use App\Http\Middleware\GoogleAuth;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Laravel 6 와 동일하게 HandleCors 대신 AddCorsHeaders 로 CORS 헤더를 응답한다.
        $middleware->remove(HandleCors::class);
        $middleware->prepend(AddCorsHeaders::class);

        $middleware->alias([
            'auth.multi' => AuthenticateMulti::class,
            'auth.korean' => GoogleAuth::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // 라우트 매칭 전에 발생한 예외(404, 405)는 전역 미들웨어를 거치지 않으므로 예외 응답에도 CORS 헤더를 붙인다.
        $exceptions->respond(fn (Response $response): Response => AddCorsHeaders::addHeaders($response));

        // 모델 바인딩 404 메시지를 Laravel 6 과 동일하게 App\ 네임스페이스로 응답한다.
        $exceptions->render(function (NotFoundHttpException $exception, Request $request): ?JsonResponse {
            if (! $request->expectsJson()) {
                return null;
            }

            if ($exception->getPrevious() instanceof ModelNotFoundException) {
                return response()->json([
                    'message' => str_replace('App\\Models\\', 'App\\', $exception->getMessage()),
                ], 404, [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            }

            // 라우트를 찾지 못한 404 는 Laravel 6 과 동일하게 빈 메시지로 응답한다.
            if ($request->route() === null) {
                return response()->json([
                    'message' => '',
                ], 404, [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            }

            return null;
        });

        // 405 메시지는 Laravel 6 의 문구와 동일하게 응답하고, Allow 헤더는 유지한다.
        $exceptions->render(function (MethodNotAllowedHttpException $exception, Request $request): ?JsonResponse {
            if (! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'message' => sprintf(
                    'The %s method is not supported for this route. Supported methods: %s.',
                    $request->method(),
                    $exception->getHeaders()['Allow']
                ),
            ], 405, $exception->getHeaders(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        });
    })->create();
