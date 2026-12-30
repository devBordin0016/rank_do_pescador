<?php

namespace Tests;

use App\Support\Impressora\Impressora;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use Tests\Fakes\ImpressoraFalsa;

abstract class TestCase extends BaseTestCase
{
    /**
     * Nenhum teste fala com a impressora térmica de verdade: a fila roda na hora
     * (sync) nos testes e cada pesagem de teste sairia no papel.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(Impressora::class, new ImpressoraFalsa);
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
