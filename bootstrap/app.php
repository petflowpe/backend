<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'permission' => \App\Http\Middleware\RequirePermission::class,
        ]);

        // Asegurar que el alcance de empresa (CompanyScope / X-Company-Id) se resuelva
        // SIEMPRE antes de SubstituteBindings (route-model binding).
        $middleware->prependToPriorityList(
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\EnsureUserCompanyScope::class
        );

        // API sin sesión web: no redirigir a route('login') (no existe en esta app)
        $middleware->redirectGuestsTo(function (Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return null;
            }

            return '/';
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
        });
    })
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('sunat:poll-tickets')
            ->everyFiveMinutes()
            ->withoutOverlapping(10);

        $schedule->command('backup:private-data')
            ->dailyAt('02:30')
            ->withoutOverlapping(60);

        $schedule->command('backup:database')
            ->dailyAt('02:45')
            ->withoutOverlapping(120);
    })
    ->create();
