<?php

use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioInscricao;
use App\Models\User;
use App\Support\ExportarTorneioExcel;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;

use function Pest\Laravel\actingAs;

/**
 * Lê a planilha gerada: [nome da aba => linhas].
 *
 * @return array<string, array<int, array<int, mixed>>>
 */
function lerPlanilha(string $caminho): array
{
    $reader = new Reader;
    $reader->open($caminho);

    $abas = [];
    foreach ($reader->getSheetIterator() as $aba) {
        foreach ($aba->getRowIterator() as $linha) {
            $abas[$aba->getName()][] = $linha->toArray();
        }
    }
    $reader->close();

    return $abas;
}

function torneioComPeixe(string $nome, string $data): Torneio
{
    $torneio = Torneio::factory()->emAndamento()->create(['nome' => $nome, 'data' => $data]);
    registrarPeixe(TorneioInscricao::create([
        'torneio_id' => $torneio->id,
        'pescador_id' => Pescador::factory()->create(['nome' => 'Ana Ribeiro', 'apelido' => null])->id,
    ]), 5250);

    return $torneio;
}

it('puts every section of the report in its own sheet, with weights as kg numbers', function () {
    $caminho = ExportarTorneioExcel::gerar(torneioComPeixe('Super Torneio', '2026-12-19'));
    $abas = lerPlanilha($caminho);
    File::delete($caminho);

    expect(array_keys($abas))->toBe([
        'Resumo', 'Premiação', 'Ranking por peso', 'Ranking por quantidade', 'Maiores peixes',
        'Por pescador', 'Etapas', 'Pesagens', 'Desistências',
    ])
        ->and($abas['Ranking por peso'][1])->toBe([1, 'Ana Ribeiro', 5.25, 1, 5.25]);
});

it('downloads the spreadsheet of the open torneio', function () {
    actingAs(User::factory()->admin()->create());
    $torneio = torneioComPeixe('Super Torneio', '2026-12-19');

    Livewire::test('pages::relatorios.campeonato', ['torneio' => $torneio])
        ->call('exportarExcel')
        ->assertFileDownloaded('2026-12-19 Super Torneio.xlsx');
});

it('downloads a zip with one spreadsheet per torneio when several are marked', function () {
    actingAs(User::factory()->admin()->create());
    $novembro = torneioComPeixe('Torneio de Novembro', '2026-11-14');
    $dezembro = torneioComPeixe('Torneio de Dezembro', '2026-12-19');

    Livewire::test('pages::relatorios.campeonatos')
        ->set('selecionados', [(string) $novembro->id, (string) $dezembro->id])
        ->call('exportarSelecionados')
        ->assertFileDownloaded('Campeonatos '.now()->format('Y-m-d').'.zip');

    $caminho = ExportarTorneioExcel::gerarZip(collect([$novembro, $dezembro]));
    $zip = new ZipArchive;
    $zip->open($caminho);
    $arquivos = [$zip->getNameIndex(0), $zip->getNameIndex(1)];
    $zip->close();
    File::delete($caminho);

    expect($arquivos)->toBe(['2026-11-14 Torneio de Novembro.xlsx', '2026-12-19 Torneio de Dezembro.xlsx']);
});

it('downloads just the spreadsheet when only one torneio is marked', function () {
    actingAs(User::factory()->admin()->create());
    $torneio = torneioComPeixe('Super Torneio', '2026-12-19');

    Livewire::test('pages::relatorios.campeonatos')
        ->set('selecionados', [(string) $torneio->id])
        ->call('exportarSelecionados')
        ->assertFileDownloaded('2026-12-19 Super Torneio.xlsx');
});

it('does not download anything when no torneio is marked', function () {
    actingAs(User::factory()->admin()->create());

    Livewire::test('pages::relatorios.campeonatos')
        ->call('exportarSelecionados')
        ->assertNoFileDownloaded();
});

it('does not leave temporary files behind after building the zip', function () {
    $torneios = collect([torneioComPeixe('A', '2026-12-19'), torneioComPeixe('B', '2026-12-20')]);
    $antes = count(File::files(ExportarTorneioExcel::pastaTemporaria()));

    $caminho = ExportarTorneioExcel::gerarZip($torneios);

    expect(File::files(ExportarTorneioExcel::pastaTemporaria()))->toHaveCount($antes + 1);
    File::delete($caminho);
});
