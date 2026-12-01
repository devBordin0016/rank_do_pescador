<?php

use App\Http\Middleware\EnsureUserHasPerfil;
use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Derruba usuário inativo em qualquer tela
        $middleware->web(append: [
            EnsureUserIsActive::class,
        ]);

        // O túnel do Cloudflare (cloudflared) roda no próprio notebook e repassa
        // o acesso externo em https: confiar só nele para gerar links https e o IP real
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);

        // Permite usar ->middleware('perfil:admin') nas rotas
        $middleware->alias([
            'perfil' => EnsureUserHasPerfil::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
