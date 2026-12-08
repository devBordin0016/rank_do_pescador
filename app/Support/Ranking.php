<?php

namespace App\Support;

use App\Models\Torneio;
use App\Models\TorneioCaptura;
use App\Models\TorneioInscricao;
use App\Models\TorneioPremio;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Calcula os 3 rankings do torneio a partir das pesagens válidas.
 *
 *  - peso:        maior peso total (desempate: maior peixe dentro da somatória)
 *  - quantidade:  mais peixes (desempate: maior peso total)
 *  - maior_peixe: os maiores peixes do torneio, um por linha (o recorde absoluto)
 *  - maior_peixe_premiados: quem leva cada prêmio de maior peixe (pode pular quem
 *    está no pódio do peso, se o torneio tiver essa regra ligada)
 *
 * Individual: cada linha é um pescador. Equipes: cada linha é uma equipe.
 * Pescador que desistiu sai do ranking, e o peso dele não soma para a equipe.
 *
 * Ranking parcial (A8): com $ateEtapa, conta só os peixes pesados até aquela etapa
 * (acumulado). Quem desistiu DEPOIS do fim daquela etapa ainda aparece nele, porque
 * naquele momento estava no torneio. Correções e cancelamentos valem sempre (o dado certo).
 */
class Ranking
{
    /** Por quanto tempo, no máximo, o mesmo ranking é reaproveitado (rede de segurança) */
    public const SEGUNDOS_EM_CACHE = 10;

    /**
     * Ranking para as telas (TV, link público): calcula uma vez e entrega o mesmo
     * resultado para todos que pedirem em seguida. Qualquer pesagem, correção,
     * desistência, prêmio ou etapa alterada descarta o resultado guardado na hora
     * (ver invalidar(), chamado pelos models).
     *
     * @return array<string, mixed> o mesmo formato de calcular()
     */
    public static function obter(Torneio $torneio, ?int $ateEtapa = null): array
    {
        $chave = sprintf('ranking:%d:v%d:%s', $torneio->id, self::versao($torneio->id), $ateEtapa ?? 'agora');

        return Cache::remember($chave, self::SEGUNDOS_EM_CACHE, fn () => self::calcular($torneio, ateEtapa: $ateEtapa));
    }

    /**
     * Posição de cada linha do ranking de peso no fim da etapa anterior, para as setas
     * de subiu/desceu das telas. Vazio quando não há etapa anterior ou o torneio acabou.
     *
     * @param  int|null  $ateEtapa  etapa que a tela está mostrando (null = agora)
     * @return array<string, int> [chave da linha => posição]
     */
    public static function posicoesNaEtapaAnterior(Torneio $torneio, ?int $ateEtapa = null): array
    {
        $etapaBase = $ateEtapa ?? (int) $torneio->tempo_atual;

        if (! $torneio->isEmAndamento() || $etapaBase < 2) {
            return [];
        }

        return array_column(self::obter($torneio, $etapaBase - 1)['peso'], 'posicao', 'chave');
    }

    /**
     * Quanto saiu do lago: peso e quantidade de peixes de cada etapa e do torneio todo.
     * Mesma regra do ranking de agora: não conta pesagem cancelada nem peixe de quem desistiu.
     *
     * @return array{etapas: array<int, array{peso_g:int, qtd:int}>, peso_g:int, qtd:int}
     */
    public static function totaisPorEtapa(Torneio $torneio): array
    {
        $porEtapa = TorneioCaptura::query()
            ->validas()
            ->where('torneio_id', $torneio->id)
            ->whereHas('inscricao', fn ($q) => $q->where('situacao', 'ativo'))
            ->selectRaw('tempo, sum(peso_gramas) as peso_g, count(*) as qtd')
            ->groupBy('tempo')
            ->get()
            ->keyBy('tempo');

        $etapas = [];
        for ($n = 1; $n <= $torneio->qtd_tempos; $n++) {
            $etapas[$n] = [
                'peso_g' => (int) ($porEtapa[$n]->peso_g ?? 0),
                'qtd' => (int) ($porEtapa[$n]->qtd ?? 0),
            ];
        }

        return [
            'etapas' => $etapas,
            'peso_g' => array_sum(array_column($etapas, 'peso_g')),
            'qtd' => array_sum(array_column($etapas, 'qtd')),
        ];
    }

    /** Descarta os rankings guardados deste torneio (todas as etapas) */
    public static function invalidar(?int $torneioId): void
    {
        if (! $torneioId) {
            return;
        }

        // Trocar a versão faz as chaves antigas pararem de ser usadas (elas expiram sozinhas)
        Cache::forever(self::chaveVersao($torneioId), self::versao($torneioId) + 1);
    }

    private static function versao(int $torneioId): int
    {
        return (int) Cache::get(self::chaveVersao($torneioId), 0);
    }

