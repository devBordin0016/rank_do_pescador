<?php

namespace App\Enums;

enum StatusTorneio: string
{
    case Rascunho = 'rascunho';
    case EmAndamento = 'em_andamento';
    case Encerrado = 'encerrado';

    public function label(): string
    {
        return match ($this) {
            self::Rascunho => 'Rascunho',
            self::EmAndamento => 'Em andamento',
            self::Encerrado => 'Encerrado',
        };
    }

    /** Cor do selo (badge) do Flux */
    public function cor(): string
    {
        return match ($this) {
            self::Rascunho => 'amber',
            self::EmAndamento => 'green',
            self::Encerrado => 'zinc',
        };
    }
}
