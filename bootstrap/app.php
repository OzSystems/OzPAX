<?php

use App\Http\Middleware\EnsureOzSystemsSession;
use App\Http\Middleware\SilentSignIn;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Signing in is through OzSystems, as on OzServer and OzBays: anyone already signed in there is
        // signed in here without being asked (SilentSignIn), and is signed out here when OzSystems ends
        // their session (EnsureOzSystemsSession).
        $middleware->web(append: [
            EnsureOzSystemsSession::class,
            SilentSignIn::class,
        ]);
        $middleware->redirectGuestsTo(fn () => route('auth.sso.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
