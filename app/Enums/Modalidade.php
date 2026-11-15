<?php

namespace App\Enums;

enum Modalidade: string
{
    case Individual = 'individual';
    case Equipe = 'equipe';

    public function label(): string
    {
        return match ($this) {
            self::Individual => 'Individual',
            self::Equipe => 'Equipes',
        };
    }

    /**
     * Nome do tipo de equipe pelo tamanho: 2 => Duplas, 4 => Quartetos...
     */
    public static function nomeDoTamanho(?int $tamanho): string
    {
        return match ($tamanho) {
            2 => 'Duplas',
            3 => 'Trios',
            4 => 'Quartetos',
            5 => 'Quintetos',
            null => 'Equipes',
            default => "Equipes de {$tamanho}",
        };
    }
}
