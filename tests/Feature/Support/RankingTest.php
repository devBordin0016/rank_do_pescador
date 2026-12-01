<?php

use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioInscricao;
use App\Support\Ranking;
use Illuminate\Support\Arr;

use function Pest\Laravel\travelTo;

/**
 * O exemplo combinado com o organizador: 5 duplas.
 * Peso: A 38,4 · B 35,1 · C 31,0 · D 29,7 · E 27,2 kg.
 * Maiores peixes: Zé (A) 9,200 · João (C) 8,700 · Pedro (D) 8,100 · Ana (E) 7,500 kg.
 *
 * @return array<string, TorneioInscricao> o pescador do maior peixe de cada dupla
 */
function montarTorneioDoExemplo(Torneio $torneio): array
{
    $equipes = criarEquipesNoTorneio($torneio, 5);
    $totais = [38400, 35100, 31000, 29700, 27200];
    $maiores = [9200, 6000, 8700, 8100, 7500];
    $nomes = ['Zé', 'Bia', 'João', 'Pedro', 'Ana'];
    $quemPegou = [];

    foreach ($equipes as $i => $equipe) {
        [$principal, $parceiro] = $equipe->integrantes()->get()->all();
        $principal->pescador->update(['nome' => $nomes[$i]]);

        registrarPeixe($principal, $maiores[$i]);

        // O resto do peso da dupla em peixes pequenos (até 5 kg), pegos pelo parceiro
        for ($resto = $totais[$i] - $maiores[$i]; $resto > 0; $resto -= 5000) {
            registrarPeixe($parceiro, min(5000, $resto));
        }

        $quemPegou[$nomes[$i]] = $principal;
    }

    return $quemPegou;
}

it('gives the biggest fish prize to whoever caught it when the podium rule is off', function () {
    $torneio = Torneio::factory()->emAndamento()->emEquipes(2)->create();
    montarTorneioDoExemplo($torneio);
    $torneio->premios()->create(['categoria' => 'maior_peixe', 'colocacao' => 1, 'descricao' => 'R$ 500 + troféu']);

    $ranking = Ranking::calcular($torneio);

    expect($ranking['peso'][0]['nome'])->toBe('Equipe 1')
        ->and($ranking['maior_peixe_premiados'])->toHaveCount(1)
        ->and($ranking['maior_peixe_premiados'][0])->toMatchArray([
            'colocacao' => 1, 'pescador' => 'Zé', 'equipe' => 'Equipe 1', 'peso_g' => 9200, 'premio' => 'R$ 500 + troféu',
        ]);
});

it('skips the podium teams and gives the prize to the next biggest fish when the rule is on', function () {
    $torneio = Torneio::factory()->emAndamento()->emEquipes(2)->create(['maior_peixe_exclui_podio' => 3]);
    montarTorneioDoExemplo($torneio);
    $torneio->premios()->create(['categoria' => 'maior_peixe', 'colocacao' => 1, 'descricao' => 'R$ 500 + troféu']);
    $torneio->premios()->create(['categoria' => 'maior_peixe', 'colocacao' => 2, 'descricao' => 'Troféu']);

    $ranking = Ranking::calcular($torneio);

    expect(collect($ranking['maior_peixe_premiados'])->map(fn (array $p) => Arr::only($p, ['colocacao', 'pescador', 'peso_g', 'premio']))->all())->toBe([
        ['colocacao' => 1, 'premio' => 'R$ 500 + troféu', 'pescador' => 'Pedro', 'peso_g' => 8100],
        ['colocacao' => 2, 'premio' => 'Troféu', 'pescador' => 'Ana', 'peso_g' => 7500],
    ])
        ->and($ranking['maior_peixe'][0]['pescador'])->toBe('Zé');
});

it('gives each fisher at most one biggest fish placement', function () {
    $torneio = Torneio::factory()->emAndamento()->create();
    $primeiro = TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => Pescador::factory()->create(['nome' => 'Carlos'])->id]);
    $segundo = TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => Pescador::factory()->create(['nome' => 'Davi'])->id]);
    registrarPeixe($primeiro, 9000);
    registrarPeixe($primeiro, 8000);
    registrarPeixe($segundo, 7000);
    $torneio->premios()->create(['categoria' => 'maior_peixe', 'colocacao' => 1, 'descricao' => 'R$ 500']);
    $torneio->premios()->create(['categoria' => 'maior_peixe', 'colocacao' => 2, 'descricao' => 'R$ 200']);

    $premiados = Ranking::calcular($torneio)['maior_peixe_premiados'];

    expect(collect($premiados)->map(fn (array $p) => Arr::only($p, ['pescador', 'peso_g']))->all())->toBe([
        ['pescador' => 'Carlos', 'peso_g' => 9000],
        ['pescador' => 'Davi', 'peso_g' => 7000],
    ]);
});

