<?php

namespace App\Enums;

/**
 * Perfis de acesso ao sistema.
 *
 * - Admin: faz tudo (cadastros, torneios, usuários, relatórios).
 * - Operador: registra a pesagem dos peixes para os pescadores.
 * - Pescador: só acompanha o ranking do torneio pelo celular.
 *             É cadastrado na tela Pescadores, nunca na tela Usuários.
 */
enum Perfil: string
{
    case Admin = 'admin';
    case Operador = 'operador';
    case Pescador = 'pescador';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Administrador',
            self::Operador => 'Operador',
            self::Pescador => 'Pescador',
        };
    }

    /**
     * Perfis da equipe do pesqueiro (tela Usuários e comando usuario:criar).
     *
     * @return array<int, self>
     */
    public static function equipe(): array
    {
        return [self::Admin, self::Operador];
    }

    /**
     * Lista para selects da equipe: ['admin' => 'Administrador', ...]
     * O pescador fica de fora de propósito.
     *
     * @return array<string, string>
     */
    public static function opcoes(): array
    {
        $opcoes = [];

        foreach (self::equipe() as $perfil) {
            $opcoes[$perfil->value] = $perfil->label();
        }

        return $opcoes;
    }
}
