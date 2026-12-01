<?php

namespace App\Models;

use App\Concerns\InvalidaRanking;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma etapa de pesca que já foi iniciada.
 * O relógio é comandado pelo operador: a etapa começa no clique em "Iniciar Etapa N"
 * e termina sozinha quando chega em termina_em (que pode ser prorrogado ou antecipado).
 *
 * @property int $id
 * @property int $torneio_id
 * @property int $numero
 * @property CarbonInterface $iniciada_em
 * @property CarbonInterface $termina_em
 * @property int|null $iniciada_por
 */
#[Fillable(['torneio_id', 'numero', 'iniciada_em', 'termina_em', 'iniciada_por'])]
class TorneioEtapa extends Model
{
    use InvalidaRanking;

    protected $table = 'torneio_etapas';

    protected function casts(): array
    {
        return [
            'numero' => 'integer',
            'iniciada_em' => 'datetime',
            'termina_em' => 'datetime',
        ];
    }

    public function torneio(): BelongsTo
    {
        return $this->belongsTo(Torneio::class);
    }

    /** Ainda está valendo (o relógio não chegou no término) */
    public function isEmAndamento(): bool
    {
        return $this->termina_em->isFuture();
    }
}
