<?php

use App\Exceptions\ApiErrorCode;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->throttleApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A stable `code` on every JSON 4xx (#72), next to `message` and
        // `errors`, which stay as they were. A code already set (e.g. by
        // BookingRuleViolation) is kept.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request): Response {
            $status = $response->getStatusCode();

            if (! $response instanceof JsonResponse || $status < 400 || $status >= 500) {
                return $response;
            }

            $data = $response->getData(true);

            if (is_array($data) && ! isset($data['code'])) {
                $response->setData([...$data, 'code' => ApiErrorCode::for($e, $status)]);
            }

            return $response;
        });
    })->create();
