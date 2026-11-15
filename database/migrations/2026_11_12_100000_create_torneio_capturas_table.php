<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Torneio em andamento:
     *  - torneios: controle do tempo atual (contagem regressiva / troca de raia)
     *  - torneio_inscricoes: desistência e substituição
     *  - torneio_capturas: cada peixe pesado
     *  - torneio_capturas_historico: quem corrigiu/cancelou uma pesagem e o que mudou
     */
    public function up(): void
    {
        Schema::table('torneios', function (Blueprint $table) {
            $table->unsignedTinyInteger('tempo_atual')->nullable()->after('duracao_tempo_min');
            $table->dateTime('tempo_atual_inicio')->nullable()->after('tempo_atual');
        });

        Schema::table('torneio_inscricoes', function (Blueprint $table) {
            $table->dateTime('desistiu_em')->nullable()->after('situacao');
            $table->foreignId('pescador_original_id')->nullable()->after('desistiu_em')
                ->constrained('pescadores')->nullOnDelete();     // quem saiu numa substituição
            $table->dateTime('substituido_em')->nullable()->after('pescador_original_id');
        });

        Schema::create('torneio_capturas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('torneio_id')->constrained('torneios')->cascadeOnDelete();
            $table->foreignId('inscricao_id')->constrained('torneio_inscricoes')->cascadeOnDelete();
            $table->foreignId('peixe_id')->constrained('peixes')->restrictOnDelete();
            $table->unsignedInteger('peso_gramas');                       // 4,850 kg = 4850
            $table->unsignedTinyInteger('tempo');                         // tempo em que foi pesado
            $table->unsignedSmallInteger('raia')->nullable();             // raia do pescador naquele tempo
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('cancelada_em')->nullable();
            $table->foreignId('cancelada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_cancelamento', 200)->nullable();
            $table->timestamps();

            $table->index(['torneio_id', 'cancelada_em']);
        });

        Schema::create('torneio_capturas_historico', function (Blueprint $table) {
            $table->id();
            $table->foreignId('captura_id')->constrained('torneio_capturas')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('acao', 20);                                   // corrigida | cancelada
            $table->json('antes')->nullable();
            $table->json('depois')->nullable();
            $table->string('motivo', 200)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('torneio_capturas_historico');
        Schema::dropIfExists('torneio_capturas');

        Schema::table('torneio_inscricoes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pescador_original_id');
            $table->dropColumn(['desistiu_em', 'substituido_em']);
        });

        Schema::table('torneios', function (Blueprint $table) {
            $table->dropColumn(['tempo_atual', 'tempo_atual_inicio']);
        });
    }
};
