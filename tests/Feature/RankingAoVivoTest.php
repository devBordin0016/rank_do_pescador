<?php

use App\Enums\Modalidade;
use App\Enums\StatusTorneio;
use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioInscricao;
use App\Models\User;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

/** Torneio em andamento com o link público "codigo-de-teste" */
function torneioComLink(array $atributos = []): Torneio
{
    return Torneio::factory()->emAndamento()->create(['link_publico_token' => 'codigo-de-teste'] + $atributos);
}

function inscrever(Torneio $torneio, string $nome): TorneioInscricao
{
    return TorneioInscricao::create([
        'torneio_id' => $torneio->id,
        'pescador_id' => Pescador::factory()->create(['nome' => $nome, 'apelido' => null])->id,
    ]);
}

it('shows the live ranking to anyone with the link, without logging in', function () {
    $torneio = torneioComLink(['nome' => 'Super Torneio de Vara Lisa']);
    registrarPeixe(inscrever($torneio, 'Ana Ribeiro'), 3250);

    get(route('ao-vivo', 'codigo-de-teste'))
        ->assertOk()
        ->assertSee('Super Torneio de Vara Lisa')
        ->assertSee('Ana Ribeiro')
        ->assertSee('3,250');
});

it('does not open with a wrong code', function () {
    torneioComLink();

    get(route('ao-vivo', 'outro-codigo'))->assertNotFound();
});

it('does not open a draft torneio even if it has a code', function () {
    Torneio::factory()->create(['link_publico_token' => 'codigo-de-teste']);

    get(route('ao-vivo', 'codigo-de-teste'))->assertNotFound();
});

it('keeps showing the final result after the torneio ends', function () {
    $torneio = torneioComLink();
    registrarPeixe(inscrever($torneio, 'Ana Ribeiro'), 3250);
    $torneio->update(['status' => StatusTorneio::Encerrado, 'encerrado_em' => now()]);

    get(route('ao-vivo', 'codigo-de-teste'))
        ->assertOk()
        ->assertSee('Resultado final')
        ->assertSee('Ana Ribeiro');
});

it('stops opening once the admin turns the link off', function () {
    $torneio = torneioComLink();
    actingAs(User::factory()->admin()->create());

    Livewire::test('pages::torneios.index')->call('desativarLink', $torneio->id);

    expect($torneio->fresh()->link_publico_token)->toBeNull();
    auth()->logout();
    get(route('ao-vivo', 'codigo-de-teste'))->assertNotFound();
});

it('tells whoever is already watching that the link was turned off', function () {
    $torneio = torneioComLink();
    $tela = Livewire::test('pages::ao-vivo.index', ['codigo' => 'codigo-de-teste']);

    $torneio->desativarLinkPublico();

    $tela->call('$refresh')->assertSee('Link encerrado');
});

it('gives a new working link when the admin generates it again', function () {
    $torneio = torneioComLink(['link_publico_token' => null]);
    actingAs(User::factory()->admin()->create());

    Livewire::test('pages::torneios.index')->call('gerarLink', $torneio->id);

    $codigo = $torneio->fresh()->link_publico_token;
    expect($codigo)->not->toBeNull();
    get(route('ao-vivo', $codigo))->assertOk();
});

it('does not generate a public link for a draft torneio', function () {
    $torneio = Torneio::factory()->create();
    actingAs(User::factory()->admin()->create());

    Livewire::test('pages::torneios.index')->call('gerarLink', $torneio->id);

    expect($torneio->fresh()->link_publico_token)->toBeNull();
});

it('does not let an operator turn the link off', function () {
    $torneio = torneioComLink();
    actingAs(User::factory()->operador()->create());

    Livewire::test('pages::torneios.index')->assertForbidden();

    expect($torneio->fresh()->link_publico_token)->toBe('codigo-de-teste');
});

