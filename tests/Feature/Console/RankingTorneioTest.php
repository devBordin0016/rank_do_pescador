<?php

use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioInscricao;

it('prints the stage ranking and the statement of the first place in the terminal', function () {
    $torneio = Torneio::factory()->emAndamento()->create(['nome' => 'Torneio Teste']);
    $ana = TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => Pescador::factory()->create(['nome' => 'Ana'])->id]);
    registrarPeixe($ana, 4850, etapa: 1);
    registrarPeixe($ana, 2000, etapa: 2);

    $this->artisan('torneio:ranking', ['--etapa' => 1, '--extrato' => 1])
        ->expectsOutputToContain('Torneio Teste · Individual · até o fim da Etapa 1')
        ->expectsOutputToContain('Extrato peixe a peixe · 1º Ana')
        ->expectsOutputToContain('Total: 4,850 kg em 1 peixe(s)')
        ->assertSuccessful();
});

it('fails with a message when there is no torneio', function () {
    $this->artisan('torneio:ranking')
        ->expectsOutputToContain('Nenhum torneio encontrado.')
        ->assertFailed();
});
