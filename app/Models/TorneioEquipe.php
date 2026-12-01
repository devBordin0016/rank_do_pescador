<?php

namespace App\Models;

use App\Concerns\InvalidaRanking;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Equipe montada ou sorteada dentro de UM torneio.
 *
 * @property int $id
 * @property int $torneio_id
 * @property string $nome
 * @property int $ordem
 */
#[Fillable(['torneio_id', 'nome', 'ordem'])]
class TorneioEquipe extends Model
{
    use InvalidaRanking;

    protected $table = 'torneio_equipes';

    public function torneio(): BelongsTo
    {
        return $this->belongsTo(Torneio::class);
    }

    public function integrantes(): HasMany
    {
        return $this->hasMany(TorneioInscricao::class, 'equipe_id');
    }

    /** Raia da equipe em cada etapa (torneio em equipes) */
    public function raias(): HasMany
    {
        return $this->hasMany(TorneioRaia::class, 'equipe_id')->orderBy('tempo');
    }
}
