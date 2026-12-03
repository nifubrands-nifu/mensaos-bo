<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'site.token' => \App\Http\Middleware\AuthenticateSite::class,
            'user.token' => \App\Http\Middleware\UserTokenAuth::class,
            'member.token' => \App\Http\Middleware\MemberTokenAuth::class,
            'perm' => \App\Http\Middleware\RequirePermission::class,
            'licensed' => \App\Http\Middleware\LicensedModule::class,
        ]);
        $middleware->append(\App\Http\Middleware\CorrelationId::class);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\SupportWindow::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\LicensedModule::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\EnforceMfaEnrolment::class);
        $middleware->redirectGuestsTo('/login');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The sync API always answers JSON: { ok: false, code, error }.
        $exceptions->shouldRenderJsonWhen(fn (Request $r) => $r->is('api/*') || $r->expectsJson());
        $exceptions->render(function (Throwable $e, Request $r) {
            if (! $r->is('api/*')) {
                if ($e instanceof \App\Support\ApiError && ! $r->expectsJson()) {   // a deliberate refusal on a page: show it with its own status, not a 500
                    $st = $e->status >= 400 && $e->status < 600 ? $e->status : 422;

                    return response('<!doctype html><meta charset="utf-8"><title>'.$st.'</title><body style="font-family:sans-serif;padding:40px"><h1>'.$st.'</h1><p>'.e($e->getMessage()).'</p></body>', $st);
                }
                if ($e instanceof \App\Support\ApiError) {
                    return response()->json($e->body(), $e->status);
                }

                return null;
            }
            if ($e instanceof \App\Support\ApiError) {
                return response()->json($e->body(), $e->status);
            }
            if ($e instanceof ValidationException) {
                return response()->json(['ok' => false, 'code' => 'VALIDATION_FAILED', 'error' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
            }
            $status = $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface ? $e->getStatusCode() : 500;

            return response()->json(['ok' => false, 'code' => 'ERROR', 'error' => $status >= 500 ? 'Something went wrong.' : 'The request could not be completed.'], $status);
        });
    })->create();
