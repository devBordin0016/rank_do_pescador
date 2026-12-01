<?php

namespace App\Models;

use App\Concerns\InvalidaRanking;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Pescador inscrito em um torneio.
 *
 * @property int $id
 * @property int $torneio_id
 * @property int $pescador_id
 * @property int|null $equipe_id
 * @property string $situacao ativo | desistiu
 */
#[Fillable(['torneio_id', 'pescador_id', 'equipe_id', 'situacao', 'desistiu_em'])]
class TorneioInscricao extends Model
{
    use InvalidaRanking;

    protected $table = 'torneio_inscricoes';

    public function torneio(): BelongsTo
    {
        return $this->belongsTo(Torneio::class);
    }

    public function pescador(): BelongsTo
    {
        return $this->belongsTo(Pescador::class);
    }

    public function equipe(): BelongsTo
    {
        return $this->belongsTo(TorneioEquipe::class, 'equipe_id');
    }

    protected function casts(): array
    {
        return [
            'desistiu_em' => 'datetime',
        ];
    }

    public function capturas(): HasMany
    {
        return $this->hasMany(TorneioCaptura::class, 'inscricao_id');
    }

    public function isAtivo(): bool
    {
        return $this->situacao === 'ativo';
    }

    /** Histórico de desistências e desfeitas, do mais recente para o mais antigo */
    public function ocorrencias(): HasMany
    {
        return $this->hasMany(TorneioInscricaoOcorrencia::class, 'inscricao_id')->latest('id');
    }

    /**
     * Marca a desistência: o pescador sai do ranking e o peso dele não conta mais.
     *
     * @return bool false se ele já tinha desistido
     */
    public function desistir(?int $userId): bool
    {
        return $this->mudarSituacao('desistiu', TorneioInscricaoOcorrencia::DESISTIU, $userId);
    }

    /**
     * Desfaz a desistência (marcada por engano): o pescador volta ao ranking
     * e as pesagens dele voltam a contar.
     *
     * @return bool false se ele não estava desistente
     */
    public function desfazerDesistencia(?int $userId): bool
    {
        return $this->mudarSituacao('ativo', TorneioInscricaoOcorrencia::DESISTENCIA_DESFEITA, $userId);
    }

    /**
     * Troca a situação e registra quem fez, juntos. Trava o registro para que dois
     * cliques ao mesmo tempo não gravem a mesma ocorrência duas vezes.
     */
    private function mudarSituacao(string $novaSituacao, string $acao, ?int $userId): bool
    {
        $mudou = DB::transaction(function () use ($novaSituacao, $acao, $userId) {
            $travada = self::whereKey($this->id)->lockForUpdate()->firstOrFail();

            if ($travada->situacao === $novaSituacao) {
                return false;
            }

            $travada->update([
                'situacao' => $novaSituacao,
                'desistiu_em' => $novaSituacao === 'desistiu' ? now() : null,
            ]);
            $travada->ocorrencias()->create(['acao' => $acao, 'user_id' => $userId]);

            return true;
        });

        $this->refresh();

        return $mudou;
    }

    /** Raia em cada tempo */
    public function raias(): HasMany
    {
        return $this->hasMany(TorneioRaia::class, 'inscricao_id')->orderBy('tempo');
    }
}
