<?php

namespace App\Support\Impressora;

use App\Exceptions\ImpressoraIndisponivel;
use App\Support\Peso;
use Illuminate\Support\Str;
use Mike42\Escpos\CapabilityProfile;
use Mike42\Escpos\PrintConnectors\DummyPrintConnector;
use Mike42\Escpos\PrintConnectors\WindowsPrintConnector;
use Mike42\Escpos\Printer;
use Throwable;

/**
 * Impressora térmica ESC/POS (80 mm) compartilhada no Windows.
 *
 * Monta o comprovante inteiro em memória e só depois manda tudo de uma vez para
 * \\host\compartilhamento: se o envio falhar, nada saiu no papel (seguro tentar de novo);
 * se a montagem falhar, nada é enviado.
 */
class ImpressoraEscpos implements Impressora
{
    public const VIAS = ['VIA ORGANIZAÇÃO', 'VIA PESCADOR'];

    private const TITULOS = [
        'pesagem' => 'COMPROVANTE DE PESAGEM',
        'correcao' => 'CORREÇÃO DE PESAGEM',
        'cancelamento' => 'CANCELAMENTO DE PESAGEM',
        'teste' => 'PÁGINA DE TESTE',
    ];

    /**
     * Tabelas de caracteres que a impressora conhece: nome => [nº do comando ESC t, codificação].
     * O texto todo vai numa tabela só (config impressora.tabela): trocar de tabela no meio
     * do texto embaralha os acentos em impressoras genéricas.
     */
    public const TABELAS = [
        'cp1252' => [16, 'CP1252'],
        'cp850' => [2, 'CP850'],
        'cp860' => [3, 'CP860'],
        'cp437' => [0, 'CP437'],
    ];

    /** Frase com acentos e símbolos impressa na página de teste em cada tabela */
    public const AMOSTRA_ACENTOS = 'ÁÉÍÓÚ áéíóú ÂÊÔ âêô ÃÕ ãõ Çç nº ª';

    public function imprimir(array $dados): void
    {
        $this->enviar($this->montar($dados));
    }

    /**
     * Os bytes ESC/POS das duas vias, cada uma seguida de corte (ou da linha "corte aqui").
     *
     * @param  array<string, mixed>  $dados
     */
    public function montar(array $dados): string
    {
        $conector = new DummyPrintConnector;
        $printer = new Printer($conector, CapabilityProfile::load('default'));

        // Desliga o modo de caracteres chineses (FS .) e fixa a tabela de acentos
        $printer->getPrintConnector()->write("\x1c\x2e");
        $this->selecionarTabela($printer, $this->tabela());

        try {
            foreach (self::VIAS as $via) {
                $this->via($printer, $dados, $via);
                $this->separarVias($printer);
            }

            return $conector->getData();
        } finally {
            $conector->finalize();
        }
    }

    /** \\localhost\POS80 */
    public static function destino(): string
    {
        return '\\\\'.config('impressora.host').'\\'.config('impressora.compartilhamento');
    }

    private function enviar(string $bytes): void
    {
        // Trava de segurança: rodando os testes automáticos, nunca imprime de verdade
        if (app()->runningUnitTests()) {
            throw new ImpressoraIndisponivel('Impressora real bloqueada durante os testes automáticos.');
        }

        try {
            $conector = new WindowsPrintConnector('smb://'.config('impressora.host').'/'.config('impressora.compartilhamento'));
            $conector->write($bytes);
            $conector->finalize();
        } catch (Throwable $e) {
            throw new ImpressoraIndisponivel('Não deu para enviar para a impressora '.self::destino().': '.$e->getMessage(), previous: $e);
        }
    }

