<?php

namespace App\Support;

use App\Models\Torneio;
use App\Models\TorneioCaptura;
use App\Models\TorneioInscricao;
use App\Models\TorneioInscricaoOcorrencia;
use App\Models\TorneioPremio;
use Carbon\CarbonInterface;

/**
 * Todos os dados de um torneio para a administração: a tela de relatório e a planilha
 * do Excel usam exatamente o mesmo conteúdo. Pesos sempre em gramas.
 *
 * Com $ateEtapa, ranking e pesagens consideram só até o fim daquela etapa (como no A8).
 */
class RelatorioTorneio
{
    /** Quantos maiores peixes entram no relatório */
    public const MAIORES_PEIXES = 20;

    /**
     * @return array{
     *   resumo: array{total_g:int, qtd_peixes:int, media_g:int, inscritos:int, ativos:int, desistentes:int, equipes:int, canceladas:int, etapas_realizadas:int},
     *   premiacao: array<int, array{categoria:string, colocacao:int, premio:string, vencedor:?string, detalhe:?string}>,
     *   peso: array<int, array>,
     *   quantidade: array<int, array>,
     *   maior_peixe: array<int, array>,
     *   premiados: array<int, array>,
     *   pescadores: array<int, array{nome:string, equipe:?string, cidade:?string, situacao:string, peso_g:int, qtd:int, maior_g:int}>,
     *   etapas: array<int, array{numero:int, iniciada_em:CarbonInterface, termina_em:CarbonInterface, duracao_min:int}>,
     *   pesagens: array<int, array{hora:CarbonInterface, etapa:int, raia:?int, pescador:string, equipe:?string, peixe:?string, peso_g:int, cancelada:bool, motivo:?string, registrado_por:?string}>,
     *   ocorrencias: array<int, array{quando:CarbonInterface, pescador:string, acao:string, por:?string}>
     * }
     */
    public static function montar(Torneio $torneio, ?int $ateEtapa = null): array
    {
        $ranking = Ranking::calcular($torneio, self::MAIORES_PEIXES, $ateEtapa);

        $inscricoes = TorneioInscricao::with(['pescador', 'equipe'])
            ->where('torneio_id', $torneio->id)
            ->get();

        $pesagens = TorneioCaptura::with(['inscricao.pescador', 'inscricao.equipe', 'peixe', 'registradoPor'])
            ->where('torneio_id', $torneio->id)
            ->when($ateEtapa, fn ($q) => $q->where('tempo', '<=', $ateEtapa))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (TorneioCaptura $c) => [
                'hora' => $c->created_at,
                'etapa' => $c->tempo,
                'raia' => $c->raia,
                'pescador' => $c->inscricao->pescador->nome_exibicao,
                'equipe' => $c->inscricao->equipe?->nome,
                'peixe' => $c->peixe?->nome,
                'peso_g' => $c->peso_gramas,
                'cancelada' => $c->cancelada_em !== null,
                'motivo' => $c->motivo_cancelamento,
                'registrado_por' => $c->registradoPor?->name,
            ])
            ->all();

        $pescadores = $inscricoes
            ->map(fn (TorneioInscricao $ins) => [
                'nome' => $ins->pescador->nome_exibicao,
                'equipe' => $ins->equipe?->nome,
                'cidade' => $ins->pescador->cidade,
                'situacao' => $ins->isAtivo() ? 'Ativo' : 'Desistiu',
                ...($ranking['por_inscricao'][$ins->id] ?? ['peso_g' => 0, 'qtd' => 0, 'maior_g' => 0]),
            ])
            ->sortBy([['peso_g', 'desc'], ['nome', 'asc']])
            ->values()
            ->all();

        $etapas = $torneio->etapas()
            ->when($ateEtapa, fn ($q) => $q->where('numero', '<=', $ateEtapa))
            ->get()
            ->map(fn ($e) => [
                'numero' => $e->numero,
                'iniciada_em' => $e->iniciada_em,
                'termina_em' => $e->termina_em,
                'duracao_min' => (int) round($e->iniciada_em->diffInMinutes($e->termina_em)),
            ])
            ->all();

