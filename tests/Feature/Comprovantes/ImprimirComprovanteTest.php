<?php

use App\Exceptions\ImpressoraIndisponivel;
use App\Jobs\ImprimirComprovante;
use App\Models\TorneioComprovante;
use App\Support\Impressora\Impressora;

/** Impressora falsa: guarda o que mandaram imprimir ou falha do jeito pedido */
function impressoraFalsa(?Throwable $falha = null): Impressora
{
    $impressora = new class implements Impressora
    {
        public array $impressos = [];

        public ?Throwable $falha = null;

        public function imprimir(array $dados): void
        {
            if ($this->falha) {
                throw $this->falha;
            }
            $this->impressos[] = $dados;
        }
    };
    $impressora->falha = $falha;

    return $impressora;
}

function comprovantePendente(): TorneioComprovante
{
    return TorneioComprovante::create(['tipo' => TorneioComprovante::TESTE, 'dados' => ['tipo' => 'teste', 'data_hora' => '29/12/2026 10:00:00']]);
}

it('marks the receipt as printed once the printer takes it', function () {
    $comprovante = comprovantePendente();
    $impressora = impressoraFalsa();

    (new ImprimirComprovante($comprovante->id))->withFakeQueueInteractions()->handle($impressora);

    expect($impressora->impressos)->toHaveCount(1)
        ->and($comprovante->fresh()->status)->toBe(TorneioComprovante::IMPRESSO)
        ->and($comprovante->fresh()->impresso_em)->not->toBeNull();
});

it('tries again later only when the printer could not be reached', function () {
    $comprovante = comprovantePendente();

    $job = (new ImprimirComprovante($comprovante->id))->withFakeQueueInteractions();
    $job->handle(impressoraFalsa(new ImpressoraIndisponivel('compartilhamento fora do ar')));

    $job->assertReleased(ImprimirComprovante::ESPERA_SEGUNDOS);
    expect($comprovante->fresh()->status)->toBe(TorneioComprovante::PENDENTE);
});

it('gives up after the last attempt when the printer stays unreachable', function () {
    $comprovante = comprovantePendente();

    $job = (new ImprimirComprovante($comprovante->id))->withFakeQueueInteractions();
    $job->job->attempts = 3;
    $job->handle(impressoraFalsa(new ImpressoraIndisponivel('compartilhamento fora do ar')));

    $job->assertNotReleased();
    expect($comprovante->fresh()->status)->toBe(TorneioComprovante::ERRO)
        ->and($comprovante->fresh()->erro)->toContain('compartilhamento fora do ar');
});

it('does not retry other errors, to never print the same receipt twice', function () {
    $comprovante = comprovantePendente();

    $job = (new ImprimirComprovante($comprovante->id))->withFakeQueueInteractions();
    $job->handle(impressoraFalsa(new RuntimeException('falha no meio da impressão')));

    $job->assertNotReleased();
    expect($comprovante->fresh()->status)->toBe(TorneioComprovante::ERRO);
});

it('does not print again a receipt that was already printed', function () {
    $comprovante = comprovantePendente();
    $comprovante->marcarImpresso();
    $impressora = impressoraFalsa();

    (new ImprimirComprovante($comprovante->id))->withFakeQueueInteractions()->handle($impressora);

    expect($impressora->impressos)->toBe([]);
});
