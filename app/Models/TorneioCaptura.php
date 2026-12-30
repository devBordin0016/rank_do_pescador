<?php

namespace App\Models;

use App\Concerns\InvalidaRanking;
use App\Support\Peso;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Um peixe pesado no torneio.
 *
 * @property int $id
 * @property int $torneio_id
 * @property int $inscricao_id
 * @property int $peixe_id
 * @property int $peso_gramas
 * @property int $tempo
 * @property int|null $raia
 * @property Carbon|null $cancelada_em
 * @property-read string $peso_formatado
 */
#[Fillable([
    'torneio_id', 'inscricao_id', 'peixe_id', 'peso_gramas', 'tempo', 'raia',
    'registrado_por', 'cancelada_em', 'cancelada_por', 'motivo_cancelamento',
])]
class TorneioCaptura extends Model
{
    use InvalidaRanking;

    protected $table = 'torneio_capturas';

    protected function casts(): array
    {
        return [
            'cancelada_em' => 'datetime',
        ];
    }

    public function torneio(): BelongsTo
    {
        return $this->belongsTo(Torneio::class);
    }

    public function inscricao(): BelongsTo
    {
        return $this->belongsTo(TorneioInscricao::class, 'inscricao_id');
    }

    public function peixe(): BelongsTo
    {
        return $this->belongsTo(Peixe::class);
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }

    public function historico(): HasMany
    {
        return $this->hasMany(TorneioCapturaHistorico::class, 'captura_id')->latest('id');
    }

    /** Comprovantes impressos desta pesagem (o mais recente primeiro) */
    public function comprovantes(): HasMany
    {
        return $this->hasMany(TorneioComprovante::class, 'captura_id')->latest('id');
    }

    /** Só as que valem (não canceladas). Uso: TorneioCaptura::validas() */
    public function scopeValidas(Builder $query): void
    {
        $query->whereNull('cancelada_em');
    }

    public function getPesoFormatadoAttribute(): string
    {
        return Peso::formatar($this->peso_gramas);
    }
}
