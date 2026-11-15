<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Recebe qualquer foto e salva um quadrado padronizado:
 *  1. corrige a rotação de foto de celular
 *  2. recorta no centro em formato quadrado
 *  3. redimensiona para 600 x 600 px
 *  4. salva em WebP (arquivo leve) no disco "public"
 *
 * Usa a extensão GD do PHP (já vem no PHP, sem pacote extra).
 * Será reaproveitada nas fotos dos pescadores.
 */
class FotoQuadrada
{
    public const TAMANHO = 600;

    /**
     * @return string Caminho salvo (ex.: "peixes/9b1c...webp")
     */
    public static function salvar(UploadedFile $arquivo, string $pasta): string
    {
        $origem = @imagecreatefromstring(file_get_contents($arquivo->getRealPath()));

        if ($origem === false) {
            throw new RuntimeException('Não foi possível ler a imagem enviada.');
        }

        $origem = self::corrigirRotacao($origem, $arquivo->getRealPath());

        $largura = imagesx($origem);
        $altura = imagesy($origem);
        $lado = min($largura, $altura);

        // Ponto de corte centralizado
        $x = (int) (($largura - $lado) / 2);
        $y = (int) (($altura - $lado) / 2);

        $destino = imagecreatetruecolor(self::TAMANHO, self::TAMANHO);

        // Fundo branco para PNG com transparência
        imagefill($destino, 0, 0, imagecolorallocate($destino, 255, 255, 255));

        imagecopyresampled($destino, $origem, 0, 0, $x, $y, self::TAMANHO, self::TAMANHO, $lado, $lado);

        ob_start();
        imagewebp($destino, null, 82);
        $conteudo = ob_get_clean();

        imagedestroy($origem);
        imagedestroy($destino);

        $caminho = trim($pasta, '/').'/'.Str::uuid().'.webp';

        Storage::disk('public')->put($caminho, $conteudo);

        return $caminho;
    }

    public static function apagar(?string $caminho): void
    {
        if ($caminho) {
            Storage::disk('public')->delete($caminho);
        }
    }

    /**
     * Fotos de celular vêm "deitadas" com a rotação anotada no EXIF.
     */
    private static function corrigirRotacao(\GdImage $imagem, string $arquivo): \GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $imagem;
        }

        $exif = @exif_read_data($arquivo);
        $orientacao = $exif['Orientation'] ?? 1;

        $girada = match ($orientacao) {
            3 => imagerotate($imagem, 180, 0),
            6 => imagerotate($imagem, -90, 0),
            8 => imagerotate($imagem, 90, 0),
            default => null,
        };

        if ($girada) {
            imagedestroy($imagem);

            return $girada;
        }

        return $imagem;
    }
}