it('shows the ranking as it was at the end of a stage, counting only the fish up to that stage', function () {
    $torneio = Torneio::factory()->emAndamento()->create();
    $ana = TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => Pescador::factory()->create(['nome' => 'Ana'])->id]);
    $beto = TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => Pescador::factory()->create(['nome' => 'Beto'])->id]);
    registrarPeixe($ana, 5000, etapa: 1);
    registrarPeixe($beto, 3000, etapa: 1);
    registrarPeixe($beto, 4000, etapa: 2);

    $ateEtapa1 = Ranking::calcular($torneio, ateEtapa: 1);
    $agora = Ranking::calcular($torneio);

    expect(collect($ateEtapa1['peso'])->map(fn (array $l) => [$l['nome'], $l['peso_g']])->all())
        ->toBe([['Ana', 5000], ['Beto', 3000]])
        ->and(collect($agora['peso'])->map(fn (array $l) => [$l['nome'], $l['peso_g']])->all())
        ->toBe([['Beto', 7000], ['Ana', 5000]]);
});

it('keeps in the stage ranking a fisher who withdrew only after that stage ended', function () {
    $torneio = Torneio::factory()->emAndamento()->create(['duracao_tempo_min' => 100]);
    $carla = TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => Pescador::factory()->create(['nome' => 'Carla'])->id]);
    travelTo('2026-12-19 08:00:00');
    $torneio->iniciarEtapa(1);
    registrarPeixe($carla, 4200, etapa: 1);
    travelTo('2026-12-19 10:30:00');
    $carla->desistir(null);

    $ateEtapa1 = Ranking::calcular($torneio, ateEtapa: 1);
    $agora = Ranking::calcular($torneio);

    expect(collect($ateEtapa1['peso'])->pluck('nome')->all())->toBe(['Carla'])
        ->and($agora['peso'])->toBeEmpty();
});

it('lists a team statement fish by fish with the running total and the subtotal of each stage', function () {
    $torneio = Torneio::factory()->emAndamento()->emEquipes(2)->create();
    [$equipe] = criarEquipesNoTorneio($torneio, 1);
    [$um, $dois] = $equipe->integrantes()->get()->all();
    $um->pescador->update(['nome' => 'Zé']);
    $dois->pescador->update(['nome' => 'Lia']);
    registrarPeixe($um, 2500, etapa: 1);
    registrarPeixe($dois, 1800, etapa: 1);
    registrarPeixe($um, 3100, etapa: 2);

    $completo = Ranking::extrato($torneio, 'e'.$equipe->id);
    $ateEtapa1 = Ranking::extrato($torneio, 'e'.$equipe->id, ateEtapa: 1);

    expect(collect($completo['peixes'])->map(fn (array $p) => [$p['pescador'], $p['peso_g'], $p['etapa'], $p['acumulado_g']])->all())
        ->toBe([['Zé', 2500, 1, 2500], ['Lia', 1800, 1, 4300], ['Zé', 3100, 2, 7400]])
        ->and($completo['por_etapa'])->toBe([1 => 4300, 2 => 3100])
        ->and($completo['total_g'])->toBe(7400)
        ->and($ateEtapa1['total_g'])->toBe(4300)
        ->and($ateEtapa1['qtd'])->toBe(2);
});

it('gives a weight tie to whoever weighed the fish first', function () {
    $torneio = Torneio::factory()->emAndamento()->create();
    $antes = TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => Pescador::factory()->create(['nome' => 'Primeiro'])->id]);
    $depois = TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => Pescador::factory()->create(['nome' => 'Segundo'])->id]);
    registrarPeixe($antes, 6500);
    registrarPeixe($depois, 6500);

    $premiados = Ranking::calcular($torneio)['maior_peixe_premiados'];

    expect($premiados[0]['pescador'])->toBe('Primeiro');
});
