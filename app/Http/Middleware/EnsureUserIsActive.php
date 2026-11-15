<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Roda em toda requisição. Se o usuário logado foi inativado
 * (mesmo com o sistema já aberto ou com "Lembrar-me"),
 * ele é deslogado na hora e volta para o login.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->ativo) {
            Auth::guard('web')->logout();

            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors([
                'email' => 'Seu usuário foi inativado. Procure o administrador do torneio.',
            ]);
        }

        return $next($request);
    }
}
