<?php

namespace App\Models;

use App\Concerns\InvalidaRanking;
use App\Enums\Modalidade;
use App\Enums\StatusTorneio;
use Carbon\CarbonInterface;
use Database\Factories\TorneioFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Nas telas, cada período de pesca se chama "Etapa". No banco o nome continua "tempo"
 * (qtd_tempos, tempo_atual, torneio_capturas.tempo, torneio_raias.tempo).
 *
 * @property int $id
 * @property string $nome
 * @property Carbon $data
 * @property string $hora_inicio horário previsto, só para a prévia ("08:00:00")
 * @property int $qtd_raias
 * @property int $qtd_tempos quantidade de etapas
 * @property int $duracao_tempo_min duração de cada etapa, em minutos
 * @property int|null $almoco_apos_etapa almoço depois desta etapa (null = sem almoço)
 * @property int|null $almoco_duracao_min duração prevista do almoço (só para a prévia)
 * @property int|null $maior_peixe_exclui_podio quem fica entre os N primeiros do peso não leva maior peixe (null = regra desligada)
 * @property Modalidade $modalidade
 * @property int|null $pescadores_por_equipe
 * @property StatusTorneio $status
 * @property int|null $tempo_atual última etapa iniciada (null = nenhuma ainda)
 * @property string|null $link_publico_token código do link público do ranking (null = desativado)
 */
#[Fillable([
    'nome', 'data', 'hora_inicio', 'qtd_raias', 'qtd_tempos', 'duracao_tempo_min',
    'almoco_apos_etapa', 'almoco_duracao_min', 'maior_peixe_exclui_podio',
    'modalidade', 'pescadores_por_equipe', 'status', 'iniciado_em', 'encerrado_em', 'criado_por',
    'tempo_atual', 'link_publico_token',
])]
class Torneio extends Model
{
    /** @use HasFactory<TorneioFactory> */
    use HasFactory, InvalidaRanking;

    /** O ranking guardado em cache é deste próprio torneio */
    public function torneioIdDoRanking(): ?int
    {
        return $this->id;
    }

    protected $table = 'torneios';

    /** Cache da etapa atual dentro da mesma requisição */
    private ?TorneioEtapa $etapaAtualCache = null;

    protected function casts(): array
    {
        return [
            'data' => 'date',
            'modalidade' => Modalidade::class,
            'status' => StatusTorneio::class,
            'iniciado_em' => 'datetime',
            'encerrado_em' => 'datetime',
            'qtd_raias' => 'integer',
            'qtd_tempos' => 'integer',
            'duracao_tempo_min' => 'integer',
            'almoco_apos_etapa' => 'integer',
            'almoco_duracao_min' => 'integer',
            'maior_peixe_exclui_podio' => 'integer',
            'tempo_atual' => 'integer',
        ];
    }

    /** O torneio em andamento (só existe um por vez), ou null */
    public static function emAndamento(): ?self
    {
        return self::where('status', StatusTorneio::EmAndamento)->latest('iniciado_em')->first();
    }

    // ---------------- Link público do ranking ----------------
    //
    // Nasce ao iniciar o torneio, continua valendo depois de encerrar (resultado final)
    // e só para de funcionar quando o admin desativa.

    /** Código novo, difícil de adivinhar, para o link /ao-vivo/{código} */
    public static function novoCodigoLinkPublico(): string
    {
        return Str::random(32);
    }

    /** Torneio do link público, ou null se o código não existe ou foi desativado */
    public static function doLinkPublico(string $codigo): ?self
    {
        return self::where('link_publico_token', $codigo)
            ->where('status', '!=', StatusTorneio::Rascunho)
            ->first();
    }

    public function temLinkPublico(): bool
    {
        return filled($this->link_publico_token) && ! $this->isRascunho();
    }

    public function desativarLinkPublico(): void
    {
        $this->update(['link_publico_token' => null]);
    }

    // ---------------- Relações ----------------

    public function inscricoes(): HasMany
    {
        return $this->hasMany(TorneioInscricao::class);
    }

    public function equipes(): HasMany
    {
        return $this->hasMany(TorneioEquipe::class)->orderBy('ordem');
    }

    public function raias(): HasMany
    {
        return $this->hasMany(TorneioRaia::class);
    }

    public function capturas(): HasMany
    {
        return $this->hasMany(TorneioCaptura::class);
    }

    public function premios(): HasMany
    {
        return $this->hasMany(TorneioPremio::class)->orderBy('categoria')->orderBy('colocacao');
    }

    /** Etapas já iniciadas, com a hora real de início e término */
    public function etapas(): HasMany
    {
        return $this->hasMany(TorneioEtapa::class)->orderBy('numero');
    }

    // ---------------- Regras ----------------

    public function isEquipe(): bool
    {
        return $this->modalidade === Modalidade::Equipe;
    }