    private static function chaveVersao(int $torneioId): string
    {
        return "ranking:{$torneioId}:versao";
    }

    /**
     * @param  int|null  $ateEtapa  null = agora (todas as etapas)
     * @return array{
     *   ate_etapa: int|null,
     *   peso: array<int, array>,
     *   quantidade: array<int, array>,
     *   maior_peixe: array<int, array>,
     *   maior_peixe_premiados: array<int, array>,
     *   por_inscricao: array<int, array{peso_g:int, qtd:int, maior_g:int}>,
     *   premios: array<string, array<int, string>>
     * }
     */
    public static function calcular(Torneio $torneio, int $limiteMaiores = 10, ?int $ateEtapa = null): array
    {
        $inscricoes = TorneioInscricao::with(['pescador', 'equipe'])
            ->where('torneio_id', $torneio->id)
            ->get()
            ->keyBy('id');

        // Até quando vale a foto do ranking: fim da etapa pedida (ou agora)
        $momento = self::fimDaEtapa($torneio, $ateEtapa);
        $estavaAtivo = fn (TorneioInscricao $ins) => self::estavaNoTorneio($ins, $momento);

        $capturas = TorneioCaptura::with('peixe')
            ->where('torneio_id', $torneio->id)
            ->validas()
            ->when($ateEtapa, fn ($q) => $q->where('tempo', '<=', $ateEtapa))
            ->orderBy('id')
            ->get()
            ->filter(fn ($c) => isset($inscricoes[$c->inscricao_id]) && $estavaAtivo($inscricoes[$c->inscricao_id]));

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
        $ativos = $inscricoes->filter($estavaAtivo);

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
                        'chave' => 'i'.$ins->id,
                        'nome' => $ins->pescador->nome_exibicao,
                        'foto_url' => $ins->pescador->foto_url,
                        'iniciais_de' => $ins->pescador->nome,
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
                    'sub' => $ins->pescador->apelido ? $ins->pescador->nome : ($ins->pescador->cidade ?: ''),
                    'foto_url' => $ins->pescador->foto_url,
                    'iniciais_de' => $ins->pescador->nome,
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
                'sub' => ($torneio->isEquipe() ? $ins->pescador->nome_exibicao.' · ' : '').($c->peixe?->nome ?? 'Peixe')." · Etapa {$c->tempo}".($c->raia ? ", raia {$c->raia}" : ''),
                'foto_url' => $c->peixe?->foto_url,
                'iniciais_de' => $c->peixe?->nome ?? 'Peixe',
                'peixe' => $c->peixe?->nome,
                'pescador' => $ins->pescador->nome_exibicao,
                'pescador_foto_url' => $ins->pescador->foto_url,
                'equipe' => $ins->equipe?->nome,
                'etapa' => $c->tempo,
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

        $porPeso = self::numerar($porPeso);

        return [
            'ate_etapa' => $ateEtapa,
            'peso' => $porPeso,
            'quantidade' => self::numerar($porQtd),
            'maior_peixe' => self::numerar($maiores),
            'maior_peixe_premiados' => self::premiadosMaiorPeixe($torneio, $capturas, $inscricoes, $porPeso, $premios['maior_peixe']),
            'por_inscricao' => $porInscricao,
            'premios' => $premios,
        ];
    }

    /**
     * Quem leva cada prêmio de maior peixe.
     *
     *  - O prêmio é individual: vai para o pescador que pegou o peixe (mesmo em equipe).
     *  - Cada pescador leva no máximo uma colocação (vale o maior peixe dele).
     *  - Empate de peso: leva quem pesou primeiro.
     *  - Regra opcional (maior_peixe_exclui_podio = N): quem está entre os N primeiros
     *    do ranking de peso (a equipe dele, em torneio de equipes) é pulado.
     *
     * Sem prêmio cadastrado, ainda calcula a 1ª colocação (o "maior peixe que vale prêmio").
     *
     * @param  array<int, array>  $porPeso  ranking de peso já numerado
     * @param  array<int, string>  $premiosMaiorPeixe  [colocação => descrição]
     * @return array<int, array{colocacao:int, premio:?string, captura_id:int, inscricao_id:int, pescador:string, equipe:?string, peixe:?string, foto_url:?string, peso_g:int, tempo:int, raia:?int}>
     */
    private static function premiadosMaiorPeixe(Torneio $torneio, Collection $capturas, Collection $inscricoes, array $porPeso, array $premiosMaiorPeixe): array
    {
        $podio = (int) $torneio->maior_peixe_exclui_podio;

        $posicaoNoPeso = [];
        foreach ($porPeso as $linha) {
            foreach ($linha['inscricao_ids'] as $inscricaoId) {
                $posicaoNoPeso[$inscricaoId] = $linha['posicao'];
            }
        }

        $vagas = max(1, count($premiosMaiorPeixe));
        $premiados = [];
        $jaPremiados = [];

        foreach ($capturas->sortBy([['peso_gramas', 'desc'], ['id', 'asc']]) as $c) {
            if (count($premiados) >= $vagas) {
                break;
            }
            if (isset($jaPremiados[$c->inscricao_id])) {
                continue;
            }
            if ($podio > 0 && ($posicaoNoPeso[$c->inscricao_id] ?? PHP_INT_MAX) <= $podio) {
                continue;
            }

            $jaPremiados[$c->inscricao_id] = true;
            $ins = $inscricoes[$c->inscricao_id];
            $colocacao = count($premiados) + 1;

            $premiados[] = [
                'colocacao' => $colocacao,
                'premio' => $premiosMaiorPeixe[$colocacao] ?? null,
                'captura_id' => $c->id,
                'inscricao_id' => $ins->id,
                'pescador' => $ins->pescador->nome_exibicao,
                'equipe' => $ins->equipe?->nome,
                'peixe' => $c->peixe?->nome,
                'foto_url' => $c->peixe?->foto_url,
                'peso_g' => $c->peso_gramas,
                'tempo' => $c->tempo,
                'raia' => $c->raia,
            ];
        }

        return $premiados;
    }

