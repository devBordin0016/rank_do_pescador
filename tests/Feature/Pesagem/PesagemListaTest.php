<?php

use App\Models\Peixe;
use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioCaptura;
use App\Models\TorneioCapturaHistorico;
use App\Models\TorneioEquipe;
use App\Models\TorneioInscricao;
use App\Models\User;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    $this->torneio = Torneio::factory()->emAndamento()->emEquipes()->create();
    $this->torneio->iniciarEtapa(1);

    $this->equipeTubaroes = TorneioEquipe::create(['torneio_id' => $this->torneio->id, 'nome' => 'Tubarões', 'ordem' => 1]);
    $this->equipeLambaris = TorneioEquipe::create(['torneio_id' => $this->torneio->id, 'nome' => 'Lambaris', 'ordem' => 2]);

    $this->wado = TorneioInscricao::create([
        'torneio_id' => $this->torneio->id,
        'equipe_id' => $this->equipeTubaroes->id,
        'pescador_id' => Pescador::factory()->create(['nome' => 'Waldemar Souza', 'apelido' => 'Wado'])->id,
    ]);
    $this->rafael = TorneioInscricao::create([
        'torneio_id' => $this->torneio->id,
        'equipe_id' => $this->equipeLambaris->id,
        'pescador_id' => Pescador::factory()->create(['nome' => 'Rafael Oda', 'apelido' => null])->id,
    ]);

    $this->tilapia = Peixe::create(['nome' => 'Tilápia', 'ativo' => true]);
    actingAs(User::factory()->operador()->create());
});

/** Grava uma pesagem direto no banco, como se tivesse sido feita na tela */
function pesagemDe(TorneioInscricao $ins, Peixe $peixe, int $gramas = 1775, int $etapa = 1): TorneioCaptura
{
    return TorneioCaptura::create([
        'torneio_id' => $ins->torneio_id,
        'inscricao_id' => $ins->id,
        'peixe_id' => $peixe->id,
        'peso_gramas' => $gramas,
        'tempo' => $etapa,
    ]);
}

/** Ids das pesagens que a lista está mostrando agora */
function idsNaLista($tela): array
{
    return $tela->instance()->pesagens->pluck('id')->all();
}

it('shows every weighing of the tournament, the older ones on the next pages', function () {
    $primeira = pesagemDe($this->wado, $this->tilapia);
    foreach (range(1, 19) as $i) {
        pesagemDe($this->rafael, $this->tilapia, 1000 + $i);
    }

    $tela = Livewire::test('pages::pesagem.index');
    expect(idsNaLista($tela))->toHaveCount(15)->not->toContain($primeira->id);

    $tela->call('setPage', 2);
    expect(idsNaLista($tela))->toHaveCount(5)->toContain($primeira->id);
});

it('filters the list by angler nickname or team name', function () {
    $doWado = pesagemDe($this->wado, $this->tilapia);
    $doRafael = pesagemDe($this->rafael, $this->tilapia);

    $tela = Livewire::test('pages::pesagem.index')->set('filtroPescador', 'wado');
    expect(idsNaLista($tela))->toBe([$doWado->id]);

    $tela->set('filtroPescador', 'Lambaris');
    expect(idsNaLista($tela))->toBe([$doRafael->id]);
});

it('filters the list by stage and by weighing number', function () {
    $etapa1 = pesagemDe($this->wado, $this->tilapia, 1775, 1);
    $etapa2 = pesagemDe($this->wado, $this->tilapia, 2100, 2);

    $tela = Livewire::test('pages::pesagem.index')->set('filtroEtapa', '2');
    expect(idsNaLista($tela))->toBe([$etapa2->id]);

    $tela->call('limparFiltros')->set('filtroNumero', (string) $etapa1->id);
    expect(idsNaLista($tela))->toBe([$etapa1->id]);
});

it('goes back to the first page when a filter changes', function () {
    foreach (range(1, 20) as $i) {
        pesagemDe($this->rafael, $this->tilapia, 1000 + $i);
    }

    Livewire::test('pages::pesagem.index')
        ->call('setPage', 2)
        ->set('filtroPescador', 'Rafael')
        ->assertSet('paginators.page', 1);
});

it('does not list or open weighings from another tournament', function () {
    $outro = Torneio::factory()->create();
    $deFora = pesagemDe(TorneioInscricao::create([
        'torneio_id' => $outro->id,
        'pescador_id' => Pescador::factory()->create()->id,
    ]), $this->tilapia);

    $tela = Livewire::test('pages::pesagem.index')->set('filtroNumero', (string) $deFora->id);
    expect(idsNaLista($tela))->toBe([]);

    $tela->call('abrirCorrecao', $deFora->id)->assertNotFound();
});

it('cancels an old weighing that is no longer among the latest ones and keeps the history', function () {
    $duplicada = pesagemDe($this->wado, $this->tilapia);
    foreach (range(1, 20) as $i) {
        pesagemDe($this->rafael, $this->tilapia, 1000 + $i);
    }

    Livewire::test('pages::pesagem.index')
        ->set('filtroNumero', (string) $duplicada->id)
        ->call('abrirCorrecao', $duplicada->id)
        ->set('motivo', 'Pesagem duplicada')
        ->call('cancelarCaptura')
        ->assertHasNoErrors();

    expect($duplicada->fresh()->cancelada_em)->not->toBeNull()
        ->and(TorneioCapturaHistorico::where('captura_id', $duplicada->id)->where('acao', 'cancelada')->exists())->toBeTrue();
});

it('corrects the weight of a weighing from an earlier stage and keeps the history', function () {
    $antiga = pesagemDe($this->wado, $this->tilapia, 1775, 1);
    $this->torneio->update(['tempo_atual' => 3]);

    Livewire::test('pages::pesagem.index')
        ->call('abrirCorrecao', $antiga->id)
        ->set('editPeso', '1,575')
        ->set('motivo', 'Digitado errado')
        ->call('salvarCorrecao')
        ->assertHasNoErrors();

    $historico = TorneioCapturaHistorico::where('captura_id', $antiga->id)->sole();
    expect($antiga->fresh()->peso_gramas)->toBe(1575)
        ->and($historico->acao)->toBe('corrigida')
        ->and($historico->antes['peso_gramas'])->toBe(1775);
});