        $ocorrencias = TorneioInscricaoOcorrencia::with(['inscricao.pescador', 'user'])
            ->whereIn('inscricao_id', $inscricoes->pluck('id'))
            ->orderBy('id')
            ->get()
            ->map(fn (TorneioInscricaoOcorrencia $o) => [
                'quando' => $o->created_at,
                'pescador' => $o->inscricao->pescador->nome_exibicao,
                'acao' => $o->acao === TorneioInscricaoOcorrencia::DESISTIU ? 'Desistiu' : 'Desistência desfeita',
                'por' => $o->user?->name,
            ])
            ->all();

        $totalG = array_sum(array_column($ranking['peso'], 'peso_g'));
        $qtdPeixes = array_sum(array_column($ranking['peso'], 'qtd'));

        return [
            'resumo' => [
                'total_g' => $totalG,
                'qtd_peixes' => $qtdPeixes,
                'media_g' => $qtdPeixes ? intdiv($totalG, $qtdPeixes) : 0,
                'inscritos' => $inscricoes->count(),
                'ativos' => $inscricoes->filter->isAtivo()->count(),
                'desistentes' => $inscricoes->reject->isAtivo()->count(),
                'equipes' => $torneio->isEquipe() ? $inscricoes->pluck('equipe_id')->filter()->unique()->count() : 0,
                'canceladas' => count(array_filter($pesagens, fn ($p) => $p['cancelada'])),
                'etapas_realizadas' => count($etapas),
            ],
            'premiacao' => self::premiacao($torneio, $ranking),
            'peso' => $ranking['peso'],
            'quantidade' => $ranking['quantidade'],
            'maior_peixe' => $ranking['maior_peixe'],
            'premiados' => $ranking['maior_peixe_premiados'],
            'pescadores' => $pescadores,
            'etapas' => $etapas,
            'pesagens' => $pesagens,
            'ocorrencias' => $ocorrencias,
        ];
    }

    /**
     * Cada prêmio cadastrado e quem está levando (ou levou) ele.
     *
     * @return array<int, array{categoria:string, colocacao:int, premio:string, vencedor:?string, detalhe:?string}>
     */
    private static function premiacao(Torneio $torneio, array $ranking): array
    {
        $linhas = [];

        foreach (TorneioPremio::where('torneio_id', $torneio->id)->orderByRaw("case categoria when 'peso' then 0 when 'quantidade' then 1 else 2 end")->orderBy('colocacao')->get() as $premio) {
            $vencedor = null;
            $detalhe = null;

            if ($premio->categoria === 'maior_peixe') {
                $p = collect($ranking['maior_peixe_premiados'])->firstWhere('colocacao', $premio->colocacao);
                if ($p) {
                    $vencedor = $p['pescador'].($p['equipe'] ? " ({$p['equipe']})" : '');
                    $detalhe = trim(($p['peixe'] ?? 'Peixe').' de '.Peso::formatar($p['peso_g']));
                }
            } else {
                $l = $ranking[$premio->categoria][$premio->colocacao - 1] ?? null;
                if ($l) {
                    $vencedor = $l['nome'];
                    $detalhe = $premio->categoria === 'peso'
                        ? Peso::formatar($l['peso_g'])
                        : $l['qtd'].' '.($l['qtd'] === 1 ? 'peixe' : 'peixes');
                }
            }

            $linhas[] = [
                'categoria' => TorneioPremio::CATEGORIAS[$premio->categoria] ?? $premio->categoria,
                'colocacao' => $premio->colocacao,
                'premio' => $premio->descricao,
                'vencedor' => $vencedor,
                'detalhe' => $detalhe,
            ];
        }

        return $linhas;
    }
}
