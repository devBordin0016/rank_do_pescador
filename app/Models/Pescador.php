<?php

namespace App\Models;

use Database\Factories\PescadorFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Pescador. É só um cadastro, sem login: acompanha o torneio pela tela pública ao vivo.
 *
 * @property int $id
 * @property string $nome
 * @property bool $ativo inativo não pode ser inscrito em torneios
 * @property string|null $apelido
 * @property Carbon|null $data_nascimento
 * @property string $celular só números (11987654321)
 * @property string|null $cidade
 * @property string|null $uf
 * @property string|null $foto
 * @property-read string $nome_exibicao
 * @property-read string $celular_formatado
 * @property-read int|null $idade
 * @property-read string|null $foto_url
 */
#[Fillable(['nome', 'ativo', 'apelido', 'data_nascimento', 'celular', 'cidade', 'uf', 'foto'])]
class Pescador extends Model
{
    /** @use HasFactory<PescadorFactory> */
    use HasFactory;

    protected $table = 'pescadores';

    /** Siglas dos estados para o campo UF */
    public const UFS = [
        'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA',
        'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO',
    ];

    protected function casts(): array
    {
        return [
            'data_nascimento' => 'date',
            'ativo' => 'boolean',
        ];
    }

    /**
     * Uso: Pescador::ativos()->orderBy('nome')->get()
     *
     * @param  Builder<Pescador>  $query
     */
    public function scopeAtivos(Builder $query): void
    {
        $query->where('pescadores.ativo', true);
    }

    /**
     * Nome que aparece no ranking e na TV: apelido, ou o nome completo.
     */
    public function getNomeExibicaoAttribute(): string
    {
        return $this->apelido ?: $this->nome;
    }

    /**
     * 11987654321 => (11) 98765-4321
     */
    public function getCelularFormatadoAttribute(): string
    {
        return self::formatarCelular($this->celular);
    }

    public function getIdadeAttribute(): ?int
    {
        return $this->data_nascimento?->age;
    }

    public function getFotoUrlAttribute(): ?string
    {
        return $this->foto ? Storage::disk('public')->url($this->foto) : null;
    }

    /**
     * Deixa só os números: "(11) 98765-4321" => "11987654321"
     */
    public static function limparCelular(?string $celular): string
    {
        return preg_replace('/\D/', '', (string) $celular);
    }

    public static function formatarCelular(?string $celular): string
    {
        $n = self::limparCelular($celular);

        return match (strlen($n)) {
            11 => sprintf('(%s) %s-%s', substr($n, 0, 2), substr($n, 2, 5), substr($n, 7)),
            10 => sprintf('(%s) %s-%s', substr($n, 0, 2), substr($n, 2, 4), substr($n, 6)),
            default => $n,
        };
    }
}
