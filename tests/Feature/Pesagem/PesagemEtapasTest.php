<?php

use App\Enums\StatusTorneio;
use App\Models\Peixe;
use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioCaptura;
use App\Models\TorneioInscricao;
use App\Models\User;
use App\Support\DistribuicaoRaias;
use App\Support\Ranking;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

it('lets the operator start the first stage from the weighing screen', function () {
    $torneio = Torneio::factory()->emAndamento()->create(['duracao_tempo_min' => 100]);
    travelTo('2026-12-19 08:20:00');
    actingAs(User::factory()->operador()->create());

    Livewire::test('pages::pesagem.index')
        ->call('iniciarEtapa', 1)
        ->assertSee('Etapa 1 de 4');

    expect($torneio->fresh()->tempo_atual)->toBe(1)
        ->and($torneio->fresh()->fimEtapaAtual()->format('H:i'))->toBe('10:00');
});

it('forbids the operator from extending the stage', function () {
    $torneio = Torneio::factory()->emAndamento()->create(['duracao_tempo_min' => 100]);
    travelTo('2026-12-19 08:00:00');
    $torneio->iniciarEtapa(1);
    actingAs(User::factory()->operador()->create());

    Livewire::test('pages::pesagem.index')
        ->call('prorrogarEtapa', 5)
        ->assertForbidden();

    expect($torneio->fresh()->fimEtapaAtual()->format('H:i'))->toBe('09:40');
});

it('lets the admin correct the start time of the stage', function () {
    $torneio = Torneio::factory()->emAndamento()->create(['duracao_tempo_min' => 100]);
    travelTo('2026-12-19 08:23:00');
    $torneio->iniciarEtapa(1);
    actingAs(User::factory()->admin()->create());

    Livewire::test('pages::pesagem.index')
        ->set('ajusteInicio', '08:20')
        ->set('ajusteTermino', '10:00')
        ->call('salvarAjuste')
        ->assertHasNoErrors();

    expect($torneio->fresh()->etapaAtual()->iniciada_em->format('H:i'))->toBe('08:20');
});

it('asks which team member caught the fish when the lane belongs to a team, and records it for that member', function () {
    $torneio = Torneio::factory()->emAndamento()->emEquipes(2)->create();
    [$equipe] = criarEquipesNoTorneio($torneio, 1);
    (new DistribuicaoRaias($torneio))->definir($equipe->id, 1, 7);
    $torneio->iniciarEtapa(1);
    $quemPegou = $equipe->integrantes()->first();
    $peixe = Peixe::create(['nome' => 'Tambaqui', 'ativo' => true]);
    actingAs(User::factory()->operador()->create());

    Livewire::test('pages::pesagem.index')
        ->set('busca', '7')
        ->assertSet('equipeRaiaId', $equipe->id)
        ->assertSet('inscricaoId', null)
        ->call('selecionar', $quemPegou->id)
        ->set('peixeId', $peixe->id)
        ->set('peso', '4,850')
        ->call('registrar')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('torneio_capturas', [
        'inscricao_id' => $quemPegou->id,
        'peso_gramas' => 4850,
        'tempo' => 1,
        'raia' => 7,
    ]);
});

it('undoes a withdrawal from the weighing screen so the fish count again in the ranking', function () {
    $torneio = Torneio::factory()->emAndamento()->create();
    $inscricao = TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => Pescador::factory()->create()->id]);
    $torneio->iniciarEtapa(1);
    TorneioCaptura::create([
        'torneio_id' => $torneio->id, 'inscricao_id' => $inscricao->id,
        'peixe_id' => Peixe::create(['nome' => 'Pacu', 'ativo' => true])->id,
        'peso_gramas' => 3200, 'tempo' => 1,
    ]);
    $inscricao->desistir(null);
    actingAs(User::factory()->operador()->create());

    Livewire::test('pages::pesagem.index')
        ->call('desfazerDesistencia', $inscricao->id)
        ->assertSee('desfez a desistência de');

    expect(Ranking::calcular($torneio->fresh())['peso'][0]['peso_g'])->toBe(3200);
});

it('switches an old tab to the closed state when its torneio is closed elsewhere', function () {
    $torneio = Torneio::factory()->emAndamento()->create(['nome' => 'Teste 6']);
    actingAs(User::factory()->operador()->create());
    $tela = Livewire::test('pages::pesagem.index')->assertSee('Teste 6');

    $torneio->update(['status' => StatusTorneio::Encerrado, 'encerrado_em' => now()]);
    $tela->call('$refresh');

    $tela->assertSet('torneioId', null)
        ->assertSee('Nenhum torneio em andamento');
});

it('cancels a weighing from an old tab and moves the tab to the new torneio, without saving', function () {
    $antigo = Torneio::factory()->emAndamento()->create();
    $antigo->iniciarEtapa(1);
    $inscricao = TorneioInscricao::create(['torneio_id' => $antigo->id, 'pescador_id' => Pescador::factory()->create()->id]);
    $peixe = Peixe::create(['nome' => 'Tambaqui', 'ativo' => true]);
    actingAs(User::factory()->operador()->create());
    $tela = Livewire::test('pages::pesagem.index')
        ->call('selecionar', $inscricao->id)
        ->set('peixeId', $peixe->id)
        ->set('peso', '4,850');
    $antigo->update(['status' => StatusTorneio::Encerrado, 'encerrado_em' => now()]);
    $novo = Torneio::factory()->emAndamento()->create();

    $tela->call('registrar');

    $tela->assertSet('torneioId', $novo->id)
        ->assertSet('peso', '')
        ->assertHasErrors(['torneio']);
    expect(TorneioCaptura::count())->toBe(0);
});

it('rejects a weighing before the first stage starts', function () {
    Torneio::factory()->emAndamento()->create();
    actingAs(User::factory()->operador()->create());

    Livewire::test('pages::pesagem.index')
        ->call('registrar')
        ->assertHasErrors(['busca']);
});
