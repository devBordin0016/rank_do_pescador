<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Models\Pescador;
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
        $this->configureActions();
        $this->configureViews();
        $this->configureAuthentication();
        $this->configureRateLimiting();
    }

    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
    }

    private function configureViews(): void
    {
        Fortify::loginView(fn () => view('pages::auth.login'));
        Fortify::resetPasswordView(fn () => view('pages::auth.reset-password'));
        Fortify::requestPasswordResetLinkView(fn () => view('pages::auth.forgot-password'));
    }

    /**
     * Login com "E-mail ou celular" + senha.
     *  - tem @  => procura pelo e-mail (admin, operador ou pescador com e-mail)
     *  - senão  => procura pelo celular do pescador (aceita com ou sem máscara)
     * Bloqueia usuário inativo. A mensagem de "inativo" só aparece se a
     * senha estiver certa, para não revelar a terceiros quem existe.
     */
    private function configureAuthentication(): void
    {
        Fortify::authenticateUsing(function (Request $request) {
            $login = trim((string) $request->input(Fortify::username()));

            $user = str_contains($login, '@')
                ? User::where('email', mb_strtolower($login))->first()
                : $this->buscarPorCelular($login);

            if (! $user || ! Hash::check((string) $request->input('password'), $user->password)) {
                return null; // => "E-mail, celular ou senha incorretos."
            }

            if (! $user->ativo) {
                throw ValidationException::withMessages([
                    Fortify::username() => 'Este usuário está inativo. Procure o administrador do torneio.',
                ]);
            }

            return $user;
        });
    }

    private function buscarPorCelular(string $login): ?User
    {
        $numeros = Pescador::limparCelular($login);

        // Aceita quem digitar com o 55 do Brasil na frente
        if (strlen($numeros) === 13 && str_starts_with($numeros, '55')) {
            $numeros = substr($numeros, 2);
        }

        if (strlen($numeros) < 10) {
            return null;
        }

        return Pescador::where('celular', $numeros)->first()?->user;
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });
    }
}
