<?php

namespace App\Support;

use App\Models\Torneio;
use App\Models\TorneioCaptura;
use App\Models\TorneioInscricao;
use App\Models\TorneioPremio;

/**
 * Calcula os 3 rankings do torneio a partir das pesagens válidas.
 *
 *  - peso:        maior peso total (desempate: maior peixe dentro da somatória)
 *  - quantidade:  mais peixes (desempate: maior peso total)
 *  - maior_peixe: os maiores peixes do torneio, um por linha
 *
 * Individual: cada linha é um pescador. Equipes: cada linha é uma equipe.
 * Pescador que desistiu sai do ranking, e o peso dele não soma para a equipe.
 */
class Ranking
{
    /**
     * @return array{
     *   peso: array<int, array>,
     *   quantidade: array<int, array>,
     *   maior_peixe: array<int, array>,
     *   por_inscricao: array<int, array{peso_g:int, qtd:int, maior_g:int}>,
     *   premios: array<string, array<int, string>>
     * }
     */
    public static function calcular(Torneio $torneio, int $limiteMaiores = 10): array
    {
        $inscricoes = TorneioInscricao::with(['pescador.user', 'equipe'])
            ->where('torneio_id', $torneio->id)
            ->get()
            ->keyBy('id');

        $capturas = TorneioCaptura::with('peixe')
            ->where('torneio_id', $torneio->id)
            ->validas()
            ->orderBy('id')
            ->get()
            ->filter(fn ($c) => ($inscricoes[$c->inscricao_id] ?? null)?->isAtivo());

        // Totais por pescador
        $porInscricao = [];
        foreach ($inscricoes as $id => $ins) {
            $porInscricao[$id] = ['peso_g' => 0, 'qtd' => 0, 'maior_g' => 0];
        }
        foreach ($capturas as $c) {
            $porInscricao[$c->inscricao_id]['peso_g'] += $c->peso_gramas;
            $porInscricao[$c->inscricao_id]['qtd']++;
            $porInscricao[$c->inscricao_id]['maior_g'] = max($porInscricao[$c->inscricao_id]['maior_g'], $c->peso_gramas);
        }

        // Linhas do ranking (pescador ou equipe)
        $linhas = [];
        $ativos = $inscricoes->filter(fn ($i) => $i->isAtivo());

        if ($torneio->isEquipe()) {
            foreach ($ativos->groupBy('equipe_id') as $equipeId => $grupo) {
                if (! $equipeId) {
                    continue;
                }
                $equipe = $grupo->first()->equipe;
                $linha = [
                    'chave' => 'e'.$equipeId,
                    'equipe_id' => (int) $equipeId,
                    'inscricao_ids' => $grupo->pluck('id')->all(),
                    'nome' => $equipe?->nome ?? 'Equipe',
                    'sub' => $grupo->count().' pescador(es)',
                    'foto_url' => null,
                    'iniciais_de' => $equipe?->nome ?? 'Equipe',
                    'peso_g' => 0, 'qtd' => 0, 'maior_g' => 0,
                    'integrantes' => [],
                ];
                foreach ($grupo as $ins) {
                    $tot = $porInscricao[$ins->id];
                    $linha['peso_g'] += $tot['peso_g'];
                    $linha['qtd'] += $tot['qtd'];
                    $linha['maior_g'] = max($linha['maior_g'], $tot['maior_g']);
                    $linha['integrantes'][] = [
                        'nome' => $ins->pescador->nome_exibicao,
                        'peso_g' => $tot['peso_g'],
                        'qtd' => $tot['qtd'],
                    ];
                }
                usort($linha['integrantes'], fn ($a, $b) => $b['peso_g'] <=> $a['peso_g']);
                $linhas[] = $linha;
            }
        } else {
            foreach ($ativos as $ins) {
                $tot = $porInscricao[$ins->id];
                $linhas[] = [
                    'chave' => 'i'.$ins->id,
                    'equipe_id' => null,
                    'inscricao_ids' => [$ins->id],
                    'nome' => $ins->pescador->nome_exibicao,
                    'sub' => $ins->pescador->apelido ? $ins->pescador->user->name : ($ins->pescador->cidade ?: ''),
                    'foto_url' => $ins->pescador->foto_url,
                    'iniciais_de' => $ins->pescador->user->name,
                    'peso_g' => $tot['peso_g'], 'qtd' => $tot['qtd'], 'maior_g' => $tot['maior_g'],
                    'integrantes' => [],
                ];
            }
        }

        $porPeso = $linhas;
        usort($porPeso, fn ($a, $b) => [$b['peso_g'], $b['maior_g'], $b['qtd'], $a['nome']] <=> [$a['peso_g'], $a['maior_g'], $a['qtd'], $b['nome']]);

        $porQtd = $linhas;
        usort($porQtd, fn ($a, $b) => [$b['qtd'], $b['peso_g'], $b['maior_g'], $a['nome']] <=> [$a['qtd'], $a['peso_g'], $a['maior_g'], $b['nome']]);

        // Maiores peixes (um por linha)
        $maiores = $capturas->sortBy([['peso_gramas', 'desc'], ['id', 'asc']])->take($limiteMaiores)->values()->map(function ($c) use ($inscricoes, $torneio) {
            $ins = $inscricoes[$c->inscricao_id];

            return [
                'chave' => 'c'.$c->id,
                'equipe_id' => $ins->equipe_id,
                'inscricao_ids' => [$ins->id],
                'nome' => $torneio->isEquipe() ? ($ins->equipe?->nome ?? 'Equipe') : $ins->pescador->nome_exibicao,
                'sub' => ($torneio->isEquipe() ? $ins->pescador->nome_exibicao.' · ' : '').($c->peixe?->nome ?? 'Peixe')." · Tempo {$c->tempo}".($c->raia ? ", raia {$c->raia}" : ''),
                'foto_url' => $c->peixe?->foto_url,
                'iniciais_de' => $c->peixe?->nome ?? 'Peixe',
                'peixe' => $c->peixe?->nome,
                'pescador' => $ins->pescador->nome_exibicao,
                'peso_g' => $c->peso_gramas,
                'qtd' => 1,
                'maior_g' => $c->peso_gramas,
                'integrantes' => [],
            ];
        })->all();

        // Prêmios por categoria/colocação
        $premios = ['peso' => [], 'quantidade' => [], 'maior_peixe' => []];
        foreach (TorneioPremio::where('torneio_id', $torneio->id)->get() as $p) {
            $premios[$p->categoria][$p->colocacao] = $p->descricao;
        }

        return [
            'peso' => self::numerar($porPeso),
            'quantidade' => self::numerar($porQtd),
            'maior_peixe' => self::numerar($maiores),
            'por_inscricao' => $porInscricao,
            'premios' => $premios,
        ];
    }

    private static function numerar(array $linhas): array
    {
        foreach ($linhas as $i => &$l) {
            $l['posicao'] = $i + 1;
        }

        return $linhas;
    }
}
