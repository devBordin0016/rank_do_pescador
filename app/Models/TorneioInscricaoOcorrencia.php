<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Registro de quem marcou ou desfez a desistência de um inscrito.
 *
 * @property int $id
 * @property int $inscricao_id
 * @property string $acao desistiu | desistencia_desfeita
 * @property int|null $user_id
 * @property CarbonInterface $created_at
 */
#[Fillable(['inscricao_id', 'acao', 'user_id'])]
class TorneioInscricaoOcorrencia extends Model
{
    public const DESISTIU = 'desistiu';

    public const DESISTENCIA_DESFEITA = 'desistencia_desfeita';

    public const UPDATED_AT = null;

    protected $table = 'torneio_inscricao_ocorrencias';

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function inscricao(): BelongsTo
    {
        return $this->belongsTo(TorneioInscricao::class, 'inscricao_id');
    }
}