    /**
     * @param  array<string, mixed>  $d
     */
    private function via(Printer $p, array $d, string $via): void
    {
        $tipo = (string) ($d['tipo'] ?? 'pesagem');
        [$data, $hora] = array_pad(explode(' ', (string) ($d['data_hora'] ?? ''), 2), 2, '');

        // Cabeçalho: estabelecimento, torneio, data e hora
        $p->setJustification(Printer::JUSTIFY_CENTER);
        $p->setEmphasis(true);
        $p->setTextSize(2, 2);
        $this->linha($p, 'PESQUEIRO DO ARNALDÃO');
        $p->setTextSize(1, 2);
        if (! empty($d['torneio'])) {
            $this->linha($p, mb_strtoupper((string) $d['torneio']));
        }
        $p->setEmphasis(false);
        $this->linha($p, 'Data: '.$data.'   Hora: '.$hora);

        // Tipo do comprovante e via
        $p->setEmphasis(true);
        $p->setReverseColors(true);
        $this->linha($p, ' '.self::TITULOS[$tipo].' ');
        $p->setReverseColors(false);
        $this->linha($p, $via);
        $p->setEmphasis(false);
        $p->setTextSize(1, 1);

        $p->setJustification(Printer::JUSTIFY_LEFT);
        $this->separador($p);

        if ($tipo === 'teste') {
            $this->corpoTeste($p, $d);
        } else {
            $this->corpoPesagem($p, $d, $tipo);
        }

        // QR code do ranking ao vivo (só com o endereço público preenchido)
        if (! empty($d['link'])) {
            $p->setJustification(Printer::JUSTIFY_CENTER);
            $p->feed();
            $p->qrCode((string) $d['link'], Printer::QR_ECLEVEL_M, 6);
            $this->linha($p, 'Acompanhe o ranking ao vivo');
            $p->setJustification(Printer::JUSTIFY_LEFT);
        }
    }

    /**
     * @param  array<string, mixed>  $d
     */
    private function corpoPesagem(Printer $p, array $d, string $tipo): void
    {
        // Corpo em letra de altura dupla (mesma largura: continuam cabendo 48 letras por linha)
        $p->setTextSize(1, 2);
        $this->duasColunas($p, 'Pesagem nº '.($d['numero'] ?? '—'), 'Etapa '.($d['etapa'] ?? '—'));
        $this->linha($p, empty($d['raia']) ? 'Sem raia' : 'Raia '.$d['raia']);
        $p->setEmphasis(true);
        $this->linha($p, 'Pescador: '.($d['pescador'] ?? '—'));
        $p->setEmphasis(false);
        if (! empty($d['equipe'])) {
            $this->linha($p, 'Equipe: '.$d['equipe']);
        }

        if ($tipo === 'correcao') {
            $antes = $d['antes'] ?? [];
            $depois = $d['depois'] ?? [];
            $this->linha($p, 'Antes:  '.($antes['peixe'] ?? '—').' '.Peso::formatar($antes['peso_g'] ?? 0));
            $p->setEmphasis(true);
            $this->linha($p, 'Depois: '.($depois['peixe'] ?? '—').' '.Peso::formatar($depois['peso_g'] ?? 0));
            $p->setEmphasis(false);
        } else {
            $this->linha($p, 'Espécie: '.($d['peixe'] ?? '—'));
            $p->setJustification(Printer::JUSTIFY_CENTER);
            $p->setEmphasis(true);
            $p->setTextSize(2, 2);
            if ($tipo === 'cancelamento') {
                $this->linha($p, 'CANCELADA');
                $p->setTextSize(1, 2);
                $this->linha($p, 'Peso cancelado: '.Peso::formatar($d['peso_g'] ?? 0));
            } else {
                $this->linha($p, Peso::formatar($d['peso_g'] ?? 0));
                $p->setTextSize(1, 2);
            }
            $p->setEmphasis(false);
            $p->setJustification(Printer::JUSTIFY_LEFT);
        }

        if (! empty($d['motivo'])) {
            $this->linha($p, 'Motivo: '.$d['motivo']);
        }

        $p->setTextSize(1, 1);
        $this->separador($p);
        $p->setTextSize(1, 2);
        $this->linha($p, 'Total acumulado: '.Peso::formatar($d['total_pescador_g'] ?? 0));
        $grupo = $d['grupo'] ?? (isset($d['total_equipe_g']) ? 'equipe' : null);
        if (isset($d['total_equipe_g'])) {
            $p->setEmphasis(true);
            $this->linha($p, 'Total acumulado da '.$grupo.': '.Peso::formatar($d['total_equipe_g']));
            $p->setEmphasis(false);
        }
        $this->posicaoNoRanking($p, $d['ranking'] ?? null, $grupo);
        $p->setTextSize(1, 1);
        $this->linha($p, 'Operador: '.($d['operador'] ?? '—'));
    }

