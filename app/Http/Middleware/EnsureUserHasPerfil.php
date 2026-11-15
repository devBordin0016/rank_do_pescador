<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restringe rotas por perfil.
 *
 * Uso nas rotas:
 *   ->middleware('perfil:admin')            só administrador
 *   ->middleware('perfil:admin,operador')   os dois
 */
class EnsureUserHasPerfil
{
    public function handle(Request $request, Closure $next, string ...$perfis): Response
    {
        $user = $request->user();

        if (! $user || ! in_array($user->perfil->value, $perfis, true)) {
            abort(403, 'Você não tem permissão para acessar esta tela.');
        }

        return $next($request);
    }
}
