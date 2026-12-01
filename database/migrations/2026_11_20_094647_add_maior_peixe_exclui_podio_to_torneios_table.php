<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Regra opcional do prêmio de maior peixe: quem ficou entre os N primeiros do
 * ranking de peso não leva o prêmio de maior peixe (ele passa para o próximo).
 * Vazio = regra desligada (o maior peixe leva, mesmo estando no pódio).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('torneios', function (Blueprint $table) {
            $table->unsignedTinyInteger('maior_peixe_exclui_podio')->nullable()->after('almoco_duracao_min');
        });
    }

    public function down(): void
    {
        Schema::table('torneios', function (Blueprint $table) {
            $table->dropColumn('maior_peixe_exclui_podio');
        });
    }
};
