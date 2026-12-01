<?php

namespace App\Models;

use App\Concerns\InvalidaRanking;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Prêmio do torneio. Categoria: peso | quantidade | maior_peixe
 *
 * @property int $id
 * @property int $torneio_id
 * @property string $categoria
 * @property int $colocacao
 * @property string $descricao
 */
#[Fillable(['torneio_id', 'categoria', 'colocacao', 'descricao'])]
class TorneioPremio extends Model
{
    use InvalidaRanking;

    protected $table = 'torneio_premios';

    public const CATEGORIAS = [
        'peso' => 'Maior peso total',
        'quantidade' => 'Maior quantidade',
        'maior_peixe' => 'Maior peixe',
    ];

    public function torneio(): BelongsTo
    {
        return $this->belongsTo(Torneio::class);
    }
}
