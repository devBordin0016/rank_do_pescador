<?php

namespace App\Models;

use App\Enums\Modalidade;
use App\Enums\StatusTorneio;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $nome
 * @property Carbon $data
 * @property string $hora_inicio            "08:00:00"
 * @property int $qtd_raias
 * @property int $qtd_tempos
 * @property int $duracao_tempo_min
 * @property Modalidade $modalidade
 * @property int|null $pescadores_por_equipe
 * @property StatusTorneio $status
 * @property int|null $tempo_atual
 * @property Carbon|null $tempo_atual_inicio
 */
#[Fillable([
    'nome', 'data', 'hora_inicio', 'qtd_raias', 'qtd_tempos', 'duracao_tempo_min',
    'modalidade', 'pescadores_por_equipe', 'status', 'iniciado_em', 'encerrado_em', 'criado_por',
    'tempo_atual', 'tempo_atual_inicio',
])]
class Torneio extends Model
{
    protected $table = 'torneios';

    protected function casts(): array
    {
        return [
            'data' => 'date',
            'modalidade' => Modalidade::class,
            'status' => StatusTorneio::class,
            'iniciado_em' => 'datetime',
            'encerrado_em' => 'datetime',
            'tempo_atual_inicio' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Ao iniciar o torneio, o Tempo 1 começa a contar na hora do clique
        static::saving(function (Torneio $t) {
            if ($t->isDirty('status') && $t->status === StatusTorneio::EmAndamento && ! $t->tempo_atual) {
                $t->tempo_atual = 1;
                $t->tempo_atual_inicio = now();
            }
        });
    }

    /** O torneio em andamento (só existe um por vez), ou null */
    public static function emAndamento(): ?self
    {
        return self::where('status', StatusTorneio::EmAndamento)->latest('iniciado_em')->first();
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

    // ---------------- Regras ----------------

    public function isEquipe(): bool
    {
        return $this->modalidade === Modalidade::Equipe;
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

    // ---------------- Tempos durante o torneio ----------------

    /** Fim do tempo atual */
    public function fimTempoAtual(): ?\Carbon\CarbonInterface
    {
        return $this->tempo_atual_inicio?->copy()->addMinutes($this->duracao_tempo_min);
    }

    /**
     * Avança sozinho pelo relógio: se o tempo atual já acabou, passa para o próximo
     * (todos trocam de raia). Chamado pela pesagem, pela TV e pelo celular.
     */
    public function sincronizarTempo(): void
    {
        if (! $this->isEmAndamento()) {
            return;
        }

        $mudou = false;

        // Torneio em andamento sem relógio (ex.: iniciado antes desta versão):
        // começa a contar do momento em que foi iniciado
        if (! $this->tempo_atual || ! $this->tempo_atual_inicio) {
            $this->tempo_atual = $this->tempo_atual ?: 1;
            $this->tempo_atual_inicio = $this->tempo_atual_inicio ?? $this->iniciado_em ?? now();
            $mudou = true;
        }

        while ($this->tempo_atual < $this->qtd_tempos && now()->greaterThanOrEqualTo($this->fimTempoAtual())) {
            $this->tempo_atual_inicio = $this->fimTempoAtual();
            $this->tempo_atual++;
            $mudou = true;
        }

        if ($mudou) {
            $this->save();
        }
    }

    /** Avanço manual (o organizador apitou antes ou depois do relógio) */
    public function avancarTempo(): bool
    {
        if (! $this->isEmAndamento() || $this->tempo_atual >= $this->qtd_tempos) {
            return false;
        }

        $this->tempo_atual++;
        $this->tempo_atual_inicio = now();
        $this->save();

        return true;
    }

    /** Todos os tempos já terminaram (aguardando encerrar) */
    public function temposEsgotados(): bool
    {
        return $this->isEmAndamento()
            && $this->tempo_atual >= $this->qtd_tempos
            && $this->fimTempoAtual()?->isPast();
    }

    /** Segundos até o fim do tempo atual (0 se já acabou) */
    public function segundosRestantes(): int
    {
        $fim = $this->fimTempoAtual();

        return $fim ? max(0, (int) now()->diffInSeconds($fim, false)) : 0;
    }

    public function nomeModalidade(): string
    {
        return $this->isEquipe()
            ? Modalidade::nomeDoTamanho($this->pescadores_por_equipe)
            : Modalidade::Individual->label();
    }

    /**
     * Lista dos tempos com início e fim.
     *
     * @return array<int, array{numero:int, inicio:string, fim:string}>
     */
    public function tempos(): array
    {
        return self::calcularTempos(
            substr((string) $this->hora_inicio, 0, 5),
            $this->qtd_tempos,
            $this->duracao_tempo_min,
        );
    }

    /**
     * Calcula os tempos a partir da hora de início, quantidade e duração.
     * Ex.: ('08:00', 4, 120) => 08:00–10:00, 10:00–12:00, 12:00–14:00, 14:00–16:00
     *
     * @return array<int, array{numero:int, inicio:string, fim:string}>
     */
    public static function calcularTempos(string $horaInicio, int $quantidade, int $duracaoMin): array
    {
        if (! preg_match('/^\d{2}:\d{2}$/', $horaInicio) || $quantidade < 1 || $duracaoMin < 1) {
            return [];
        }

        $inicio = Carbon::createFromFormat('H:i', $horaInicio);
        $tempos = [];

        for ($i = 1; $i <= min($quantidade, 50); $i++) {
            $fim = $inicio->copy()->addMinutes($duracaoMin);
            $tempos[] = [
                'numero' => $i,
                'inicio' => $inicio->format('H:i'),
                'fim' => $fim->format('H:i'),
            ];
            $inicio = $fim;
        }

        return $tempos;
    }
}
