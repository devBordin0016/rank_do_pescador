<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pescador inscrito em um torneio.
 *
 * @property int $id
 * @property int $torneio_id
 * @property int $pescador_id
 * @property int|null $equipe_id
 * @property string $situacao   ativo | desistiu
 * @property int|null $pescador_original_id   quem saiu numa substituição
 */
#[Fillable(['torneio_id', 'pescador_id', 'equipe_id', 'situacao', 'desistiu_em', 'pescador_original_id', 'substituido_em'])]
class TorneioInscricao extends Model
{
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
            'substituido_em' => 'datetime',
        ];
    }

    public function pescadorOriginal(): BelongsTo
    {
        return $this->belongsTo(Pescador::class, 'pescador_original_id');
    }

    public function capturas(): HasMany
    {
        return $this->hasMany(TorneioCaptura::class, 'inscricao_id');
    }

    public function isAtivo(): bool
    {
        return $this->situacao === 'ativo';
    }

    /** Raia em cada tempo */
    public function raias(): HasMany
    {
        return $this->hasMany(TorneioRaia::class, 'inscricao_id')->orderBy('tempo');
    }
}
