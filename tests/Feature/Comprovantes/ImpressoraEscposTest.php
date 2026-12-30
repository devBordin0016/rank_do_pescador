<?php

use App\Support\Impressora\ImpressoraEscpos;

/** Corte parcial com avanço de 3 linhas: GS V 66 3 */
const CORTE = "\x1dVB\x03";

function dadosDePesagem(array $extra = []): array
{
    return [
        'tipo' => 'pesagem',
        'torneio' => 'Super Torneio',
        'numero' => 233,
        'data_hora' => '19/12/2026 09:17:02',
        'etapa' => 1,
        'raia' => 7,
        'pescador' => 'Wado',
        'equipe' => 'Equipe 1',
        'peixe' => 'Tilapia',
        'peso_g' => 1775,
        'total_pescador_g' => 8915,
        'qtd_pescador' => 5,
        'total_equipe_g' => 12990,
        'operador' => 'Operador Ze',
        'link' => null,
        ...$extra,
    ];
}

it('prints the two copies, each one followed by a cut', function () {
    $bytes = (new ImpressoraEscpos)->montar(dadosDePesagem());

    expect(substr_count($bytes, CORTE))->toBe(2)
        ->and($bytes)->toContain('VIA PESCADOR')
        ->and($bytes)->toContain('1,775 kg')
        ->and($bytes)->toContain('Total da equipe: 12,990 kg')
        ->and(strpos($bytes, 'VIA PESCADOR'))->toBeGreaterThan(strpos($bytes, CORTE));
});

it('prints a "cut here" line instead of cutting when the printer has no cutter', function () {
    config(['impressora.guilhotina' => false]);

    $bytes = (new ImpressoraEscpos)->montar(dadosDePesagem());

    expect($bytes)->not->toContain(CORTE)
        ->and(substr_count($bytes, 'corte aqui'))->toBe(2);
});

it('adds the QR code only when there is a public link', function () {
    $qrCode = "\x1d(k";

    expect((new ImpressoraEscpos)->montar(dadosDePesagem()))->not->toContain($qrCode)
        ->and((new ImpressoraEscpos)->montar(dadosDePesagem(['link' => 'https://abc.trycloudflare.com/ao-vivo/x'])))->toContain($qrCode);
});

it('prints the correction and cancellation details', function () {
    $correcao = (new ImpressoraEscpos)->montar(dadosDePesagem([
        'tipo' => 'correcao',
        'antes' => ['peixe' => 'Tilapia', 'peso_g' => 1775],
        'depois' => ['peixe' => 'Carpa', 'peso_g' => 1575],
        'motivo' => 'Digitado errado',
    ]));
    $cancelamento = (new ImpressoraEscpos)->montar(dadosDePesagem(['tipo' => 'cancelamento', 'motivo' => 'Duplicada']));

    expect($correcao)->toContain('Antes:  Tilapia 1,775 kg')
        ->and($correcao)->toContain('Depois: Carpa 1,575 kg')
        ->and($correcao)->toContain('Motivo: Digitado errado')
        ->and($cancelamento)->toContain('CANCELADA')
        ->and($cancelamento)->toContain('Peso cancelado: 1,775 kg');
});
