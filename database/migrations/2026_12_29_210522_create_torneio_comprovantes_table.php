<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comprovantes impressos na impressora térmica (pesagem, correção, cancelamento e página de teste).
 * "dados" guarda o conteúdo do jeito que estava na hora: a reimpressão sai igual à original.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('torneio_comprovantes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('torneio_id')->nullable()->constrained('torneios')->cascadeOnDelete();
            $table->foreignId('captura_id')->nullable()->constrained('torneio_capturas')->cascadeOnDelete();
            $table->string('tipo', 20);                       // pesagem | correcao | cancelamento | teste
            $table->json('dados');
            $table->string('status', 20)->default('pendente'); // pendente | impresso | erro
            $table->unsignedSmallInteger('tentativas')->default(0);
            $table->string('erro', 500)->nullable();
            $table->dateTime('impresso_em')->nullable();
            $table->foreignId('solicitado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['torneio_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('torneio_comprovantes');
    }
};
