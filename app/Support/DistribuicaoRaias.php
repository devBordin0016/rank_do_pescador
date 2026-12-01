<?php

namespace App\Support;

use App\Models\Torneio;
use App\Models\TorneioInscricao;
use App\Models\TorneioRaia;
use Illuminate\Support\Facades\DB;

/**
 * Distribuição das raias de um torneio em cada etapa.
 *
 * O "dono" da raia depende da modalidade:
 *  - individual: cada inscrição (pescador) tem a sua raia
 *  - equipes:    a equipe inteira pesca junta numa raia e troca de raia junta
 *
 * O sorteio usa todas as raias cadastradas no torneio, inclusive as que vão sobrar vazias.
 */
class DistribuicaoRaias
{
    public function __construct(private Torneio $torneio) {}

    /** Coluna de torneio_raias que guarda o dono: equipe_id ou inscricao_id */
    public function coluna(): string
    {
        return $this->torneio->isEquipe() ? 'equipe_id' : 'inscricao_id';
    }

    /**
     * Ids dos donos de raia (equipes ou inscrições), na ordem do cadastro.
     *
     * @return array<int, int>
     */
    public function donos(): array
    {
        $query = $this->torneio->isEquipe()
            ? $this->torneio->equipes()
            : $this->torneio->inscricoes()->orderBy('id');

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function pertence(int $donoId): bool
    {
        return in_array($donoId, $this->donos(), true);
    }

    /**
     * Grade: [dono_id => [etapa => raia]]
     *
     * @return array<int, array<int, int>>
     */
    public function grade(): array
    {
        $grade = [];
        $coluna = $this->coluna();

        foreach (TorneioRaia::where('torneio_id', $this->torneio->id)->whereNotNull($coluna)->get() as $r) {
            $grade[$r->{$coluna}][$r->tempo] = $r->raia;
        }

        return $grade;
    }

    /** Quantas casas da grade ainda estão sem raia */
    public function pendentes(): int
    {
        $preenchidas = collect($this->grade())->sum(fn (array $etapas) => count($etapas));

        return max(0, count($this->donos()) * $this->torneio->qtd_tempos - $preenchidas);
    }

    /**
     * Coloca o dono na raia naquela etapa. Se a raia já for de outro dono, os dois TROCAM;
     * se este dono ainda não tinha raia na etapa, o outro fica sem raia.
     *
     * @return array{ocupante: int|null, trocou: bool}
     */
    public function definir(int $donoId, int $etapa, int $raia): array
    {
        $coluna = $this->coluna();
        $atual = $this->raiaDoDono($donoId, $etapa);

        if ($atual && $atual->raia === $raia) {
            return ['ocupante' => null, 'trocou' => false];
        }

        $ocupante = TorneioRaia::where('torneio_id', $this->torneio->id)
            ->where('tempo', $etapa)->where('raia', $raia)->first();

        DB::transaction(function () use ($donoId, $etapa, $raia, $atual, $ocupante, $coluna) {
            $raiaAntiga = $atual?->raia;
            $atual?->delete();

            if ($ocupante && $raiaAntiga) {
                $ocupante->update(['raia' => $raiaAntiga]);
            } elseif ($ocupante) {
                $ocupante->delete();
            }

            TorneioRaia::create([
                'torneio_id' => $this->torneio->id,
                $coluna => $donoId,
                'tempo' => $etapa,
                'raia' => $raia,
            ]);
        });

        return [
            'ocupante' => $ocupante?->{$coluna},
            'trocou' => (bool) ($ocupante && $atual),
        ];
    }

    /** Tira a raia do dono naquela etapa */
    public function remover(int $donoId, int $etapa): void
    {
        $this->raiaDoDono($donoId, $etapa)?->delete();
    }

    /**
     * Sorteia as raias de todos os donos em todas as etapas,
     * tentando não repetir a mesma raia para o mesmo dono.
     */
    public function sortearTodos(): void
    {
        $donos = $this->donos();
        $raias = range(1, $this->torneio->qtd_raias);
        $coluna = $this->coluna();
        $usadas = [];   // dono => raias que já teve
        $linhas = [];

        for ($etapa = 1; $etapa <= $this->torneio->qtd_tempos; $etapa++) {
            $melhor = null;
            $menosRepeticoes = PHP_INT_MAX;

            for ($tentativa = 0; $tentativa < 60; $tentativa++) {
                $embaralhadas = $raias;
                shuffle($embaralhadas);
                $repeticoes = 0;
                foreach ($donos as $i => $dono) {
                    if (in_array($embaralhadas[$i], $usadas[$dono] ?? [], true)) {
                        $repeticoes++;
                    }
                }
                if ($repeticoes < $menosRepeticoes) {
                    $melhor = $embaralhadas;
                    $menosRepeticoes = $repeticoes;
                }
                if ($repeticoes === 0) {
                    break;
                }
            }

            foreach ($donos as $i => $dono) {
                $usadas[$dono][] = $melhor[$i];
                $linhas[] = $this->linha($coluna, $dono, $etapa, $melhor[$i]);
            }
        }

        DB::transaction(function () use ($linhas) {
            $this->torneio->raias()->delete();
            foreach (array_chunk($linhas, 500) as $lote) {
                TorneioRaia::insert($lote);
            }
        });
    }

    /** Sorteia só um dono, em todas as etapas, usando as raias livres */
    public function sortearDono(int $donoId): void
    {
        $coluna = $this->coluna();

        DB::transaction(function () use ($donoId, $coluna) {
            TorneioRaia::where('torneio_id', $this->torneio->id)->where($coluna, $donoId)->delete();
            $jaTeve = [];

            for ($etapa = 1; $etapa <= $this->torneio->qtd_tempos; $etapa++) {
                $ocupadas = TorneioRaia::where('torneio_id', $this->torneio->id)->where('tempo', $etapa)->pluck('raia')->all();
                $livres = array_values(array_diff(range(1, $this->torneio->qtd_raias), $ocupadas));
                $opcoes = array_values(array_diff($livres, $jaTeve)) ?: $livres;

                if ($opcoes) {
                    $raia = $opcoes[array_rand($opcoes)];
                } else {
                    // Todas ocupadas: toma a raia de outro dono, que fica pendente na grade
                    $outro = TorneioRaia::where('torneio_id', $this->torneio->id)->where('tempo', $etapa)->inRandomOrder()->first();
                    if (! $outro) {
                        continue;
                    }
                    $raia = $outro->raia;
                    $outro->delete();
                }

                $jaTeve[] = $raia;
                TorneioRaia::create($this->linha($coluna, $donoId, $etapa, $raia, comDatas: false));
            }
        });
    }

    /**
     * Raia fixa: copia a Etapa 1 para todas as outras.
     *
     * @return bool false se a Etapa 1 ainda estiver vazia
     */
    public function repetirEtapa1(): bool
    {
        $coluna = $this->coluna();
        $etapa1 = TorneioRaia::where('torneio_id', $this->torneio->id)->where('tempo', 1)->whereNotNull($coluna)->get();

        if ($etapa1->isEmpty()) {
            return false;
        }

        DB::transaction(function () use ($etapa1, $coluna) {
            TorneioRaia::where('torneio_id', $this->torneio->id)->where('tempo', '>', 1)->delete();
            $linhas = [];
            for ($etapa = 2; $etapa <= $this->torneio->qtd_tempos; $etapa++) {
                foreach ($etapa1 as $r) {
                    $linhas[] = $this->linha($coluna, $r->{$coluna}, $etapa, $r->raia);
                }
            }
            foreach (array_chunk($linhas, 500) as $lote) {
                TorneioRaia::insert($lote);
            }
        });

        return true;
    }

    public function limpar(): void
    {
        $this->torneio->raias()->delete();
    }

    /** Raia de um pescador na etapa (no torneio em equipes, é a raia da equipe dele) */
    public function raiaDoPescador(TorneioInscricao $inscricao, ?int $etapa): ?int
    {
        if (! $etapa) {
            return null;
        }

        $donoId = $this->torneio->isEquipe() ? $inscricao->equipe_id : $inscricao->id;

        return $donoId ? $this->raiaDoDono($donoId, $etapa)?->raia : null;
    }

    /** Quem está na raia naquela etapa (equipe ou inscrição) */
    public function naRaia(int $etapa, int $raia): ?TorneioRaia
    {
        return TorneioRaia::where('torneio_id', $this->torneio->id)
            ->where('tempo', $etapa)->where('raia', $raia)
            ->whereNotNull($this->coluna())
            ->first();
    }

    private function raiaDoDono(int $donoId, int $etapa): ?TorneioRaia
    {
        return TorneioRaia::where('torneio_id', $this->torneio->id)
            ->where($this->coluna(), $donoId)->where('tempo', $etapa)->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function linha(string $coluna, int $donoId, int $etapa, int $raia, bool $comDatas = true): array
    {
        $linha = [
            'torneio_id' => $this->torneio->id,
            'inscricao_id' => $coluna === 'inscricao_id' ? $donoId : null,
            'equipe_id' => $coluna === 'equipe_id' ? $donoId : null,
            'tempo' => $etapa,
            'raia' => $raia,
        ];

        return $comDatas ? $linha + ['created_at' => now(), 'updated_at' => now()] : $linha;
    }
}
