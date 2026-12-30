<?php

namespace App\Support\Impressora;

use App\Exceptions\ImpressoraIndisponivel;
use App\Support\Peso;
use Illuminate\Support\Str;
use Mike42\Escpos\CapabilityProfile;
use Mike42\Escpos\EscposImage;
use Mike42\Escpos\PrintConnectors\DummyPrintConnector;
use Mike42\Escpos\PrintConnectors\WindowsPrintConnector;
use Mike42\Escpos\Printer;
use RuntimeException;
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

    private const LOGO_ORIGEM = 'images/logo-arnaldao.png';

    private const LOGO_LARGURA = 240;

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

        // Cabeçalho
        $p->setJustification(Printer::JUSTIFY_CENTER);
        $this->logo($p);
        $p->setEmphasis(true);
        $this->linha($p, mb_strtoupper((string) ($d['torneio'] ?? 'Pesqueiro do Arnaldão')));
        $p->setEmphasis(false);
        $this->linha($p, 'Pesqueiro do Arnaldão');
        $p->feed();

        $p->setReverseColors(true);
        $p->setEmphasis(true);
        $this->linha($p, ' '.self::TITULOS[$tipo].' ');
        $p->setReverseColors(false);
        $this->linha($p, $via);
        $p->setEmphasis(false);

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

        $p->feed();
    }

    /**
     * @param  array<string, mixed>  $d
     */
    private function corpoPesagem(Printer $p, array $d, string $tipo): void
    {
        $this->duasColunas($p, 'Pesagem nº '.($d['numero'] ?? '—'), (string) ($d['data_hora'] ?? ''));
        $this->duasColunas($p, 'Etapa '.($d['etapa'] ?? '—'), empty($d['raia']) ? 'Sem raia' : 'Raia '.$d['raia']);
        $this->linha($p, 'Pescador: '.($d['pescador'] ?? '—'));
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
            $p->setTextSize(2, 2);
            if ($tipo === 'cancelamento') {
                $this->linha($p, 'CANCELADA');
                $p->setTextSize(1, 1);
                $this->linha($p, 'Peso cancelado: '.Peso::formatar($d['peso_g'] ?? 0));
            } else {
                $this->linha($p, Peso::formatar($d['peso_g'] ?? 0));
                $p->setTextSize(1, 1);
            }
            $p->setJustification(Printer::JUSTIFY_LEFT);
        }

        if (! empty($d['motivo'])) {
            $this->linha($p, 'Motivo: '.$d['motivo']);
        }

        $this->separador($p);
        $qtd = (int) ($d['qtd_pescador'] ?? 0);
        $this->linha($p, 'Total do pescador: '.Peso::formatar($d['total_pescador_g'] ?? 0).' ('.$qtd.' '.($qtd === 1 ? 'peixe' : 'peixes').')');
        if (isset($d['total_equipe_g'])) {
            $this->linha($p, 'Total da equipe: '.Peso::formatar($d['total_equipe_g']));
        }
        $this->linha($p, 'Operador: '.($d['operador'] ?? '—'));
    }

    /**
     * @param  array<string, mixed>  $d
     */
    private function corpoTeste(Printer $p, array $d): void
    {
        $this->linha($p, 'Data: '.($d['data_hora'] ?? ''));
        $this->linha($p, 'Impressora: '.self::destino());
        $this->linha($p, 'Guilhotina: '.(config('impressora.guilhotina') ? 'sim' : 'não'));
        $this->linha($p, 'Acentos: ÁÉÍÓÚ áéíóú ÂÊÔ ãõ ç Ç nº');
        $this->linha($p, str_repeat('0123456789', 5));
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

    private function linha(Printer $p, string $texto): void
    {
        $p->text($this->texto($texto)."\n");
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

    private function texto(string $texto): string
    {
        return config('impressora.sem_acentos') ? Str::ascii($texto) : $texto;
    }

    /** Logo em preto e branco, reduzido para caber no papel. Sem logo se der qualquer problema. */
    private function logo(Printer $p): void
    {
        try {
            $p->bitImage(EscposImage::load($this->arquivoDoLogo(), false));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Cópia reduzida e com fundo branco do logo (gerada uma vez em storage/app/impressora) */
    private function arquivoDoLogo(): string
    {
        $origem = public_path(self::LOGO_ORIGEM);
        $destino = storage_path('app/impressora/logo-'.self::LOGO_LARGURA.'.png');

        if (is_file($destino) && filemtime($destino) >= filemtime($origem)) {
            return $destino;
        }

        $imagem = imagecreatefrompng($origem);
        if ($imagem === false) {
            throw new RuntimeException("Não deu para abrir o logo {$origem}.");
        }

        $altura = max(1, (int) round(imagesy($imagem) * self::LOGO_LARGURA / imagesx($imagem)));
        $reduzida = imagecreatetruecolor(self::LOGO_LARGURA, $altura);
        imagefill($reduzida, 0, 0, (int) imagecolorallocate($reduzida, 255, 255, 255));
        imagecopyresampled($reduzida, $imagem, 0, 0, 0, 0, self::LOGO_LARGURA, $altura, imagesx($imagem), imagesy($imagem));
        imagefilter($reduzida, IMG_FILTER_GRAYSCALE);

        if (! is_dir(dirname($destino))) {
            mkdir(dirname($destino), 0755, true);
        }
        imagepng($reduzida, $destino);

        return $destino;
    }
}
