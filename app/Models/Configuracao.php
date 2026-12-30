<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Ajuste do sistema alterado pela tela (chave → valor).
 *
 * @property string $chave
 * @property string|null $valor
 */
#[Fillable(['chave', 'valor'])]
class Configuracao extends Model
{
    /** Impressão de comprovantes ligada ("1") ou desligada ("0"); sem valor salvo, fica ligada */
    public const IMPRESSAO_ATIVA = 'impressao_ativa';

    /** Endereço público do sistema (link do túnel do Cloudflare), usado no QR code do comprovante */
    public const ENDERECO_PUBLICO = 'endereco_publico';

    protected $table = 'configuracoes';

    protected $primaryKey = 'chave';

    protected $keyType = 'string';

    public $incrementing = false;

    public static function valor(string $chave, ?string $padrao = null): ?string
    {
        return static::query()->whereKey($chave)->value('valor') ?? $padrao;
    }

    public static function definir(string $chave, ?string $valor): void
    {
        static::query()->updateOrCreate(['chave' => $chave], ['valor' => $valor]);
    }

    public static function impressaoAtiva(): bool
    {
        return static::valor(self::IMPRESSAO_ATIVA, '1') === '1';
    }

    /** Ex.: "https://abc-def.trycloudflare.com" (sem barra no fim), ou null se ninguém preencheu */
    public static function enderecoPublico(): ?string
    {
        return static::valor(self::ENDERECO_PUBLICO) ?: null;
    }
}
