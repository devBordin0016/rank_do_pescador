<?php

namespace Tests\Fakes;

use App\Support\Impressora\Impressora;

/**
 * Impressora dos testes: só guarda o que mandaram imprimir.
 */
class ImpressoraFalsa implements Impressora
{
    /** @var array<int, array<string, mixed>> */
    public array $impressos = [];

    public function imprimir(array $dados): void
    {
        $this->impressos[] = $dados;
    }
}
