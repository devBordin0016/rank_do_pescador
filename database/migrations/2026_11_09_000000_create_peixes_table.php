<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Espécies de peixe que podem ser pesadas nos torneios.
     */
    public function up(): void
    {
        Schema::create('peixes', function (Blueprint $table) {
            $table->id();
            $table->string('nome', 80)->unique();
            $table->string('foto')->nullable(); // caminho em storage/app/public/peixes
            $table->boolean('ativo')->default(true)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('peixes');
    }
};
