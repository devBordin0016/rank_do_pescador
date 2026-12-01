<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->configureViews();
        $this->configureAuthentication();
        $this->configureRateLimiting();
    }

    /**
     * Só a tela de login. Não existe "Esqueceu a senha?":
     * quem esquecer pede ao administrador para trocar.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn () => view('pages::auth.login'));
    }

    /**
     * Login com e-mail + senha (só administrador e operador; pescador não tem login).
     * Bloqueia usuário inativo. A mensagem de "inativo" só aparece se a
     * senha estiver certa, para não revelar a terceiros quem existe.
     */
    private function configureAuthentication(): void
    {
        Fortify::authenticateUsing(function (Request $request) {
            $email = mb_strtolower(trim((string) $request->input(Fortify::username())));
            $user = User::where('email', $email)->first();

            if (! $user || ! Hash::check((string) $request->input('password'), $user->password)) {
                return null; // => "E-mail ou senha incorretos."
            }

            if (! $user->ativo) {
                throw ValidationException::withMessages([
                    Fortify::username() => 'Este usuário está inativo. Procure o administrador do torneio.',
                ]);
            }

            return $user;
        });
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });
    }
}
