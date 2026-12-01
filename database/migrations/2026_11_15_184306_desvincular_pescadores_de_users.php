<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pescador deixa de ter login: vira só um cadastro.
 *
 *  - pescadores ganha nome e ativo (copiados do usuário ligado a ele)
 *  - pescadores perde o vínculo com users, e os usuários de perfil pescador são apagados
 *  - torneio_inscricoes perde os campos de substituição (a substituição saiu do sistema)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pescadores', function (Blueprint $table) {
            $table->string('nome')->nullable()->after('id');
            $table->boolean('ativo')->default(true)->after('foto')->index();
        });

        // Copia nome e situação do usuário de cada pescador
        foreach (DB::table('pescadores')->get(['id', 'user_id']) as $pescador) {
            $user = DB::table('users')->where('id', $pescador->user_id)->first(['name', 'ativo']);

            DB::table('pescadores')->where('id', $pescador->id)->update([
                'nome' => $user->name ?? 'Pescador '.$pescador->id,
                'ativo' => $user->ativo ?? true,
            ]);
        }

        Schema::table('pescadores', function (Blueprint $table) {
            $table->string('nome')->nullable(false)->change();
        });

        // Solta o vínculo em passos separados (o SQLite dos testes exige essa ordem)
        Schema::table('pescadores', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });
        Schema::table('pescadores', function (Blueprint $table) {
            $table->dropUnique(['user_id']);
        });
        Schema::table('pescadores', function (Blueprint $table) {
            $table->dropColumn('user_id');
        });

        // Só depois de soltar o vínculo (antes, apagar o usuário apagaria o pescador junto)
        DB::table('users')->where('perfil', 'pescador')->delete();

        Schema::table('torneio_inscricoes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pescador_original_id');
            $table->dropColumn('substituido_em');
        });
    }

    /**
     * Volta a estrutura antiga. Os logins apagados dos pescadores não voltam.
     */
    public function down(): void
    {
        Schema::table('torneio_inscricoes', function (Blueprint $table) {
            $table->foreignId('pescador_original_id')->nullable()->after('desistiu_em')
                ->constrained('pescadores')->nullOnDelete();
            $table->dateTime('substituido_em')->nullable()->after('pescador_original_id');
        });

        Schema::table('pescadores', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('id')->constrained('users')->cascadeOnDelete();
            $table->dropIndex(['ativo']);
            $table->dropColumn(['nome', 'ativo']);
        });
    }
};
