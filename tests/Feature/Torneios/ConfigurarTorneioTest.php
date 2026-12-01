<?php

use App\Enums\StatusTorneio;
use App\Models\Torneio;
use App\Models\TorneioRaia;
use App\Models\User;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

it('drops the lunch break when the stages are reduced below it, and saves without error', function () {
    actingAs(User::factory()->admin()->create());

    Livewire::test('pages::torneios.configurar')
        ->set('nome', 'Teste almoço')
        ->set('qtd_tempos', 4)
        ->set('almoco_apos_etapa', '3')
        ->set('qtd_tempos', 1)
        ->assertSet('almoco_apos_etapa', '')
        ->call('salvarDados')
        ->assertHasNoErrors();

    expect(Torneio::sole()->almoco_apos_etapa)->toBeNull();
});

it('sends an old tab back to the torneio list when the torneio was started in another tab', function () {
    actingAs(User::factory()->admin()->create());
    $torneio = Torneio::factory()->create();
    $tela = Livewire::test('pages::torneios.configurar', ['torneio' => $torneio, 'etapa' => 'raias']);
    $torneio->update(['status' => StatusTorneio::EmAndamento, 'iniciado_em' => now()]);

    $tela->call('limparRaias');

    $tela->assertRedirect(route('torneios.index'));
    expect(session('torneio_aviso'))->toBe('Este torneio já foi iniciado em outra tela e não pode mais ser alterado.');
});

it('reloads the lane grid instead of failing when the team was rebuilt in another tab', function () {
    actingAs(User::factory()->admin()->create());
    $torneio = Torneio::factory()->emEquipes(2)->create();
    [$equipe] = criarEquipesNoTorneio($torneio, 1);
    $tela = Livewire::test('pages::torneios.configurar', ['torneio' => $torneio, 'etapa' => 'raias']);
    $equipe->delete();

    $tela->call('definirRaia', $equipe->id, 1, '5');

    $tela->assertNoRedirect();
    expect(TorneioRaia::count())->toBe(0);
});

it('reloads the lane grid when someone else saved the same lane at the same moment', function () {
    actingAs(User::factory()->admin()->create());
    $torneio = Torneio::factory()->emEquipes(2)->create();
    [$equipeA, $equipeB] = criarEquipesNoTorneio($torneio, 2);
    $tela = Livewire::test('pages::torneios.configurar', ['torneio' => $torneio, 'etapa' => 'raias']);
    $outraPessoaGravou = false;
    TorneioRaia::creating(function () use ($torneio, $equipeB, &$outraPessoaGravou) {
        if (! $outraPessoaGravou) {
            $outraPessoaGravou = true;
            TorneioRaia::create(['torneio_id' => $torneio->id, 'equipe_id' => $equipeB->id, 'tempo' => 1, 'raia' => 5]);
        }
    });

    $tela->call('definirRaia', $equipeA->id, 1, '5');

    $tela->assertNoRedirect();
    expect($outraPessoaGravou)->toBeTrue()
        ->and(TorneioRaia::where('equipe_id', $equipeA->id)->count())->toBe(0);
});

it('saves several biggest fish placements and the podium rule', function () {
    actingAs(User::factory()->admin()->create());
    $torneio = Torneio::factory()->create();

    Livewire::test('pages::torneios.configurar', ['torneio' => $torneio, 'etapa' => 'premiacao'])
        ->call('adicionarPremio', 'maior_peixe')
        ->call('adicionarPremio', 'maior_peixe')
        ->set('premios.maior_peixe.0.descricao', 'R$ 500 + troféu')
        ->set('premios.maior_peixe.1.descricao', 'Troféu')
        ->set('maiorPeixeForaDoPodio', true)
        ->set('podioPosicoes', 3)
        ->call('salvarPremiacao')
        ->assertHasNoErrors();

    expect($torneio->fresh()->maior_peixe_exclui_podio)->toBe(3)
        ->and($torneio->premios()->where('categoria', 'maior_peixe')->pluck('descricao', 'colocacao')->all())
        ->toBe([1 => 'R$ 500 + troféu', 2 => 'Troféu']);
});

it('turns the podium rule off when the box is unchecked', function () {
    actingAs(User::factory()->admin()->create());
    $torneio = Torneio::factory()->create(['maior_peixe_exclui_podio' => 3]);

    Livewire::test('pages::torneios.configurar', ['torneio' => $torneio, 'etapa' => 'premiacao'])
        ->assertSet('maiorPeixeForaDoPodio', true)
        ->set('maiorPeixeForaDoPodio', false)
        ->call('salvarPremiacao')
        ->assertHasNoErrors();

    expect($torneio->fresh()->maior_peixe_exclui_podio)->toBeNull();
});

it('shows the default validation messages in portuguese', function () {
    actingAs(User::factory()->admin()->create());

    Livewire::test('pages::torneios.configurar')
        ->set('nome', str_repeat('a', 121))
        ->call('salvarDados')
        ->assertHasErrors(['nome' => 'O campo nome não pode ter mais de 120 caracteres.']);
});

it('saves the lunch break after the chosen stage', function () {
    actingAs(User::factory()->admin()->create());

    Livewire::test('pages::torneios.configurar')
        ->set('nome', 'Super Torneio')
        ->set('qtd_tempos', 4)
        ->set('duracao_horas', 1)
        ->set('duracao_minutos', 40)
        ->set('almoco_apos_etapa', '2')
        ->set('almoco_horas', 1)
        ->set('almoco_minutos', 10)
        ->call('salvarDados')
        ->assertHasNoErrors();

    $torneio = Torneio::sole();
    expect($torneio->duracao_tempo_min)->toBe(100)
        ->and($torneio->almoco_apos_etapa)->toBe(2)
        ->and($torneio->almoco_duracao_min)->toBe(70);
});
