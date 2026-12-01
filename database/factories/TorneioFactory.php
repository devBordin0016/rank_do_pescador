<?php

namespace Database\Factories;

use App\Enums\Modalidade;
use App\Enums\StatusTorneio;
use App\Models\Torneio;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Torneio>
 */
class TorneioFactory extends Factory
{
    /**
     * Torneio em rascunho, individual, 4 etapas de 1h40.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nome' => 'Torneio '.fake()->words(2, true),
            'data' => now()->toDateString(),
            'hora_inicio' => '08:00',
            'qtd_raias' => 40,
            'qtd_tempos' => 4,
            'duracao_tempo_min' => 100,
            'modalidade' => Modalidade::Individual,
            'status' => StatusTorneio::Rascunho,
        ];
    }

    /** Iniciado, mas ninguém clicou em "Iniciar Etapa 1" ainda */
    public function emAndamento(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => StatusTorneio::EmAndamento,
            'iniciado_em' => now(),
        ]);
    }

    /** Torneio em equipes (duplas por padrão) */
    public function emEquipes(int $porEquipe = 2): static
    {
        return $this->state(fn (array $attributes) => [
            'modalidade' => Modalidade::Equipe,
            'pescadores_por_equipe' => $porEquipe,
        ]);
    }

    /** Almoço depois da Etapa 2, com 70 minutos previstos */
    public function comAlmoco(int $aposEtapa = 2, int $minutos = 70): static
    {
        return $this->state(fn (array $attributes) => [
            'almoco_apos_etapa' => $aposEtapa,
            'almoco_duracao_min' => $minutos,
        ]);
    }
}
