<?php

namespace App\Support;

/**
 * Peso guardado em gramas (inteiro) para não ter erro de arredondamento.
 */
class Peso
{
    public const MAXIMO_GRAMAS = 99999; // 99,999 kg por peixe

    /**
     * "4,850" | "4.850" | "4,85" | "4" => 4850 gramas. Inválido => null.
     * Vírgula ou ponto valem como separador dos gramas.
     */
    public static function paraGramas(?string $texto): ?int
    {
        $texto = trim(str_replace([' ', 'kg', 'KG', 'Kg'], '', (string) $texto));

        if (! preg_match('/^(\d{1,2})(?:[.,](\d{1,3}))?$/', $texto, $m)) {
            return null;
        }

        $gramas = ((int) $m[1]) * 1000 + (int) str_pad($m[2] ?? '0', 3, '0');

        return $gramas >= 1 && $gramas <= self::MAXIMO_GRAMAS ? $gramas : null;
    }

    /** 4850 => "4,850 kg" */
    public static function formatar(?int $gramas, bool $comUnidade = true): string
    {
        $texto = number_format(((int) $gramas) / 1000, 3, ',', '.');

        return $comUnidade ? $texto.' kg' : $texto;
    }
}
