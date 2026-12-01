<?php

namespace Database\Factories;

use App\Models\Pescador;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Pescador>
 */
class PescadorFactory extends Factory
{
    /**
     * Pescador ativo com celular único.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nome' => fake()->name(),
            'ativo' => true,
            'apelido' => null,
            'data_nascimento' => '1985-06-15',
            'celular' => '119'.fake()->unique()->numerify('########'),
            'cidade' => 'Atibaia',
            'uf' => 'SP',
        ];
    }

    public function inativo(): static
    {
        return $this->state(fn (array $attributes) => [
            'ativo' => false,
        ]);
    }
}
