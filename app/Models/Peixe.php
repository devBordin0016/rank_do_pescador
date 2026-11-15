<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Espécie de peixe (Tambaqui, Pacu, Tilápia...).
 *
 * @property int $id
 * @property string $nome
 * @property string|null $foto
 * @property bool $ativo
 * @property-read string|null $foto_url
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['nome', 'foto', 'ativo'])]
class Peixe extends Model
{
    protected $table = 'peixes';

    protected function casts(): array
    {
        return [
            'ativo' => 'boolean',
        ];
    }

    /**
     * Endereço público da foto, ou null se não tiver.
     * Uso: $peixe->foto_url
     */
    public function getFotoUrlAttribute(): ?string
    {
        return $this->foto ? Storage::disk('public')->url($this->foto) : null;
    }

    /**
     * Uso: Peixe::ativos()->orderBy('nome')->get()
     *
     * @param  Builder<Peixe>  $query
     */
    public function scopeAtivos(Builder $query): void
    {
        $query->where('ativo', true);
    }
}
