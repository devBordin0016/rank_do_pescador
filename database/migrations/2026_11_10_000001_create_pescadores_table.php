<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dados do pescador. Nome, e-mail, senha e ativo/inativo
     * ficam na tabela users (perfil = pescador), que cuida do login.
     */
    public function up(): void
    {
        Schema::create('pescadores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('apelido', 40)->nullable();
            $table->date('data_nascimento')->nullable();
            $table->string('celular', 11)->unique(); // só números: 11987654321
            $table->string('cidade', 80)->nullable();
            $table->char('uf', 2)->nullable();
            $table->string('foto')->nullable();      // storage/app/public/pescadores
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pescadores');
    }
};
