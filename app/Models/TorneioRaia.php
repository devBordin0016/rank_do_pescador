<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Raia de um inscrito em um tempo do torneio.
 *
 * @property int $id
 * @property int $torneio_id
 * @property int $inscricao_id
 * @property int $tempo
 * @property int $raia
 */
#[Fillable(['torneio_id', 'inscricao_id', 'tempo', 'raia'])]
class TorneioRaia extends Model
{
    protected $table = 'torneio_raias';

    public function inscricao(): BelongsTo
    {
        return $this->belongsTo(TorneioInscricao::class, 'inscricao_id');
    }
}