it('shows who climbed since the end of the previous stage', function () {
    $torneio = torneioComLink(['tempo_atual' => 2]);
    $ana = inscrever($torneio, 'Ana Ribeiro');
    $beto = inscrever($torneio, 'Beto Souza');
    registrarPeixe($ana, 3000, etapa: 1);
    registrarPeixe($beto, 1000, etapa: 1);
    registrarPeixe($beto, 4000, etapa: 2);

    Livewire::test('pages::ao-vivo.index', ['codigo' => 'codigo-de-teste'])
        ->assertSeeInOrder(['▲1', 'Beto Souza', '▼1', 'Ana Ribeiro']);
});

it('marks the biggest fish prizes and who is left out for being on the podium', function () {
    $torneio = torneioComLink(['maior_peixe_exclui_podio' => 1]);
    registrarPeixe(inscrever($torneio, 'Ana Ribeiro'), 5000);
    registrarPeixe(inscrever($torneio, 'Beto Souza'), 4000);

    $html = Livewire::test('pages::ao-vivo.index', ['codigo' => 'codigo-de-teste'])
        ->call('mostrarAba', 'maior_peixe')
        ->html();

    expect($html)->toMatch('/Ana Ribeiro.*no pódio.*Beto Souza.*1º prêmio/s');
});

it('shows each team member with their own weight and fish count under the team', function () {
    $torneio = torneioComLink(['modalidade' => Modalidade::Equipe, 'pescadores_por_equipe' => 2]);
    [$equipe] = criarEquipesNoTorneio($torneio, 1);
    [$primeiro, $segundo] = $equipe->integrantes()->with('pescador')->orderBy('id')->get();
    registrarPeixe($primeiro, 4000);
    registrarPeixe($primeiro, 1000);
    registrarPeixe($segundo, 1500);

    $tela = Livewire::test('pages::ao-vivo.index', ['codigo' => 'codigo-de-teste']);

    $tela->assertSeeInOrder([
        'Equipe 1', '6,500',
        $primeiro->pescador->nome_exibicao, '5,000',
        $segundo->pescador->nome_exibicao, '1,500',
    ]);

    expect($tela->call('mostrarAba', 'quantidade')->html())
        ->toMatch('/Equipe 1.*3.*peixes.*'.preg_quote($primeiro->pescador->nome_exibicao, '/').'.*2.*peixes.*'.preg_quote($segundo->pescador->nome_exibicao, '/').'.*1.*peixe/s');
});

it('shows the sponsor logos in the corner of the page', function () {
    torneioComLink();
    config(['parceiros' => [
        ['nome' => 'Pernil & Cia', 'logo' => 'images/parceiros/web/pernil-e-cia.png', 'telefone' => '(11) 2265-6155', 'instagram' => 'pernilcia'],
        ['nome' => 'Butch 2428', 'logo' => 'images/parceiros/web/butch-2428.png', 'telefone' => null, 'instagram' => null],
    ]]);

    get(route('ao-vivo', 'codigo-de-teste'))
        ->assertSee('images/parceiros/web/pernil-e-cia.png', false)
        ->assertSee('alt="Pernil &amp; Cia"', false)
        ->assertSee('images/parceiros/web/butch-2428.png', false);
});

it('leaves the sponsors out when there are none', function () {
    torneioComLink();
    config(['parceiros' => []]);

    get(route('ao-vivo', 'codigo-de-teste'))->assertDontSee('images/parceiros', false);
});

it('shows the ranking as it was at the end of a chosen stage', function () {
    $torneio = torneioComLink(['tempo_atual' => 2]);
    $ana = inscrever($torneio, 'Ana Ribeiro');
    registrarPeixe($ana, 3000, etapa: 1);
    registrarPeixe($ana, 2000, etapa: 2);

    Livewire::test('pages::ao-vivo.index', ['codigo' => 'codigo-de-teste'])
        ->call('mostrarEtapa', 1)
        ->assertSee('3,000')
        ->assertDontSee('5,000');
});
