<?php

namespace App\Models;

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
    protected $table = 'torneio_equipes';

    public function torneio(): BelongsTo
    {
        return $this->belongsTo(Torneio::class);
    }

    public function integrantes(): HasMany
    {
        return $this->hasMany(TorneioInscricao::class, 'equipe_id');
    }
}
