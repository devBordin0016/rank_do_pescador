<?php

namespace App\Support\Impressora;

use App\Exceptions\ImpressoraIndisponivel;

/**
 * Impressora dos comprovantes. Nos testes é trocada por uma falsa.
 */
interface Impressora
{
    /**
     * Imprime as duas vias de um comprovante (organização e pescador).
     *
     * @param  array<string, mixed>  $dados  conteúdo montado por App\Support\Comprovantes
     *
     * @throws ImpressoraIndisponivel quando não deu para entregar à impressora (nada foi impresso)
     */
    public function imprimir(array $dados): void;
}
