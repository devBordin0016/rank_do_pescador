<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // admin = faz tudo | operador = registra a pesagem
            $table->string('perfil', 20)->default('operador')->after('email');

            // Usuário inativo não entra e não executa nada no sistema
            $table->boolean('ativo')->default(true)->after('perfil')->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['ativo']);
            $table->dropColumn(['perfil', 'ativo']);
        });
    }
};
