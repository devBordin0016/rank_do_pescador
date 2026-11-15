<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Registro de quem corrigiu ou cancelou uma pesagem.
 */
#[Fillable(['captura_id', 'user_id', 'acao', 'antes', 'depois', 'motivo'])]
class TorneioCapturaHistorico extends Model
{
    protected $table = 'torneio_capturas_historico';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'antes' => 'array',
            'depois' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
