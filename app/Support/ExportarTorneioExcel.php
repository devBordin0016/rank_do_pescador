<?php

namespace App\Support;

use App\Models\Torneio;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use ZipArchive;

/**
 * Planilha do Excel (.xlsx) com os mesmos dados do relatório do torneio:
 * uma aba para cada seção. Pesos em kg como número, para dar para somar no Excel.
 */
class ExportarTorneioExcel
{
    /** Formato dos pesos em kg (Excel em português mostra 12,345) */
    private const FORMATO_KG = '0.000';

    /** Pasta dos arquivos temporários gerados para download */
    public static function pastaTemporaria(): string
    {
        $pasta = storage_path('app/private/exportacoes');
        File::ensureDirectoryExists($pasta);

        return $pasta;
    }

    /** Nome do arquivo para quem baixa: "2026-12-19 Super Torneio de Vara Lisa.xlsx" */
    public static function nomeArquivo(Torneio $torneio): string
    {
        $nome = trim(preg_replace('/[\\\\\/:*?"<>|]+/', '', $torneio->nome) ?? '') ?: 'Torneio';

        return $torneio->data->format('Y-m-d').' '.Str::limit($nome, 80, '').'.xlsx';
    }

    /** Gera a planilha de um torneio e devolve o caminho do arquivo temporário */
    public static function gerar(Torneio $torneio, ?int $ateEtapa = null): string
    {
        $caminho = self::pastaTemporaria().'/'.Str::uuid().'.xlsx';
        $dados = RelatorioTorneio::montar($torneio, $ateEtapa);

        $writer = new Writer;
        $writer->openToFile($caminho);

        self::abaResumo($writer, $torneio, $dados, $ateEtapa);
        self::abaPremiacao($writer, $dados);
        self::abaRanking($writer, $torneio, 'Ranking por peso', $dados['peso']);
        self::abaRanking($writer, $torneio, 'Ranking por quantidade', $dados['quantidade']);
        self::abaMaioresPeixes($writer, $torneio, $dados);
        self::abaPescadores($writer, $torneio, $dados);
        self::abaEtapas($writer, $dados);
        self::abaPesagens($writer, $torneio, $dados);
        self::abaDesistencias($writer, $dados);

        $writer->close();

        return $caminho;
    }

