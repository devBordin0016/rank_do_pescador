<?php

use App\Models\Peixe;
use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioCaptura;
use App\Models\TorneioEquipe;
use App\Models\TorneioInscricao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Monta $quantas equipes completas no torneio, com pescadores novos.
 *
 * @return array<int, TorneioEquipe>
 */
function criarEquipesNoTorneio(Torneio $torneio, int $quantas): array
{
    $equipes = [];

    for ($i = 1; $i <= $quantas; $i++) {
        $equipe = $torneio->equipes()->create(['nome' => "Equipe {$i}", 'ordem' => $i]);

        foreach (Pescador::factory()->count($torneio->pescadores_por_equipe)->create() as $pescador) {
            TorneioInscricao::create([
                'torneio_id' => $torneio->id,
                'pescador_id' => $pescador->id,
                'equipe_id' => $equipe->id,
            ]);
        }

        $equipes[] = $equipe;
    }

    return $equipes;
}

/** Registra a pesagem de um peixe para o inscrito (na Etapa 1, se não disser outra) */
function registrarPeixe(TorneioInscricao $inscricao, int $gramas, ?Peixe $peixe = null, int $etapa = 1): TorneioCaptura
{
    return TorneioCaptura::create([
        'torneio_id' => $inscricao->torneio_id,
        'inscricao_id' => $inscricao->id,
        'peixe_id' => ($peixe ?? Peixe::firstOrCreate(['nome' => 'Tambaqui'], ['ativo' => true]))->id,
        'peso_gramas' => $gramas,
        'tempo' => $etapa,
    ]);
}
