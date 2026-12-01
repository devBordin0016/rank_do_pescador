<?php

use App\Enums\StatusTorneio;
use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioInscricao;
use App\Models\User;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\travel;

function inscreverNaTv(Torneio $torneio, string $nome): TorneioInscricao
{
    return TorneioInscricao::create([
        'torneio_id' => $torneio->id,
        'pescador_id' => Pescador::factory()->create(['nome' => $nome, 'apelido' => null])->id,
    ]);
}

beforeEach(function () {
    actingAs(User::factory()->operador()->create());
});

it('asks to wait when no torneio is running', function () {
    get(route('tv.index'))
        ->assertOk()
        ->assertSee('Aguardando o início do torneio');
});

it('shows the live ranking and the last weighing of the running torneio', function () {
    $torneio = Torneio::factory()->emAndamento()->create(['nome' => 'Super Torneio de Vara Lisa']);
    registrarPeixe(inscreverNaTv($torneio, 'Ana Ribeiro'), 5000);
    registrarPeixe(inscreverNaTv($torneio, 'Beto Souza'), 1250);

    get(route('tv.index'))
        ->assertOk()
        ->assertSee('Super Torneio de Vara Lisa')
        ->assertSeeInOrder(['Ranking por peso', 'Ana Ribeiro', 'Beto Souza'])
        ->assertSeeInOrder(['Última pesagem', 'Beto Souza', '1,250 kg']);
});

it('keeps showing the final result on the day the torneio ended', function () {
    $torneio = Torneio::factory()->emAndamento()->create();
    registrarPeixe(inscreverNaTv($torneio, 'Ana Ribeiro'), 5000);
    $torneio->update(['status' => StatusTorneio::Encerrado, 'encerrado_em' => now()]);

    get(route('tv.index'))
        ->assertSee('Resultado final')
        ->assertSeeInOrder(['Campeões', 'Ana Ribeiro']);
});

it('goes back to waiting on the days after the torneio ended', function () {
    Torneio::factory()->create(['status' => StatusTorneio::Encerrado, 'encerrado_em' => now()->subDay()]);

    get(route('tv.index'))->assertSee('Aguardando o início do torneio');
});

it('counts down to the end of the stage and keeps counting after it ends, for the alert', function () {
    $this->freezeSecond();
    $torneio = Torneio::factory()->emAndamento()->create(['duracao_tempo_min' => 100]);
    $torneio->iniciarEtapa(1);
    $tela = Livewire::test('pages::tv.index');

    expect($tela->instance()->segundosAteFimDaEtapa())->toBe(100 * 60);

    travel(101)->minutes();

    expect(Livewire::test('pages::tv.index')->instance()->segundosAteFimDaEtapa())->toBe(-60);
});

it('shows the sponsors on the tv, while waiting and during the torneio', function () {
    config(['parceiros' => [
        ['nome' => 'Butch 2428', 'logo' => 'images/parceiros/web/butch-2428.png', 'telefone' => '(11) 2996-6565', 'instagram' => 'butcheri2428'],
    ]]);

    get(route('tv.index'))->assertSee('images/parceiros/web/butch-2428.png', false);

    Torneio::factory()->emAndamento()->create();

    get(route('tv.index'))->assertSee('alt="Butch 2428"', false);
});

it('shows the photo of whoever caught the biggest fish, or their initials when there is none', function () {
    $torneio = Torneio::factory()->emAndamento()->create();
    $fernando = inscreverNaTv($torneio, 'Fernando Bordin');
    $fernando->pescador->update(['foto' => 'pescadores/fernando.jpg']);
    registrarPeixe($fernando, 5000);

    get(route('tv.index'))->assertSee('src="/storage/pescadores/fernando.jpg"', false);

    registrarPeixe(inscreverNaTv($torneio, 'Ana Ribeiro'), 6000);

    get(route('tv.index'))->assertSeeInOrder(['Maior peixe até agora', 'Ana Ribeiro', 'AR']);
});

it('splits a big field into pages that change on their own', function () {
    $torneio = Torneio::factory()->emAndamento()->create();
    foreach (range(1, 25) as $n) {
        inscreverNaTv($torneio, "Pescador {$n}");
    }

    get(route('tv.index'))->assertSee('de 2');
});
