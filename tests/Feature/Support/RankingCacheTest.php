<?php

use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioCaptura;
use App\Models\TorneioInscricao;
use App\Support\Ranking;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\travel;

/** Peso total do 1º colocado no ranking guardado para as telas */
function pesoDoLider(Torneio $torneio, ?int $ateEtapa = null): int
{
    return Ranking::obter($torneio, $ateEtapa)['peso'][0]['peso_g'];
}

it('reuses the same ranking for everyone who asks within a few seconds', function () {
    $torneio = Torneio::factory()->emAndamento()->create();
    $ana = TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => Pescador::factory()->create()->id]);
    registrarPeixe($ana, 3000);
    pesoDoLider($torneio);

    // Mudança feita direto no banco, sem passar pelo sistema: o cache ainda não sabe
    DB::table('torneio_capturas')->update(['peso_gramas' => 9999]);

    expect(pesoDoLider($torneio))->toBe(3000);
});

it('refreshes the ranking right away when a new fish is weighed', function () {
    $torneio = Torneio::factory()->emAndamento()->create();
    $ana = TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => Pescador::factory()->create()->id]);
    registrarPeixe($ana, 3000);
    pesoDoLider($torneio);

    registrarPeixe($ana, 1500);

    expect(pesoDoLider($torneio))->toBe(4500);
});

it('refreshes the ranking right away when a weighing is corrected', function () {
    $torneio = Torneio::factory()->emAndamento()->create();
    $ana = TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => Pescador::factory()->create()->id]);
    $captura = registrarPeixe($ana, 3000);
    pesoDoLider($torneio);

    $captura->update(['peso_gramas' => 3500]);

    expect(pesoDoLider($torneio))->toBe(3500);
});

it('refreshes the ranking right away when a withdrawal is marked', function () {
    $torneio = Torneio::factory()->emAndamento()->create();
    $ana = TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => Pescador::factory()->create()->id]);
    $beto = TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => Pescador::factory()->create()->id]);
    registrarPeixe($ana, 5000);
    registrarPeixe($beto, 2000);
    pesoDoLider($torneio);

    $ana->desistir(null);

    expect(pesoDoLider($torneio))->toBe(2000);
});

it('recalculates on its own after the safety time even without any warning', function () {
    $torneio = Torneio::factory()->emAndamento()->create();
    $ana = TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => Pescador::factory()->create()->id]);
    registrarPeixe($ana, 3000);
    pesoDoLider($torneio);
    DB::table('torneio_capturas')->update(['peso_gramas' => 9999]);

    travel(Ranking::SEGUNDOS_EM_CACHE + 1)->seconds();

    expect(pesoDoLider($torneio))->toBe(9999);
});

it('keeps the stage rankings apart from the current ranking', function () {
    $torneio = Torneio::factory()->emAndamento()->create();
    $ana = TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => Pescador::factory()->create()->id]);
    registrarPeixe($ana, 3000, etapa: 1);
    registrarPeixe($ana, 2000, etapa: 2);

    expect(pesoDoLider($torneio, ateEtapa: 1))->toBe(3000)
        ->and(pesoDoLider($torneio))->toBe(5000);
});

it('does not mix the rankings of two torneios', function () {
    $primeiro = Torneio::factory()->emAndamento()->create();
    $segundo = Torneio::factory()->create();
    registrarPeixe(TorneioInscricao::create(['torneio_id' => $primeiro->id, 'pescador_id' => Pescador::factory()->create()->id]), 3000);
    registrarPeixe(TorneioInscricao::create(['torneio_id' => $segundo->id, 'pescador_id' => Pescador::factory()->create()->id]), 7000);

    expect(pesoDoLider($primeiro))->toBe(3000)
        ->and(pesoDoLider($segundo))->toBe(7000)
        ->and(TorneioCaptura::count())->toBe(2);
});