    /**
     * Um .zip com a planilha de cada torneio e devolve o caminho do arquivo temporário.
     *
     * @param  Collection<int, Torneio>  $torneios
     */
    public static function gerarZip(Collection $torneios): string
    {
        $caminho = self::pastaTemporaria().'/'.Str::uuid().'.zip';
        $zip = new ZipArchive;

        if ($zip->open($caminho, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Não foi possível criar o arquivo .zip.');
        }

        $planilhas = [];
        $usados = [];

        foreach ($torneios as $torneio) {
            $planilha = self::gerar($torneio);
            $planilhas[] = $planilha;

            // Dois torneios com o mesmo nome e data não podem ter o mesmo arquivo no zip
            $nome = self::nomeArquivo($torneio);
            if (isset($usados[$nome])) {
                $nome = Str::beforeLast($nome, '.xlsx')." ({$torneio->id}).xlsx";
            }
            $usados[$nome] = true;

            $zip->addFile($planilha, $nome);
        }

        $zip->close();

        foreach ($planilhas as $planilha) {
            File::delete($planilha);
        }

        return $caminho;
    }

    // ---------------- Abas ----------------

    private static function abaResumo(Writer $writer, Torneio $torneio, array $dados, ?int $ateEtapa): void
    {
        $writer->getCurrentSheet()->setName('Resumo');
        $writer->getCurrentSheet()->setColumnWidth(26, 1);
        $writer->getCurrentSheet()->setColumnWidth(40, 2);

        $r = $dados['resumo'];
        $negrito = new Style(fontBold: true);

        $writer->addRow(Row::fromValuesWithStyle([$torneio->nome], new Style(fontBold: true, fontSize: 14)));
        $writer->addRow(Row::fromValues([]));

        $linhas = [
            ['Data', $torneio->data->format('d/m/Y')],
            ['Modalidade', $torneio->nomeModalidade()],
            ['Situação', $torneio->status->label()],
            ['Iniciado em', $torneio->iniciado_em?->format('d/m/Y H:i') ?? '—'],
            ['Encerrado em', $torneio->encerrado_em?->format('d/m/Y H:i') ?? 'Ainda em andamento'],
            ['Dados até', $ateEtapa ? "Fim da Etapa {$ateEtapa}" : 'Todas as etapas'],
            ['Etapas realizadas', "{$r['etapas_realizadas']} de {$torneio->qtd_tempos}"],
            ['Raias', $torneio->qtd_raias],
            ['Inscritos', $r['inscritos']],
            ['Desistentes', $r['desistentes']],
        ];
        if ($torneio->isEquipe()) {
            $linhas[] = ['Equipes', $r['equipes']];
        }
        $linhas[] = ['Peixes (válidos)', $r['qtd_peixes']];
        $linhas[] = ['Pesagens canceladas', $r['canceladas']];

        foreach ($linhas as [$rotulo, $valor]) {
            $writer->addRow(Row::fromValuesWithStyles([$rotulo, $valor], [0 => $negrito]));
        }

        $kg = new Style(format: self::FORMATO_KG);
        $writer->addRow(Row::fromValuesWithStyles(['Total pescado (kg)', self::kg($r['total_g'])], [0 => $negrito, 1 => $kg]));
        $writer->addRow(Row::fromValuesWithStyles(['Média por peixe (kg)', self::kg($r['media_g'])], [0 => $negrito, 1 => $kg]));
    }

    private static function abaPremiacao(Writer $writer, array $dados): void
    {
        self::novaAba($writer, 'Premiação', ['Categoria', 'Colocação', 'Prêmio', 'Vencedor', 'Resultado'], [22, 11, 32, 34, 24]);

        foreach ($dados['premiacao'] as $p) {
            $writer->addRow(Row::fromValues([$p['categoria'], $p['colocacao'].'º', $p['premio'], $p['vencedor'] ?? '—', $p['detalhe'] ?? '—']));
        }
    }

    private static function abaRanking(Writer $writer, Torneio $torneio, string $nomeAba, array $linhas): void
    {
        $equipe = $torneio->isEquipe();
        $cabecalho = array_merge(
            ['Posição', $equipe ? 'Equipe' : 'Pescador'],
            $equipe ? ['Integrantes'] : [],
            ['Peso total (kg)', 'Peixes', 'Maior peixe (kg)'],
        );
        self::novaAba($writer, $nomeAba, $cabecalho, $equipe ? [9, 28, 50, 15, 9, 16] : [9, 32, 15, 9, 16]);

        foreach ($linhas as $l) {
            $valores = array_merge(
                [$l['posicao'], $l['nome']],
                $equipe ? [collect($l['integrantes'])->map(fn ($i) => $i['nome'].' ('.Peso::formatar($i['peso_g']).')')->implode(', ')] : [],
                [self::kg($l['peso_g']), $l['qtd'], self::kg($l['maior_g'])],
            );
            $writer->addRow(self::linhaComKg($valores, [count($valores) - 3, count($valores) - 1]));
        }
    }

    private static function abaMaioresPeixes(Writer $writer, Torneio $torneio, array $dados): void
    {
        $equipe = $torneio->isEquipe();
        $cabecalho = array_merge(['Posição', 'Pescador'], $equipe ? ['Equipe'] : [], ['Peixe', 'Etapa', 'Peso (kg)', 'Prêmio']);
        self::novaAba($writer, 'Maiores peixes', $cabecalho, $equipe ? [9, 28, 24, 18, 8, 12, 14] : [9, 32, 18, 8, 12, 14]);

        $premiados = collect($dados['premiados'])->keyBy('captura_id');

        foreach ($dados['maior_peixe'] as $p) {
            $premio = $premiados->get((int) substr($p['chave'], 1));
            $valores = array_merge(
                [$p['posicao'], $p['pescador']],
                $equipe ? [$p['equipe'] ?? '—'] : [],
                [$p['peixe'] ?? '—', $p['etapa'], self::kg($p['peso_g']), $premio ? $premio['colocacao'].'º prêmio' : ''],
            );
            $writer->addRow(self::linhaComKg($valores, [count($valores) - 2]));
        }
    }

    private static function abaPescadores(Writer $writer, Torneio $torneio, array $dados): void
    {
        $equipe = $torneio->isEquipe();
        $cabecalho = array_merge(['Pescador'], $equipe ? ['Equipe'] : [], ['Cidade', 'Situação', 'Peso (kg)', 'Peixes', 'Maior peixe (kg)']);
        self::novaAba($writer, 'Por pescador', $cabecalho, $equipe ? [32, 24, 20, 11, 12, 9, 16] : [32, 20, 11, 12, 9, 16]);

        foreach ($dados['pescadores'] as $p) {
            $valores = array_merge(
                [$p['nome']],
                $equipe ? [$p['equipe'] ?? '—'] : [],
                [$p['cidade'] ?: '—', $p['situacao'], self::kg($p['peso_g']), $p['qtd'], self::kg($p['maior_g'])],
            );
            $writer->addRow(self::linhaComKg($valores, [count($valores) - 3, count($valores) - 1]));
        }
    }

    private static function abaEtapas(Writer $writer, array $dados): void
    {
        self::novaAba($writer, 'Etapas', ['Etapa', 'Início', 'Término', 'Duração (min)'], [10, 18, 18, 14]);

        foreach ($dados['etapas'] as $e) {
            $writer->addRow(Row::fromValues([
                $e['numero'],
                $e['iniciada_em']->format('d/m/Y H:i'),
                $e['termina_em']->format('d/m/Y H:i'),
                $e['duracao_min'],
            ]));
        }
    }

    private static function abaPesagens(Writer $writer, Torneio $torneio, array $dados): void
    {
        $equipe = $torneio->isEquipe();
        $cabecalho = array_merge(
            ['Data e hora', 'Etapa', 'Raia', 'Pescador'],
            $equipe ? ['Equipe'] : [],
            ['Peixe', 'Peso (kg)', 'Situação', 'Motivo do cancelamento', 'Registrado por'],
        );
        self::novaAba($writer, 'Pesagens', $cabecalho, $equipe ? [17, 7, 7, 28, 22, 16, 11, 11, 28, 18] : [17, 7, 7, 30, 16, 11, 11, 28, 18]);

        foreach ($dados['pesagens'] as $p) {
            $valores = array_merge(
                [$p['hora']->format('d/m/Y H:i'), $p['etapa'], $p['raia'] ?? '—', $p['pescador']],
                $equipe ? [$p['equipe'] ?? '—'] : [],
                [$p['peixe'] ?? '—', self::kg($p['peso_g']), $p['cancelada'] ? 'Cancelada' : 'Válida', $p['motivo'] ?? '', $p['registrado_por'] ?? '—'],
            );
            $writer->addRow(self::linhaComKg($valores, [count($valores) - 4]));
        }
    }

    private static function abaDesistencias(Writer $writer, array $dados): void
    {
        self::novaAba($writer, 'Desistências', ['Data e hora', 'Pescador', 'O que aconteceu', 'Marcado por'], [17, 32, 22, 20]);

        foreach ($dados['ocorrencias'] as $o) {
            $writer->addRow(Row::fromValues([$o['quando']->format('d/m/Y H:i'), $o['pescador'], $o['acao'], $o['por'] ?? '—']));
        }
    }

    // ---------------- Ajudantes ----------------

    /**
     * Abre uma aba nova com o cabeçalho destacado e a largura das colunas.
     *
     * @param  array<int, string>  $cabecalho
     * @param  array<int, float|int>  $larguras
     */
    private static function novaAba(Writer $writer, string $nome, array $cabecalho, array $larguras): void
    {
        $aba = $writer->addNewSheetAndMakeItCurrent();
        $aba->setName($nome);

        foreach ($larguras as $i => $largura) {
            $aba->setColumnWidth((float) $largura, $i + 1);
        }

        $writer->addRow(Row::fromValuesWithStyle(
            $cabecalho,
            new Style(fontBold: true, fontColor: 'FFFFFF', backgroundColor: '008291'),
        ));
    }

    /**
     * Linha comum, com as colunas de peso no formato de kg.
     *
     * @param  array<int, mixed>  $valores
     * @param  array<int, int>  $colunasKg  índices (a partir de 0) das colunas em kg
     */
    private static function linhaComKg(array $valores, array $colunasKg): Row
    {
        $kg = new Style(format: self::FORMATO_KG);

        return Row::fromValuesWithStyles($valores, array_fill_keys($colunasKg, $kg));
    }

    private static function kg(int $gramas): float
    {
        return round($gramas / 1000, 3);
    }
}
