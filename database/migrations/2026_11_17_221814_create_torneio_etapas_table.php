<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Relógio das etapas comandado pelo operador.
 *
 *  - torneio_etapas: hora real em que cada etapa começou e termina (ajustável)
 *  - torneios: almoço depois de qual etapa e duração prevista (só para a prévia e para a tela)
 *  - torneios.tempo_atual_inicio sai: a hora de início fica em torneio_etapas
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('torneio_etapas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('torneio_id')->constrained('torneios')->cascadeOnDelete();
            $table->unsignedTinyInteger('numero');                        // 1, 2, 3...
            $table->dateTime('iniciada_em');                              // hora do clique em "Iniciar Etapa N" (corrigível)
            $table->dateTime('termina_em');                               // início + duração, com prorrogações e encerramento antecipado
            $table->foreignId('iniciada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['torneio_id', 'numero']);
        });

        Schema::table('torneios', function (Blueprint $table) {
            $table->unsignedTinyInteger('almoco_apos_etapa')->nullable()->after('duracao_tempo_min');
            $table->unsignedSmallInteger('almoco_duracao_min')->nullable()->after('almoco_apos_etapa');
        });

        // Guarda a etapa que estava rodando nos torneios antigos
        $antigos = DB::table('torneios')->whereNotNull('tempo_atual')->whereNotNull('tempo_atual_inicio')->get();
        foreach ($antigos as $t) {
            $inicio = Carbon::parse($t->tempo_atual_inicio);

            DB::table('torneio_etapas')->insert([
                'torneio_id' => $t->id,
                'numero' => $t->tempo_atual,
                'iniciada_em' => $inicio,
                'termina_em' => $inicio->copy()->addMinutes($t->duracao_tempo_min),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::table('torneios', function (Blueprint $table) {
            $table->dropColumn('tempo_atual_inicio');
        });
    }

    public function down(): void
    {
        Schema::table('torneios', function (Blueprint $table) {
            $table->dateTime('tempo_atual_inicio')->nullable()->after('tempo_atual');
            $table->dropColumn(['almoco_apos_etapa', 'almoco_duracao_min']);
        });

        Schema::dropIfExists('torneio_etapas');
    }
};
