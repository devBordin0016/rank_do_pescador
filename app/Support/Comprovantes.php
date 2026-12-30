<?php

namespace App\Support;

use App\Jobs\ImprimirComprovante;
use App\Models\Configuracao;
use App\Models\Peixe;
use App\Models\Torneio;
use App\Models\TorneioCaptura;
use App\Models\TorneioComprovante;
use Closure;
use Throwable;

/**
 * Pede a impressão dos comprovantes de pesagem, correção e cancelamento.
 *
 * Regra de ouro: nada aqui pode atrapalhar a pesagem. Todos os métodos públicos
 * engolem qualquer erro (registrado no log) e a impressão em si roda na fila
 * (App\Jobs\ImprimirComprovante), fora da requisição.
 *
 * O conteúdo é copiado na hora (totais, operador, link): a reimpressão sai igual.
 */
class Comprovantes
{
    public static function pesagem(TorneioCaptura $captura): ?TorneioComprovante
    {
        return self::solicitar(TorneioComprovante::PESAGEM, $captura, fn () => self::dadosDaPesagem($captura, TorneioComprovante::PESAGEM));
    }

    /**
     * @param  array{peixe_id:int, peso_gramas:int}  $antes
     * @param  array{peixe_id:int, peso_gramas:int}  $depois
     */
    public static function correcao(TorneioCaptura $captura, array $antes, array $depois, ?string $motivo): ?TorneioComprovante
    {
        return self::solicitar(TorneioComprovante::CORRECAO, $captura, fn () => [
            ...self::dadosDaPesagem($captura, TorneioComprovante::CORRECAO),
            'antes' => ['peixe' => Peixe::whereKey($antes['peixe_id'])->value('nome'), 'peso_g' => $antes['peso_gramas']],
            'depois' => ['peixe' => Peixe::whereKey($depois['peixe_id'])->value('nome'), 'peso_g' => $depois['peso_gramas']],
            'motivo' => $motivo ?: null,
        ]);
    }

    public static function cancelamento(TorneioCaptura $captura, string $motivo): ?TorneioComprovante
    {
        return self::solicitar(TorneioComprovante::CANCELAMENTO, $captura, fn () => [
            ...self::dadosDaPesagem($captura, TorneioComprovante::CANCELAMENTO),
            'motivo' => $motivo,
        ]);
    }

    /** Sai mesmo com a impressão desligada: serve justamente para conferir a impressora antes de ligar */
    public static function paginaDeTeste(?Torneio $torneio): ?TorneioComprovante
    {
        return self::solicitar(TorneioComprovante::TESTE, null, fn () => [
            'tipo' => TorneioComprovante::TESTE,
            'torneio' => $torneio?->nome,
            'data_hora' => now()->format('d/m/Y H:i:s'),
            'operador' => auth()->user()?->name,
            'link' => $torneio ? self::linkPublico($torneio) : null,
        ], torneioId: $torneio?->id, mesmoDesligada: true);
    }

    /**
     * Segunda via pedida no botão de uma pesagem que ainda não tinha comprovante
     * (a impressão estava desligada na hora). Sai mesmo com a impressão desligada,
     * com os dados de agora; pesagem cancelada sai como cancelamento.
     */
    public static function segundaVia(TorneioCaptura $captura): ?TorneioComprovante
    {
        if ($captura->cancelada_em) {
            return self::solicitar(TorneioComprovante::CANCELAMENTO, $captura, fn () => [
                ...self::dadosDaPesagem($captura, TorneioComprovante::CANCELAMENTO),
                'motivo' => $captura->motivo_cancelamento,
            ], mesmoDesligada: true);
        }

        return self::solicitar(TorneioComprovante::PESAGEM, $captura, fn () => self::dadosDaPesagem($captura, TorneioComprovante::PESAGEM), mesmoDesligada: true);
    }

