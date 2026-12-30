<?php

use App\Exceptions\ImpressoraIndisponivel;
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
        'grupo' => 'dupla',
        'ranking' => ['posicao' => 3, 'de' => 20, 'acima' => 'Equipe 17', 'acima_peso_g' => 14525, 'falta_g' => 1535],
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
        ->and($bytes)->toContain('Total acumulado: 8,915 kg')
        ->and($bytes)->not->toContain('peixes')
        ->and($bytes)->toContain('Total acumulado da dupla: 12,990 kg')
        ->and($bytes)->toContain('Acima: Equipe 17 (14,525 kg)')
        ->and($bytes)->toContain('Falta para alcan'.iconv('UTF-8', 'CP1252', 'ç').'ar: 1,535 kg')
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

it('turns off the chinese mode and prints every accent in the same CP1252 table (the one this printer reads)', function () {
    $bytes = (new ImpressoraEscpos)->montar(dadosDePesagem(['peixe' => 'Tilápia', 'pescador' => 'João']));

    expect($bytes)->toContain("\x1c\x2e\x1bt\x10")
        ->and(substr_count($bytes, "\x1bt"))->toBe(1)
        ->and($bytes)->toContain('Esp'.iconv('UTF-8', 'CP1252', 'écie: Tilápia'))
        ->and($bytes)->toContain('Pescador: Jo'.iconv('UTF-8', 'CP1252', 'ão'))
        ->and($bytes)->toContain('VIA ORGANIZA'.iconv('UTF-8', 'CP1252', 'ÇÃ').'O');
});

it('uses the character table chosen in the settings', function () {
    config(['impressora.tabela' => 'cp850']);

    $bytes = (new ImpressoraEscpos)->montar(dadosDePesagem(['peixe' => 'Tilápia']));

    expect($bytes)->toContain("\x1bt\x02")
        ->and($bytes)->toContain(iconv('UTF-8', 'CP850', 'Espécie: Tilápia'));
});

it('prints the accent sample in every table on the test page', function () {
    $bytes = (new ImpressoraEscpos)->montar(['tipo' => 'teste', 'data_hora' => '29/12/2026 10:00:00']);

    foreach (ImpressoraEscpos::TABELAS as $nome => [$numero, $codificacao]) {
        expect($bytes)->toContain("\x1bt".chr($numero).str_pad($nome, 7).iconv('UTF-8', $codificacao.'//TRANSLIT', ImpressoraEscpos::AMOSTRA_ACENTOS));
    }
});

it('never sends to the real printer while the automated tests are running', function () {
    expect(fn () => (new ImpressoraEscpos)->imprimir(dadosDePesagem()))
        ->toThrow(ImpressoraIndisponivel::class, 'bloqueada durante os testes');
});

it('prints the ranking position, and only "leader" when nobody is above', function () {
    $terceiro = (new ImpressoraEscpos)->montar(dadosDePesagem());
    $lider = (new ImpressoraEscpos)->montar(dadosDePesagem(['ranking' => ['posicao' => 1, 'de' => 20, 'acima' => null, 'acima_peso_g' => null, 'falta_g' => null]]));

    expect($terceiro)->toContain('Posi'.iconv('UTF-8', 'CP1252', 'ção da dupla: 3º de 20'))
        ->and($lider)->toContain('Posi'.iconv('UTF-8', 'CP1252', 'ção da dupla: 1º de 20 - LÍDER'))
        ->and($lider)->not->toContain('Acima:')
        ->and($lider)->not->toContain('Falta para');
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
