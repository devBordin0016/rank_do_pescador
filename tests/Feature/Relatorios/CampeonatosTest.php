<?php

use App\Enums\StatusTorneio;
use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioInscricao;
use App\Models\TorneioPremio;
use App\Models\User;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

function inscreverNoRelatorio(Torneio $torneio, string $nome): TorneioInscricao
{
    return TorneioInscricao::create([
        'torneio_id' => $torneio->id,
        'pescador_id' => Pescador::factory()->create(['nome' => $nome, 'apelido' => null])->id,
    ]);
}

it('finds the torneios played between two dates', function () {
    actingAs(User::factory()->admin()->create());
    Torneio::factory()->emAndamento()->create(['nome' => 'Torneio de Novembro', 'data' => '2026-11-14']);
    Torneio::factory()->emAndamento()->create(['nome' => 'Super Torneio de Dezembro', 'data' => '2026-12-19']);

    Livewire::test('pages::relatorios.campeonatos')
        ->set('dataDe', '2026-12-01')
        ->set('dataAte', '2026-12-31')
        ->assertSee('Super Torneio de Dezembro')
        ->assertDontSee('Torneio de Novembro');
});

it('leaves draft torneios out of the report', function () {
    actingAs(User::factory()->admin()->create());
    Torneio::factory()->create(['nome' => 'Rascunho Qualquer']);

    Livewire::test('pages::relatorios.campeonatos')->assertDontSee('Rascunho Qualquer');
    get(route('relatorios.campeonato', Torneio::sole()))->assertNotFound();
});

it('does not let an operator open the reports', function () {
    actingAs(User::factory()->operador()->create());
    $torneio = Torneio::factory()->emAndamento()->create();

    get(route('relatorios.campeonatos'))->assertForbidden();
    get(route('relatorios.campeonato', $torneio))->assertForbidden();
});

it('shows the winners, cancelled weighings and withdrawals of a torneio', function () {
    $admin = User::factory()->admin()->create(['name' => 'Fernando']);
    actingAs($admin);
    $torneio = Torneio::factory()->emAndamento()->create();
    TorneioPremio::create(['torneio_id' => $torneio->id, 'categoria' => 'peso', 'colocacao' => 1, 'descricao' => 'Troféu e R$ 1.000']);
    registrarPeixe(inscreverNoRelatorio($torneio, 'Ana Ribeiro'), 5000);
    registrarPeixe(inscreverNoRelatorio($torneio, 'Beto Souza'), 3000)
        ->update(['cancelada_em' => now(), 'motivo_cancelamento' => 'Peixe repetido']);
    inscreverNoRelatorio($torneio, 'Caio Lima')->desistir($admin->id);

    get(route('relatorios.campeonato', $torneio))
        ->assertOk()
        ->assertSeeInOrder(['Troféu e R$ 1.000', 'Ana Ribeiro', '5,000 kg'])
        ->assertSee('Cancelada: Peixe repetido')
        ->assertSeeInOrder(['Caio Lima', 'Desistiu', 'Fernando']);
});

it('shows the result as it was at the end of a chosen stage', function () {
    actingAs(User::factory()->admin()->create());
    $torneio = Torneio::factory()->emAndamento()->create(['tempo_atual' => 2]);
    $ana = inscreverNoRelatorio($torneio, 'Ana Ribeiro');
    registrarPeixe($ana, 3000, etapa: 1);
    registrarPeixe($ana, 2000, etapa: 2);

    Livewire::test('pages::relatorios.campeonato', ['torneio' => $torneio])
        ->set('ateEtapa', '1')
        ->assertSee('3,000 kg')
        ->assertDontSee('5,000 kg');
});

it('keeps an ended torneio in the report', function () {
    actingAs(User::factory()->admin()->create());
    Torneio::factory()->create(['nome' => 'Torneio Encerrado', 'status' => StatusTorneio::Encerrado, 'encerrado_em' => now()]);

    Livewire::test('pages::relatorios.campeonatos')
        ->set('filtroStatus', StatusTorneio::Encerrado->value)
        ->assertSee('Torneio Encerrado');
});
