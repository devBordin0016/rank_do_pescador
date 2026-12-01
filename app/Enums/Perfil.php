<?php

namespace App\Enums;

/**
 * Perfis de acesso ao sistema.
 *
 * - Admin: faz tudo (cadastros, torneios, usuários, relatórios).
 * - Operador: registra a pesagem dos peixes para os pescadores.
 *
 * Pescador não é usuário: é só um cadastro (tela Pescadores), sem login.
 */
enum Perfil: string
{
    case Admin = 'admin';
    case Operador = 'operador';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Administrador',
            self::Operador => 'Operador',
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
     * Lista para selects: ['admin' => 'Administrador', 'operador' => 'Operador']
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
