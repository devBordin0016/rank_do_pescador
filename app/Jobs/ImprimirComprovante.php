<?php

namespace App\Jobs;

use App\Exceptions\ImpressoraIndisponivel;
use App\Models\TorneioComprovante;
use App\Support\Impressora\Impressora;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Imprime um comprovante na impressora térmica, fora da requisição da pesagem.
 *
 * Para não sair comprovante duplicado, só tenta de novo quando a impressora não recebeu
 * nada (ImpressoraIndisponivel). Qualquer outro erro marca "erro" na hora e sobra o Reimprimir.
 */
class ImprimirComprovante implements ShouldQueue
{
    use Queueable;

    /** Tentativas quando a impressora não recebe o envio (vale mais que o --tries do worker) */
    public int $tries = 3;

    /** Segundos de espera antes de tentar de novo */
    public const ESPERA_SEGUNDOS = 10;

    public function __construct(public int $comprovanteId) {}

    public function handle(Impressora $impressora): void
    {
        $comprovante = TorneioComprovante::find($this->comprovanteId);

        if (! $comprovante || $comprovante->status === TorneioComprovante::IMPRESSO) {
            return;
        }

        $comprovante->increment('tentativas');

        try {
            $impressora->imprimir($comprovante->dados);
        } catch (ImpressoraIndisponivel $e) {
            if ($this->attempts() < $this->tries) {
                $comprovante->update(['erro' => 'Impressora não respondeu, tentando de novo. '.$e->getMessage()]);
                $this->release(self::ESPERA_SEGUNDOS);

                return;
            }

            $comprovante->marcarErro($e->getMessage());

            return;
        } catch (Throwable $e) {
            report($e);
            $comprovante->marcarErro($e->getMessage());

            return;
        }

        $comprovante->marcarImpresso();
    }

    /** O worker desistiu do job (ex.: estourou o tempo): não deixa o comprovante "pendente" para sempre */
    public function failed(?Throwable $e): void
    {
        TorneioComprovante::whereKey($this->comprovanteId)
            ->where('status', TorneioComprovante::PENDENTE)
            ->update(['status' => TorneioComprovante::ERRO, 'erro' => mb_substr('Falha na fila de impressão: '.($e?->getMessage() ?? ''), 0, 500)]);
    }
}