    /**
     * Quantos pescadores cabem no torneio.
     * Individual: 1 pescador por raia. Equipes: 1 equipe por raia (a equipe pesca junta).
     */
    public function vagas(): int
    {
        return $this->isEquipe()
            ? $this->qtd_raias * max(1, (int) $this->pescadores_por_equipe)
            : $this->qtd_raias;
    }

    public function isRascunho(): bool
    {
        return $this->status === StatusTorneio::Rascunho;
    }

    public function isEmAndamento(): bool
    {
        return $this->status === StatusTorneio::EmAndamento;
    }

    public function isEncerrado(): bool
    {
        return $this->status === StatusTorneio::Encerrado;
    }

    // ---------------- Relógio das etapas (comandado pelo operador) ----------------
    //
    // Situações de um torneio em andamento:
    //   aguardando a Etapa 1  → ninguém clicou em "Iniciar Etapa 1" ainda
    //   etapa rodando         → relógio contando até termina_em
    //   intervalo             → a etapa terminou e a próxima ainda não foi iniciada (troca de raia ou almoço)
    //   etapas encerradas     → a última etapa terminou; falta encerrar o torneio
    //
    // A pesagem continua liberada no intervalo e conta para a etapa que acabou (tempo_atual).

    /** Última etapa iniciada (rodando ou já terminada), ou null */
    public function etapaAtual(): ?TorneioEtapa
    {
        if (! $this->tempo_atual) {
            return null;
        }

        if ($this->etapaAtualCache?->numero !== $this->tempo_atual) {
            $this->etapaAtualCache = $this->etapas()->where('numero', $this->tempo_atual)->first();
        }

        return $this->etapaAtualCache;
    }

    public function aguardandoEtapa1(): bool
    {
        return $this->isEmAndamento() && ! $this->tempo_atual;
    }

    public function etapaRodando(): bool
    {
        return $this->isEmAndamento() && (bool) $this->etapaAtual()?->isEmAndamento();
    }

    public function emIntervalo(): bool
    {
        return $this->isEmAndamento()
            && $this->tempo_atual
            && $this->tempo_atual < $this->qtd_tempos
            && ! $this->etapaRodando();
    }

    /** O intervalo atual é o do almoço */
    public function emAlmoco(): bool
    {
        return $this->emIntervalo() && $this->almoco_apos_etapa === $this->tempo_atual;
    }

    /** Todas as etapas terminaram (aguardando encerrar o torneio) */
    public function etapasEncerradas(): bool
    {
        return $this->isEmAndamento()
            && $this->tempo_atual >= $this->qtd_tempos
            && ! $this->etapaRodando();
    }

    /** Número da próxima etapa a iniciar, ou null se já foram todas */
    public function proximaEtapa(): ?int
    {
        $proxima = ((int) $this->tempo_atual) + 1;

        return $proxima <= $this->qtd_tempos ? $proxima : null;
    }

    /** Término da etapa atual (já com prorrogações) */
    public function fimEtapaAtual(): ?CarbonInterface
    {
        return $this->etapaAtual()?->termina_em;
    }

    /** Segundos até o fim da etapa atual (0 se já acabou) */
    public function segundosRestantes(): int
    {
        $fim = $this->fimEtapaAtual();

        return $fim ? max(0, (int) now()->diffInSeconds($fim, false)) : 0;
    }

    /**
     * Inicia a etapa $numero na hora do clique.
     * Recebe o número esperado para que dois cliques juntos (ou dois operadores)
     * não pulem etapa: o segundo clique encontra a etapa já iniciada e é ignorado.
     *
     * @return string|null Motivo de não ter iniciado, ou null se iniciou
     */
    public function iniciarEtapa(int $numero, ?int $userId = null): ?string
    {
        return $this->comTravamento(function (self $t) use ($numero, $userId) {
            if (! $t->isEmAndamento()) {
                return 'O torneio não está em andamento.';
            }
            if ($numero !== $t->proximaEtapa()) {
                return "A Etapa {$numero} já foi iniciada.";
            }
            if ($t->etapaRodando()) {
                return "A Etapa {$t->tempo_atual} ainda está rodando. Encerre-a antes de iniciar a próxima.";
            }

            $agora = now();
            $t->etapas()->create([
                'numero' => $numero,
                'iniciada_em' => $agora,
                'termina_em' => $agora->copy()->addMinutes($t->duracao_tempo_min),
                'iniciada_por' => $userId,
            ]);
            $t->update(['tempo_atual' => $numero]);

            return null;
        });
    }

