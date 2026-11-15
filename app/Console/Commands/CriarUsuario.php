<?php

namespace App\Console\Commands;

use App\Enums\Perfil;
use App\Models\User;
use Illuminate\Console\Command;

use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * Cria um usuário pelo terminal:
 *   php artisan usuario:criar
 */
class CriarUsuario extends Command
{
    protected $signature = 'usuario:criar';

    protected $description = 'Cria um usuário de acesso ao sistema (administrador ou operador)';

    public function handle(): int
    {
        $nome = text(label: 'Nome completo', required: true);

        $email = text(
            label: 'E-mail',
            required: true,
            validate: function (string $valor) {
                if (! filter_var($valor, FILTER_VALIDATE_EMAIL)) {
                    return 'E-mail inválido.';
                }

                if (User::where('email', mb_strtolower($valor))->exists()) {
                    return 'Já existe um usuário com esse e-mail.';
                }

                return null;
            },
        );

        $senha = password(
            label: 'Senha (mínimo 8 caracteres)',
            required: true,
            validate: fn (string $valor) => mb_strlen($valor) < 8
                ? 'A senha precisa ter pelo menos 8 caracteres.'
                : null,
        );

        $perfil = select(
            label: 'Perfil',
            options: Perfil::opcoes(),
            default: Perfil::Admin->value,
        );

        $user = User::create([
            'name' => $nome,
            'email' => mb_strtolower($email),
            'password' => $senha, // o Model criptografa sozinho
            'perfil' => $perfil,
            'ativo' => true,
        ]);

        $this->info("Usuário {$user->name} criado como {$user->perfil->label()}.");

        return self::SUCCESS;
    }
}
