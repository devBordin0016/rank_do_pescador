<?php

use App\Models\Torneio;
use App\Models\TorneioRaia;
use App\Support\DistribuicaoRaias;

it('draws one lane per team in each stage, without two teams in the same lane', function () {
    $torneio = Torneio::factory()->emEquipes(2)->create(['qtd_raias' => 40, 'qtd_tempos' => 4]);
    criarEquipesNoTorneio($torneio, 20);

    (new DistribuicaoRaias($torneio))->sortearTodos();

    $raias = TorneioRaia::where('torneio_id', $torneio->id)->get();
    expect($raias)->toHaveCount(80)
        ->and($raias->whereNotNull('inscricao_id'))->toBeEmpty()
        ->and($raias->groupBy('tempo')->map->pluck('raia')->map->duplicates()->flatten())->toBeEmpty()
        ->and($raias->pluck('raia')->max())->toBeLessThanOrEqual(40);
});

it('puts every member of the team in the same lane', function () {
    $torneio = Torneio::factory()->emEquipes(3)->create();
    [$equipe] = criarEquipesNoTorneio($torneio, 1);
    $distribuicao = new DistribuicaoRaias($torneio);
    $distribuicao->definir($equipe->id, 1, 7);

    $raiasDosIntegrantes = $equipe->integrantes->map(fn ($ins) => $distribuicao->raiaDoPescador($ins, 1));

    expect($raiasDosIntegrantes->all())->toBe([7, 7, 7]);
});

it('swaps the lanes when a team is moved to a lane taken by another team', function () {
    $torneio = Torneio::factory()->emEquipes(2)->create();
    [$equipeA, $equipeB] = criarEquipesNoTorneio($torneio, 2);
    $distribuicao = new DistribuicaoRaias($torneio);
    $distribuicao->definir($equipeA->id, 1, 3);
    $distribuicao->definir($equipeB->id, 1, 9);

    $resultado = $distribuicao->definir($equipeA->id, 1, 9);

    expect($resultado)->toBe(['ocupante' => $equipeB->id, 'trocou' => true])
        ->and($distribuicao->grade())->toEqual([
            $equipeA->id => [1 => 9],
            $equipeB->id => [1 => 3],
        ]);
});

it('copies the first stage lanes of each team to every other stage', function () {
    $torneio = Torneio::factory()->emEquipes(2)->create(['qtd_tempos' => 3]);
    [$equipe] = criarEquipesNoTorneio($torneio, 1);
    $distribuicao = new DistribuicaoRaias($torneio);
    $distribuicao->definir($equipe->id, 1, 5);

    $distribuicao->repetirEtapa1();

    expect($distribuicao->grade())->toBe([$equipe->id => [1 => 5, 2 => 5, 3 => 5]])
        ->and($distribuicao->pendentes())->toBe(0);
});

it('counts one pending cell per team and stage', function () {
    $torneio = Torneio::factory()->emEquipes(2)->create(['qtd_tempos' => 4]);
    criarEquipesNoTorneio($torneio, 3);

    expect((new DistribuicaoRaias($torneio))->pendentes())->toBe(12);
});

it('fits one team per lane, so a team torneio holds lanes times team size', function () {
    $individual = Torneio::factory()->make(['qtd_raias' => 40]);
    $equipes = Torneio::factory()->emEquipes(6)->make(['qtd_raias' => 40]);

    expect($individual->vagas())->toBe(40)
        ->and($equipes->vagas())->toBe(240);
});