    /**
     * Prorroga a etapa que está rodando (+5 min, +10 min...).
     *
     * @return string|null Motivo de não ter prorrogado, ou null se deu certo
     */
    public function prorrogarEtapa(int $minutos): ?string
    {
        return $this->comTravamento(function (self $t) use ($minutos) {
            if (! $t->etapaRodando()) {
                return 'Nenhuma etapa está rodando agora.';
            }

            $etapa = $t->etapaAtual();
            $etapa->update(['termina_em' => $etapa->termina_em->copy()->addMinutes($minutos)]);

            return null;
        });
    }

    /**
     * Encerra agora a etapa que está rodando (o organizador apitou antes do relógio).
     *
     * @return string|null Motivo de não ter encerrado, ou null se deu certo
     */
    public function encerrarEtapaAgora(): ?string
    {
        return $this->comTravamento(function (self $t) {
            if (! $t->etapaRodando()) {
                return 'Nenhuma etapa está rodando agora.';
            }

            $t->etapaAtual()->update(['termina_em' => now()]);

            return null;
        });
    }

    /**
     * Corrige o horário real de início e de término da etapa atual
     * (ex.: começou 08:20 mas clicaram 08:23; ou apitaram 09:42 e não 09:40).
     * Término no futuro faz a etapa voltar a rodar até lá.
     *
     * @return string|null Motivo de não ter ajustado, ou null se deu certo
     */
    public function ajustarHorariosEtapa(CarbonInterface $inicio, CarbonInterface $termino): ?string
    {
        return $this->comTravamento(function (self $t) use ($inicio, $termino) {
            $etapa = $t->etapaAtual();

            if (! $t->isEmAndamento() || ! $etapa) {
                return 'Nenhuma etapa foi iniciada ainda.';
            }
            if ($inicio->isFuture()) {
                return 'O início não pode ser depois de agora.';
            }
            if ($termino->lessThanOrEqualTo($inicio)) {
                return 'O término precisa ser depois do início.';
            }

            $anterior = $t->etapas()->where('numero', $etapa->numero - 1)->first();
            if ($anterior && $inicio->lessThan($anterior->termina_em)) {
                return "O início não pode ser antes do término da Etapa {$anterior->numero} ({$anterior->termina_em->format('H:i')}).";
            }

            $etapa->update(['iniciada_em' => $inicio, 'termina_em' => $termino]);

            return null;
        });
    }

    /**
     * Roda a alteração do relógio com o torneio travado no banco,
     * para dois operadores não alterarem ao mesmo tempo.
     *
     * @param  callable(self): (string|null)  $alteracao
     */
    private function comTravamento(callable $alteracao): ?string
    {
        $erro = DB::transaction(function () use ($alteracao) {
            $travado = self::whereKey($this->id)->lockForUpdate()->firstOrFail();

            return $alteracao($travado);
        });

        // Recarrega este objeto com o que ficou gravado
        $this->refresh();
        $this->etapaAtualCache = null;

        return $erro;
    }

    public function nomeModalidade(): string
    {
        return $this->isEquipe()
            ? Modalidade::nomeDoTamanho($this->pescadores_por_equipe)
            : Modalidade::Individual->label();
    }

    /**
     * Previsão das etapas com início e fim (o horário real é o do clique em "Iniciar Etapa").
     *
     * @return array<int, array{numero:int, inicio:string, fim:string, almoco_depois:bool}>
     */
    public function tempos(): array
    {
        return self::calcularTempos(
            substr((string) $this->hora_inicio, 0, 5),
            $this->qtd_tempos,
            $this->duracao_tempo_min,
            $this->almoco_apos_etapa,
            (int) $this->almoco_duracao_min,
        );
    }

    /**
     * Calcula a previsão das etapas a partir do horário previsto, quantidade, duração e almoço.
     * Ex.: ('08:00', 4, 100, 2, 70) => 08:00–09:40, 09:40–11:20, [almoço], 12:30–14:10, 14:10–15:50
     *
     * @return array<int, array{numero:int, inicio:string, fim:string, almoco_depois:bool}>
     */
    public static function calcularTempos(string $horaInicio, int $quantidade, int $duracaoMin, ?int $almocoApos = null, int $almocoMin = 0): array
    {
        if (! preg_match('/^\d{2}:\d{2}$/', $horaInicio) || $quantidade < 1 || $duracaoMin < 1) {
            return [];
        }

        $inicio = Carbon::createFromFormat('H:i', $horaInicio);
        $tempos = [];

        for ($i = 1; $i <= min($quantidade, 50); $i++) {
            $fim = $inicio->copy()->addMinutes($duracaoMin);
            $almocoDepois = $almocoApos === $i && $i < $quantidade;
            $tempos[] = [
                'numero' => $i,
                'inicio' => $inicio->format('H:i'),
                'fim' => $fim->format('H:i'),
                'almoco_depois' => $almocoDepois,
            ];
            $inicio = $almocoDepois ? $fim->copy()->addMinutes(max(0, $almocoMin)) : $fim;
        }

        return $tempos;
    }
}
