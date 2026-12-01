<?php

namespace App\Console\Commands;

use App\Enums\StatusTorneio;
use App\Models\Torneio;
use App\Support\Peso;
use App\Support\Ranking;
use Illuminate\Console\Command;

/**
 * Mostra o ranking no terminal, para conferir os números enquanto a tela de ranking não existe:
 *   php artisan torneio:ranking                 torneio em andamento (ou o último encerrado)
 *   php artisan torneio:ranking 7               torneio de id 7
 *   php artisan torneio:ranking --etapa=2       como estava no fim da Etapa 2
 *   php artisan torneio:ranking --extrato=1     extrato peixe a peixe do 1º colocado no peso
 */
class RankingTorneio extends Command
{
    protected $signature = 'torneio:ranking
        {torneio? : Id do torneio (padrão: o em andamento, ou o último encerrado)}
        {--etapa= : Ranking acumulado até o fim desta etapa}
        {--extrato= : Posição no ranking de peso para ver o extrato peixe a peixe}';

    protected $description = 'Mostra o ranking do torneio no terminal (peso, maior peixe e extrato)';

    public function handle(): int
    {
        $torneio = $this->argument('torneio')
            ? Torneio::find($this->argument('torneio'))
            : (Torneio::emAndamento() ?? Torneio::where('status', StatusTorneio::Encerrado)->latest('encerrado_em')->first());

        if (! $torneio) {
            $this->error('Nenhum torneio encontrado.');

            return self::FAILURE;
        }

        $etapa = $this->option('etapa') ? (int) $this->option('etapa') : null;
        $ranking = Ranking::calcular($torneio, ateEtapa: $etapa);

        $this->info("{$torneio->nome} · {$torneio->nomeModalidade()} · ".($etapa ? "até o fim da Etapa {$etapa}" : 'agora'));
        $this->newLine();

        $this->line('<comment>Ranking de peso</comment>');
        $this->table(
            ['Pos.', $torneio->isEquipe() ? 'Equipe' : 'Pescador', 'Peso total', 'Peixes', 'Maior peixe'],
            array_map(fn (array $l) => [
                $l['posicao'].'º',
                $l['nome'],
                Peso::formatar($l['peso_g']),
                $l['qtd'],
                $l['maior_g'] ? Peso::formatar($l['maior_g']) : '—',
            ], $ranking['peso']),
        );

        $absoluto = $ranking['maior_peixe'][0] ?? null;
        $this->line('<comment>Maior peixe do torneio:</comment> '.($absoluto
            ? "{$absoluto['pescador']} · {$absoluto['peixe']} · ".Peso::formatar($absoluto['peso_g'])
            : 'nenhum peixe ainda'));

        $this->line('<comment>Prêmio de maior peixe</comment>'.($torneio->maior_peixe_exclui_podio
            ? " (não premia os {$torneio->maior_peixe_exclui_podio} primeiros do peso)"
            : ''));
        $this->table(
            ['Colocação', 'Pescador', 'Equipe', 'Peixe', 'Peso', 'Prêmio'],
            array_map(fn (array $p) => [
                $p['colocacao'].'º',
                $p['pescador'],
                $p['equipe'] ?? '—',
                $p['peixe'],
                Peso::formatar($p['peso_g']),
                $p['premio'] ?? '—',
            ], $ranking['maior_peixe_premiados']),
        );

        if ($posicao = (int) $this->option('extrato')) {
            $linha = $ranking['peso'][$posicao - 1] ?? null;

            if (! $linha) {
                $this->error("Não existe a posição {$posicao} no ranking de peso.");

                return self::FAILURE;
            }

            $extrato = Ranking::extrato($torneio, $linha['chave'], $etapa);

            $this->line("<comment>Extrato peixe a peixe · {$posicao}º {$linha['nome']}</comment>");
            $this->table(
                ['Hora', 'Pescador', 'Peixe', 'Peso', 'Etapa', 'Raia', 'Acumulado'],
                array_map(fn (array $p) => [
                    $p['hora'],
                    $p['pescador'],
                    $p['peixe'],
                    Peso::formatar($p['peso_g']),
                    $p['etapa'],
                    $p['raia'] ?? '—',
                    Peso::formatar($p['acumulado_g']),
                ], $extrato['peixes']),
            );

            foreach ($extrato['por_etapa'] as $numero => $gramas) {
                $this->line("  Etapa {$numero}: ".Peso::formatar($gramas));
            }
            $this->line('  <info>Total: '.Peso::formatar($extrato['total_g'])." em {$extrato['qtd']} peixe(s)</info>");
        }

        return self::SUCCESS;
    }
}
