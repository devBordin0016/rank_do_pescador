<?php

use App\Models\Peixe;
use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioCaptura;
use App\Models\TorneioInscricao;
use App\Models\User;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travel;

beforeEach(function () {
    $this->torneio = Torneio::factory()->emAndamento()->create();
    $this->torneio->iniciarEtapa(1);
    $this->ana = TorneioInscricao::create([
        'torneio_id' => $this->torneio->id,
        'pescador_id' => Pescador::factory()->create(['nome' => 'Ana Ribeiro', 'apelido' => null])->id,
    ]);
    $this->tambaqui = Peixe::create(['nome' => 'Tambaqui', 'ativo' => true]);
    actingAs(User::factory()->operador()->create());
});

/** Preenche a tela com o mesmo peixe e pede para registrar */
function pesarDeNovo($tela, TorneioInscricao $ins, Peixe $peixe, string $peso = '4,850')
{
    return $tela->call('selecionar', $ins->id)
        ->set('peixeId', $peixe->id)
        ->set('peso', $peso)
        ->call('registrar');
}

it('does not record the same fish twice when the weigh button is pressed again right away', function () {
    $tela = Livewire::test('pages::pesagem.index');
    pesarDeNovo($tela, $this->ana, $this->tambaqui);

    pesarDeNovo($tela, $this->ana, $this->tambaqui)
        ->assertSet('avisoRepetido', fn ($aviso) => str_contains($aviso, 'já foi registrado'));

    expect(TorneioCaptura::count())->toBe(1);
});

it('records an identical fish when the operator confirms it is another one', function () {
    $tela = Livewire::test('pages::pesagem.index');
    pesarDeNovo($tela, $this->ana, $this->tambaqui);
    pesarDeNovo($tela, $this->ana, $this->tambaqui);

    $tela->call('registrar', true)->assertSet('avisoRepetido', null);

    expect(TorneioCaptura::count())->toBe(2);
});

it('records an identical fish normally once the short repeat window has passed', function () {
    $tela = Livewire::test('pages::pesagem.index');
    pesarDeNovo($tela, $this->ana, $this->tambaqui);

    travel(31)->seconds();
    pesarDeNovo($tela, $this->ana, $this->tambaqui)->assertSet('avisoRepetido', null);

    expect(TorneioCaptura::count())->toBe(2);
});

it('records a different fish right away, without any wait', function () {
    $tela = Livewire::test('pages::pesagem.index');
    pesarDeNovo($tela, $this->ana, $this->tambaqui, '4,850');

    pesarDeNovo($tela, $this->ana, $this->tambaqui, '2,100')->assertSet('avisoRepetido', null);

    expect(TorneioCaptura::count())->toBe(2);
});

it('does not count a cancelled weighing as the repeated one', function () {
    $tela = Livewire::test('pages::pesagem.index');
    pesarDeNovo($tela, $this->ana, $this->tambaqui);
    TorneioCaptura::first()->update(['cancelada_em' => now()]);

    pesarDeNovo($tela, $this->ana, $this->tambaqui)->assertSet('avisoRepetido', null);

    expect(TorneioCaptura::validas()->count())->toBe(1);
});
