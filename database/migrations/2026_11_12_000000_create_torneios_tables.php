<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Estrutura completa do torneio:
     *
     * torneios            → dados, tempos, modalidade, status
     * torneio_equipes     → equipes montadas/sorteadas NAQUELE torneio
     * torneio_inscricoes  → pescador inscrito no torneio (e a equipe dele, se houver)
     * torneio_raias       → raia de cada inscrito em cada tempo
     * torneio_premios     → premiação por categoria e colocação
     */
    public function up(): void
    {
        Schema::create('torneios', function (Blueprint $table) {
            $table->id();
            $table->string('nome', 120);
            $table->date('data');
            $table->time('hora_inicio');
            $table->unsignedSmallInteger('qtd_raias');
            $table->unsignedTinyInteger('qtd_tempos');
            $table->unsignedSmallInteger('duracao_tempo_min');          // duração de cada tempo, em minutos
            $table->string('modalidade', 20)->default('individual');     // individual | equipe
            $table->unsignedTinyInteger('pescadores_por_equipe')->nullable();
            $table->string('status', 20)->default('rascunho')->index();   // rascunho | em_andamento | encerrado
            $table->dateTime('iniciado_em')->nullable();
            $table->dateTime('encerrado_em')->nullable();
            $table->foreignId('criado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('torneio_equipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('torneio_id')->constrained('torneios')->cascadeOnDelete();
            $table->string('nome', 80);
            $table->unsignedSmallInteger('ordem')->default(0);
            $table->timestamps();
        });

        Schema::create('torneio_inscricoes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('torneio_id')->constrained('torneios')->cascadeOnDelete();
            $table->foreignId('pescador_id')->constrained('pescadores')->restrictOnDelete();
            $table->foreignId('equipe_id')->nullable()->constrained('torneio_equipes')->nullOnDelete();
            $table->string('situacao', 20)->default('ativo');             // ativo | desistiu
            $table->timestamps();

            $table->unique(['torneio_id', 'pescador_id']);
        });

        Schema::create('torneio_raias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('torneio_id')->constrained('torneios')->cascadeOnDelete();
            $table->foreignId('inscricao_id')->constrained('torneio_inscricoes')->cascadeOnDelete();
            $table->unsignedTinyInteger('tempo');                         // 1, 2, 3...
            $table->unsignedSmallInteger('raia');                         // 1 .. qtd_raias
            $table->timestamps();

            $table->unique(['inscricao_id', 'tempo']);                    // 1 raia por pescador em cada tempo
            $table->unique(['torneio_id', 'tempo', 'raia']);              // 1 pescador por raia em cada tempo
        });

        Schema::create('torneio_premios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('torneio_id')->constrained('torneios')->cascadeOnDelete();
            $table->string('categoria', 20);                              // peso | quantidade | maior_peixe
            $table->unsignedTinyInteger('colocacao');                     // 1, 2, 3...
            $table->string('descricao', 200);
            $table->timestamps();

            $table->unique(['torneio_id', 'categoria', 'colocacao']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('torneio_premios');
        Schema::dropIfExists('torneio_raias');
        Schema::dropIfExists('torneio_inscricoes');
        Schema::dropIfExists('torneio_equipes');
        Schema::dropIfExists('torneios');
    }
};