    /**
     * Posição no ranking de peso (do pescador ou da dupla/equipe), quem está logo acima
     * e quanto falta para alcançar.
     *
     * @param  array{posicao:int, de:int, acima:?string, acima_peso_g:?int, falta_g:?int}|null  $ranking
     */
    private function posicaoNoRanking(Printer $p, ?array $ranking, ?string $grupo): void
    {
        if (! $ranking) {
            return;
        }

        $p->setTextSize(1, 1);
        $this->separador($p);
        $p->setTextSize(1, 2);

        $p->setEmphasis(true);
        $this->linha($p, ($grupo ? 'Posição da '.$grupo : 'Posição no ranking').': '.$ranking['posicao'].'º de '.$ranking['de']
            .($ranking['acima'] === null ? ' - LÍDER' : ''));
        $p->setEmphasis(false);

        if ($ranking['acima'] === null) {
            return;
        }

        $this->linha($p, 'Acima: '.$ranking['acima'].' ('.Peso::formatar($ranking['acima_peso_g']).')');
        $this->linha($p, $ranking['falta_g'] > 0
            ? 'Falta para alcançar: '.Peso::formatar($ranking['falta_g'])
            : 'Empatado no peso com quem está acima');
    }

    /**
     * @param  array<string, mixed>  $d
     */
    private function corpoTeste(Printer $p, array $d): void
    {
        $this->linha($p, 'Impressora: '.self::destino());
        $this->linha($p, 'Guilhotina: '.(config('impressora.guilhotina') ? 'sim' : 'não'));
        $this->linha($p, 'Tabela de acentos em uso: '.$this->tabela());
        $this->linha($p, 'Acentos: '.self::AMOSTRA_ACENTOS);
        $this->linha($p, str_repeat('0123456789', 4).'12345678');

        // A mesma frase em cada tabela: a linha que sair certa é a que vai no .env
        $this->separador($p);
        $this->linha($p, 'Qual linha saiu com os acentos certos?');
        foreach (array_keys(self::TABELAS) as $tabela) {
            $this->selecionarTabela($p, $tabela);
            $p->textRaw(str_pad($tabela, 7).$this->codificar(self::AMOSTRA_ACENTOS, $tabela)."\n");
        }
        $this->selecionarTabela($p, $this->tabela());
        $this->linha($p, 'Use no .env: IMPRESSORA_TABELA=<nome da linha>');
        $this->separador($p);
        $this->linha($p, 'QR code: '.(empty($d['link']) ? 'sem endereço público' : 'abaixo'));
        $this->linha($p, 'Solicitado por: '.($d['operador'] ?? '—'));
    }

    private function separarVias(Printer $p): void
    {
        if (config('impressora.guilhotina')) {
            $p->cut(Printer::CUT_PARTIAL, 3);

            return;
        }

        $p->feed();
        $this->linha($p, str_pad('', (int) config('impressora.colunas'), '- '));
        $p->setJustification(Printer::JUSTIFY_CENTER);
        $this->linha($p, 'corte aqui');
        $p->setJustification(Printer::JUSTIFY_LEFT);
        $p->feed(4);
    }

    /** Texto já convertido para a tabela de acentos fixa (sem as trocas automáticas da biblioteca) */
    private function linha(Printer $p, string $texto): void
    {
        $p->textRaw($this->codificar($texto, $this->tabela())."\n");
    }

    private function duasColunas(Printer $p, string $esquerda, string $direita): void
    {
        $espacos = max(1, (int) config('impressora.colunas') - mb_strlen($esquerda) - mb_strlen($direita));
        $this->linha($p, $esquerda.str_repeat(' ', $espacos).$direita);
    }

    private function separador(Printer $p): void
    {
        $this->linha($p, str_repeat('-', (int) config('impressora.colunas')));
    }

    /** Tabela configurada (IMPRESSORA_TABELA); nome desconhecido volta para cp1252 */
    private function tabela(): string
    {
        $tabela = strtolower((string) config('impressora.tabela'));

        return isset(self::TABELAS[$tabela]) ? $tabela : 'cp1252';
    }

    /** ESC t n: escolhe a tabela de caracteres da impressora */
    private function selecionarTabela(Printer $p, string $tabela): void
    {
        $p->getPrintConnector()->write("\x1bt".chr(self::TABELAS[$tabela][0]));
    }

    /**
     * Converte de UTF-8 para a tabela da impressora. Símbolos que a tabela não tem
     * viram o mais parecido (— vira -, … vira ...); com "sem acentos", tudo vira letra simples.
     */
    private function codificar(string $texto, string $tabela): string
    {
        if (config('impressora.sem_acentos')) {
            return Str::ascii($texto);
        }

        $convertido = @iconv('UTF-8', self::TABELAS[$tabela][1].'//TRANSLIT', $texto);

        return $convertido === false ? Str::ascii($texto) : $convertido;
    }
}
