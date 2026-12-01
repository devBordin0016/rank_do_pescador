<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Histórico de ocorrências de cada inscrito: quem marcou a desistência e quem desfez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('torneio_inscricao_ocorrencias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inscricao_id')->constrained('torneio_inscricoes')->cascadeOnDelete();
            $table->string('acao', 30);                                   // desistiu | desistencia_desfeita
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['inscricao_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('torneio_inscricao_ocorrencias');
    }
};