    /** Manda de novo o mesmo comprovante (mesmo conteúdo) para a fila */
    public static function reimprimir(TorneioComprovante $comprovante): bool
    {
        try {
            $comprovante->update(['status' => TorneioComprovante::PENDENTE, 'erro' => null, 'impresso_em' => null]);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return self::enfileirar($comprovante);
    }

    /**
     * Link do ranking ao vivo para o QR code: endereço público (túnel) + caminho do link do torneio.
     * Sem endereço público ou sem link público no torneio: null (o comprovante sai sem QR).
     */
    public static function linkPublico(Torneio $torneio): ?string
    {
        $base = Configuracao::enderecoPublico();

        if (! $base || ! $torneio->temLinkPublico()) {
            return null;
        }

        return rtrim($base, '/').route('ao-vivo', $torneio->link_publico_token, false);
    }

    /**
     * Deixa o endereço digitado no formato "https://host" (sem caminho nem barra no fim).
     * Vazio: null. Inválido: false.
     */
    public static function normalizarEndereco(string $endereco): string|false|null
    {
        $endereco = trim($endereco);

        if ($endereco === '') {
            return null;
        }
        if (! preg_match('#^https?://#i', $endereco)) {
            $endereco = 'https://'.$endereco;
        }

        $partes = parse_url($endereco);
        $host = $partes['host'] ?? '';

        if ($host === '' || ! preg_match('/^[a-z0-9.-]+$/i', $host)) {
            return false;
        }

        return strtolower($partes['scheme'] ?? 'https').'://'.strtolower($host).(isset($partes['port']) ? ':'.$partes['port'] : '');
    }

    /**
     * Onde o pescador (ou a equipe dele) está no ranking de peso agora, com o mesmo
     * cálculo da TV e do link público: posição, quem está logo acima e quanto falta para alcançar.
     * Null se ele não está no ranking (desistiu).
     *
     * @return array{posicao:int, de:int, acima:?string, acima_peso_g:?int, falta_g:?int}|null
     */
    private static function posicaoNoRanking(Torneio $torneio, int $inscricaoId): ?array
    {
        $linhas = Ranking::calcular($torneio)['peso'];

        foreach ($linhas as $i => $linha) {
            if (! in_array($inscricaoId, array_map('intval', $linha['inscricao_ids']), true)) {
                continue;
            }

            $acima = $linhas[$i - 1] ?? null;

            return [
                'posicao' => (int) $linha['posicao'],
                'de' => count($linhas),
                'acima' => $acima['nome'] ?? null,
                'acima_peso_g' => $acima ? (int) $acima['peso_g'] : null,
                'falta_g' => $acima ? max(0, (int) $acima['peso_g'] - (int) $linha['peso_g']) : null,
            ];
        }

        return null;
    }

    /**
     * @param  Closure(): array<string, mixed>  $dados
     */
    private static function solicitar(string $tipo, ?TorneioCaptura $captura, Closure $dados, ?int $torneioId = null, bool $mesmoDesligada = false): ?TorneioComprovante
    {
        try {
            if (! $mesmoDesligada && ! Configuracao::impressaoAtiva()) {
                return null;
            }

            $comprovante = TorneioComprovante::create([
                'torneio_id' => $captura->torneio_id ?? $torneioId,
                'captura_id' => $captura?->id,
                'tipo' => $tipo,
                'dados' => $dados(),
                'solicitado_por' => auth()->id(),
            ]);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        self::enfileirar($comprovante);

        return $comprovante;
    }

    private static function enfileirar(TorneioComprovante $comprovante): bool
    {
        try {
            ImprimirComprovante::dispatch($comprovante->id);

            return true;
        } catch (Throwable $e) {
            report($e);
            rescue(fn () => $comprovante->marcarErro('Não foi possível colocar na fila de impressão: '.$e->getMessage()));

            return false;
        }
    }

    /**
     * Conteúdo comum dos comprovantes de uma pesagem; os totais são os de agora
     * (já sem a pesagem, quando ela acabou de ser cancelada).
     *
     * @return array<string, mixed>
     */
    private static function dadosDaPesagem(TorneioCaptura $captura, string $tipo): array
    {
        $captura->loadMissing(['torneio', 'inscricao.pescador', 'inscricao.equipe', 'peixe', 'registradoPor']);
        $inscricao = $captura->inscricao;

        $validas = TorneioCaptura::validas()->where('torneio_id', $captura->torneio_id);
        // Os totais acompanham o ranking: depois desta pesagem (ou já sem ela, se foi cancelada)
        $doPescador = (clone $validas)->where('inscricao_id', $inscricao->id);
        $totalEquipe = $inscricao->equipe_id
            ? (int) (clone $validas)->whereHas('inscricao', fn ($q) => $q->where('equipe_id', $inscricao->equipe_id))->sum('peso_gramas')
            : null;

        return [
            'tipo' => $tipo,
            'torneio' => $captura->torneio->nome,
            'numero' => $captura->id,
            'data_hora' => ($tipo === TorneioComprovante::PESAGEM ? $captura->created_at : now())->format('d/m/Y H:i:s'),
            'etapa' => $captura->tempo,
            'raia' => $captura->raia,
            'pescador' => $inscricao->pescador->nome_exibicao,
            'equipe' => $inscricao->equipe?->nome,
            'peixe' => $captura->peixe?->nome,
            'peso_g' => $captura->peso_gramas,
            'total_pescador_g' => (int) (clone $doPescador)->sum('peso_gramas'),
            'total_equipe_g' => $totalEquipe,
            'grupo' => $captura->torneio->isEquipe() ? ((int) $captura->torneio->pescadores_por_equipe === 2 ? 'dupla' : 'equipe') : null,
            'ranking' => self::posicaoNoRanking($captura->torneio, $inscricao->id),
            'operador' => $tipo === TorneioComprovante::PESAGEM
                ? ($captura->registradoPor->name ?? auth()->user()?->name)
                : auth()->user()?->name,
            'link' => self::linkPublico($captura->torneio),
        ];
    }
}
