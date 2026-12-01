<?php

use App\Console\Commands\CriarEnsaio;
use App\Enums\StatusTorneio;
use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioCaptura;
use App\Models\TorneioInscricao;
use App\Models\TorneioRaia;

use function Pest\Laravel\artisan;

function ensaio(): Torneio
{
    return Torneio::where('nome', CriarEnsaio::NOME_TORNEIO)->sole();
}

it('builds a draft torneio with 20 complete pairs, every pair in a lane on every stage', function () {
    artisan('torneio:ensaio', ['--raias' => 30])->assertSuccessful();

    $torneio = ensaio();
    expect($torneio->status)->toBe(StatusTorneio::Rascunho)
        ->and($torneio->qtd_raias)->toBe(30)
        ->and($torneio->equipes()->count())->toBe(20)
        ->and($torneio->inscricoes()->count())->toBe(40)
        ->and($torneio->inscricoes()->whereNull('equipe_id')->count())->toBe(0)
        ->and(TorneioRaia::where('torneio_id', $torneio->id)->count())->toBe(20 * 4)
        ->and(TorneioRaia::where('torneio_id', $torneio->id)->max('raia'))->toBeLessThanOrEqual(30);
});

it('refuses fewer lanes than pairs', function () {
    artisan('torneio:ensaio', ['--raias' => 19])->assertFailed();

    expect(Torneio::count())->toBe(0);
});

it('simulates the middle of the day: stages 1 and 2 done and stage 3 running with fish weighed', function () {
    artisan('torneio:ensaio', ['--simular' => true])->assertSuccessful();

    $torneio = ensaio();
    expect($torneio->isEmAndamento())->toBeTrue()
        ->and($torneio->etapaRodando())->toBeTrue()
        ->and($torneio->tempo_atual)->toBe(3)
        ->and($torneio->link_publico_token)->not->toBeNull()
        ->and(TorneioCaptura::where('torneio_id', $torneio->id)->count())->toBe(120)
        ->and(TorneioCaptura::where('torneio_id', $torneio->id)->where('created_at', '>', now())->count())->toBe(0);
});

it('does not simulate while a real torneio is running', function () {
    Torneio::factory()->emAndamento()->create(['nome' => 'Torneio Real']);

    artisan('torneio:ensaio', ['--simular' => true])->assertFailed();

    expect(Torneio::count())->toBe(1);
});

it('creates the rehearsal again from scratch when asked to', function () {
    artisan('torneio:ensaio')->assertSuccessful();

    artisan('torneio:ensaio', ['--force' => true])->assertSuccessful();

    expect(Torneio::where('nome', CriarEnsaio::NOME_TORNEIO)->count())->toBe(1)
        ->and(Pescador::where('cidade', CriarEnsaio::CIDADE)->count())->toBe(40);
});

it('deletes only what the rehearsal created', function () {
    $real = Torneio::factory()->create(['nome' => 'Torneio Real']);
    $pescadorReal = Pescador::factory()->create();
    TorneioInscricao::create(['torneio_id' => $real->id, 'pescador_id' => $pescadorReal->id]);
    artisan('torneio:ensaio', ['--simular' => true])->assertSuccessful();

    artisan('torneio:ensaio', ['--apagar' => true])->assertSuccessful();

    expect(Torneio::pluck('nome')->all())->toBe(['Torneio Real'])
        ->and(Pescador::pluck('id')->all())->toBe([$pescadorReal->id])
        ->and(TorneioCaptura::count())->toBe(0);
});
