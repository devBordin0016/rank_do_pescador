<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Raia da equipe: em torneio por equipes, a equipe inteira pesca junta numa raia.
 *
 *  - torneio individual: a raia continua sendo da inscrição (inscricao_id)
 *  - torneio em equipes: a raia passa a ser da equipe (equipe_id) e inscricao_id fica vazio
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('torneio_raias', function (Blueprint $table) {
            $table->foreignId('equipe_id')->nullable()->after('inscricao_id')
                ->constrained('torneio_equipes')->cascadeOnDelete();
            $table->unsignedBigInteger('inscricao_id')->nullable()->change();

            $table->unique(['equipe_id', 'tempo']);                       // 1 raia por equipe em cada etapa
        });
    }

    public function down(): void
    {
        Schema::table('torneio_raias', function (Blueprint $table) {
            $table->dropUnique(['equipe_id', 'tempo']);
        });
        Schema::table('torneio_raias', function (Blueprint $table) {
            $table->dropConstrainedForeignId('equipe_id');
        });
    }
};