    /**
     * Extrato peixe a peixe de uma linha do ranking (equipe ou pescador), em ordem de pesagem,
     * com o total acumulado depois de cada peixe e o subtotal de cada etapa.
     *
     * @param  string  $chave  a "chave" da linha no ranking: "e{equipe_id}" ou "i{inscricao_id}"
     * @return array{
     *   peixes: array<int, array{captura_id:int, hora:string, pescador:string, peixe:?string, peso_g:int, etapa:int, raia:?int, acumulado_g:int}>,
     *   por_etapa: array<int, int>,
     *   total_g: int,
     *   qtd: int
     * }
     */
    public static function extrato(Torneio $torneio, string $chave, ?int $ateEtapa = null): array
    {
        $id = (int) substr($chave, 1);
        $inscricaoIds = str_starts_with($chave, 'e')
            ? TorneioInscricao::where('torneio_id', $torneio->id)->where('equipe_id', $id)->pluck('id')
            : collect([$id]);

        // Mesma regra do ranking: o peso de quem desistiu (antes do momento) não entra
        $momento = self::fimDaEtapa($torneio, $ateEtapa);

        $capturas = TorneioCaptura::with(['peixe', 'inscricao.pescador'])
            ->where('torneio_id', $torneio->id)
            ->whereIn('inscricao_id', $inscricaoIds)
            ->validas()
            ->when($ateEtapa, fn ($q) => $q->where('tempo', '<=', $ateEtapa))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->filter(fn ($c) => self::estavaNoTorneio($c->inscricao, $momento));

        $acumulado = 0;
        $porEtapa = [];
        $peixes = [];

        foreach ($capturas as $c) {
            $acumulado += $c->peso_gramas;
            $porEtapa[$c->tempo] = ($porEtapa[$c->tempo] ?? 0) + $c->peso_gramas;
            $peixes[] = [
                'captura_id' => $c->id,
                'hora' => $c->created_at->format('H:i'),
                'pescador' => $c->inscricao->pescador->nome_exibicao,
                'peixe' => $c->peixe?->nome,
                'peso_g' => $c->peso_gramas,
                'etapa' => $c->tempo,
                'raia' => $c->raia,
                'acumulado_g' => $acumulado,
            ];
        }

        ksort($porEtapa);

        return [
            'peixes' => $peixes,
            'por_etapa' => $porEtapa,
            'total_g' => $acumulado,
            'qtd' => count($peixes),
        ];
    }

    /** Hora em que a etapa terminou (null = ranking de agora, ou etapa ainda não iniciada) */
    private static function fimDaEtapa(Torneio $torneio, ?int $etapa): ?CarbonInterface
    {
        return $etapa ? $torneio->etapas()->where('numero', $etapa)->first()?->termina_em : null;
    }

    /**
     * O pescador estava no torneio naquele momento?
     * Sem momento (ranking de agora): só quem não desistiu.
     * Com momento (fim de uma etapa): também quem desistiu depois dele.
     */
    private static function estavaNoTorneio(TorneioInscricao $inscricao, ?CarbonInterface $momento): bool
    {
        return $inscricao->isAtivo()
            || ($momento && $inscricao->desistiu_em && $inscricao->desistiu_em->greaterThan($momento));
    }

    private static function numerar(array $linhas): array
    {
        foreach ($linhas as $i => &$l) {
            $l['posicao'] = $i + 1;
        }

        return $linhas;
    }
}
