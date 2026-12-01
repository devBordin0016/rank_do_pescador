<?php

use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioInscricao;
use App\Models\TorneioInscricaoOcorrencia;
use App\Models\User;

it('records who marked the withdrawal and takes the fisher out of the active list', function () {
    $inscricao = TorneioInscricao::create([
        'torneio_id' => Torneio::factory()->emAndamento()->create()->id,
        'pescador_id' => Pescador::factory()->create()->id,
    ]);
    $operador = User::factory()->operador()->create();

    $mudou = $inscricao->desistir($operador->id);

    expect($mudou)->toBeTrue()
        ->and($inscricao->isAtivo())->toBeFalse()
        ->and($inscricao->desistiu_em)->not->toBeNull()
        ->and($inscricao->ocorrencias()->first()->only('acao', 'user_id'))
        ->toBe(['acao' => TorneioInscricaoOcorrencia::DESISTIU, 'user_id' => $operador->id]);
});

it('records who undid the withdrawal and brings the fisher back', function () {
    $inscricao = TorneioInscricao::create([
        'torneio_id' => Torneio::factory()->emAndamento()->create()->id,
        'pescador_id' => Pescador::factory()->create()->id,
    ]);
    $operador = User::factory()->operador()->create();
    $admin = User::factory()->admin()->create();
    $inscricao->desistir($operador->id);

    $mudou = $inscricao->desfazerDesistencia($admin->id);

    expect($mudou)->toBeTrue()
        ->and($inscricao->isAtivo())->toBeTrue()
        ->and($inscricao->desistiu_em)->toBeNull()
        ->and($inscricao->ocorrencias()->get()->map->only('acao', 'user_id')->all())->toBe([
            ['acao' => TorneioInscricaoOcorrencia::DESISTENCIA_DESFEITA, 'user_id' => $admin->id],
            ['acao' => TorneioInscricaoOcorrencia::DESISTIU, 'user_id' => $operador->id],
        ]);
});

it('does not record anything when undoing a fisher who did not withdraw', function () {
    $inscricao = TorneioInscricao::create([
        'torneio_id' => Torneio::factory()->emAndamento()->create()->id,
        'pescador_id' => Pescador::factory()->create()->id,
    ]);

    $mudou = $inscricao->desfazerDesistencia(null);

    expect($mudou)->toBeFalse()
        ->and($inscricao->ocorrencias()->count())->toBe(0);
});
