<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Código do link público do ranking ao vivo (/ao-vivo/{código}).
 * Gerado ao iniciar o torneio; null = link desativado (ou torneio ainda em rascunho).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('torneios', function (Blueprint $table) {
            $table->string('link_publico_token', 64)->nullable()->unique()->after('encerrado_em');
        });
    }

    public function down(): void
    {
        Schema::table('torneios', function (Blueprint $table) {
            $table->dropUnique(['link_publico_token']);
        });

        Schema::table('torneios', function (Blueprint $table) {
            $table->dropColumn('link_publico_token');
        });
    }
};
