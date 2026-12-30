<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Comprovante mandado para a impressora térmica.
 *
 * @property int $id
 * @property int|null $torneio_id
 * @property int|null $captura_id
 * @property string $tipo
 * @property array<string, mixed> $dados
 * @property string $status
 * @property int $tentativas
 * @property string|null $erro
 * @property Carbon|null $impresso_em
 */
#[Fillable(['torneio_id', 'captura_id', 'tipo', 'dados', 'status', 'tentativas', 'erro', 'impresso_em', 'solicitado_por'])]
class TorneioComprovante extends Model
{
    public const PESAGEM = 'pesagem';

    public const CORRECAO = 'correcao';

    public const CANCELAMENTO = 'cancelamento';

    public const TESTE = 'teste';

    public const PENDENTE = 'pendente';

    public const IMPRESSO = 'impresso';

    public const ERRO = 'erro';

    protected $table = 'torneio_comprovantes';

    protected function casts(): array
    {
        return [
            'dados' => 'array',
            'impresso_em' => 'datetime',
        ];
    }

    public function captura(): BelongsTo
    {
        return $this->belongsTo(TorneioCaptura::class, 'captura_id');
    }

    /** Marca como entregue ao Windows (o spooler cuida do resto) */
    public function marcarImpresso(): void
    {
        $this->update(['status' => self::IMPRESSO, 'erro' => null, 'impresso_em' => now()]);
    }

    public function marcarErro(string $mensagem): void
    {
        $this->update(['status' => self::ERRO, 'erro' => mb_substr($mensagem, 0, 500)]);
    }
}
