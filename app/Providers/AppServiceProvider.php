<?php

namespace App\Providers;

use App\Support\Impressora\Impressora;
use App\Support\Impressora\ImpressoraEscpos;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Impressora térmica dos comprovantes (nos testes é trocada por uma falsa)
        $this->app->bind(Impressora::class, ImpressoraEscpos::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        // Senha de administrador/operador: mínimo de 8 caracteres (local e na internet)
        Password::defaults(fn (): Password => Password::min(8));
    }
}
