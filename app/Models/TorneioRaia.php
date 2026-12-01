<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Raia em uma etapa do torneio.
 * Torneio individual: a raia é da inscrição. Torneio em equipes: a raia é da equipe
 * (a equipe inteira pesca junta e troca de raia junta).
 *
 * @property int $id
 * @property int $torneio_id
 * @property int|null $inscricao_id dono da raia no torneio individual
 * @property int|null $equipe_id dono da raia no torneio em equipes
 * @property int $tempo número da etapa
 * @property int $raia
 */
#[Fillable(['torneio_id', 'inscricao_id', 'equipe_id', 'tempo', 'raia'])]
class TorneioRaia extends Model
{
    protected $table = 'torneio_raias';

    protected function casts(): array
    {
        return [
            'inscricao_id' => 'integer',
            'equipe_id' => 'integer',
            'tempo' => 'integer',
            'raia' => 'integer',
        ];
    }

    public function inscricao(): BelongsTo
    {
        return $this->belongsTo(TorneioInscricao::class, 'inscricao_id');
    }

    public function equipe(): BelongsTo
    {
        return $this->belongsTo(TorneioEquipe::class, 'equipe_id');
    }
}
