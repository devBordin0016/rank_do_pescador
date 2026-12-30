<?php

use App\Jobs\ImprimirComprovante;
use App\Models\Configuracao;
use App\Models\Peixe;
use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioCaptura;
use App\Models\TorneioComprovante;
use App\Models\TorneioEquipe;
use App\Models\TorneioInscricao;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    Queue::fake();

    $this->torneio = Torneio::factory()->emAndamento()->emEquipes()->create(['nome' => 'Super Torneio', 'link_publico_token' => 'abc123']);
    $this->torneio->iniciarEtapa(1);

    $equipe = TorneioEquipe::create(['torneio_id' => $this->torneio->id, 'nome' => 'Equipe 1', 'ordem' => 1]);
    $this->wado = TorneioInscricao::create([
        'torneio_id' => $this->torneio->id,
        'equipe_id' => $equipe->id,
        'pescador_id' => Pescador::factory()->create(['nome' => 'Waldemar', 'apelido' => 'Wado'])->id,
    ]);
    $this->murilo = TorneioInscricao::create([
        'torneio_id' => $this->torneio->id,
        'equipe_id' => $equipe->id,
        'pescador_id' => Pescador::factory()->create(['nome' => 'Murilo', 'apelido' => null])->id,
    ]);

    $this->tilapia = Peixe::create(['nome' => 'Tilápia', 'ativo' => true]);
    $this->carpa = Peixe::create(['nome' => 'Carpa', 'ativo' => true]);

    $this->operador = User::factory()->operador()->create(['name' => 'Operador Zé']);
    actingAs($this->operador);

    Configuracao::definir(Configuracao::IMPRESSAO_ATIVA, '1');
});

function pesar($tela, TorneioInscricao $ins, Peixe $peixe, string $peso)
{
    return $tela->call('selecionar', $ins->id)->set('peixeId', $peixe->id)->set('peso', $peso)->call('registrar');
}

it('queues a two-copy receipt with the weighing, totals and operator right after weighing', function () {
    TorneioCaptura::create(['torneio_id' => $this->torneio->id, 'inscricao_id' => $this->murilo->id, 'peixe_id' => $this->carpa->id, 'peso_gramas' => 4075, 'tempo' => 1]);

    pesar(Livewire::test('pages::pesagem.index'), $this->wado, $this->tilapia, '1,775');

    $captura = TorneioCaptura::where('inscricao_id', $this->wado->id)->sole();
    $comprovante = TorneioComprovante::sole();

    expect($comprovante->tipo)->toBe(TorneioComprovante::PESAGEM)
        ->and($comprovante->captura_id)->toBe($captura->id)
        ->and($comprovante->status)->toBe(TorneioComprovante::PENDENTE)
        ->and($comprovante->dados)->toMatchArray([
            'torneio' => 'Super Torneio',
            'numero' => $captura->id,
            'etapa' => 1,
            'pescador' => 'Wado',
            'equipe' => 'Equipe 1',
            'peixe' => 'Tilápia',
            'peso_g' => 1775,
            'total_pescador_g' => 1775,
            'qtd_pescador' => 1,
            'total_equipe_g' => 5850,
            'operador' => 'Operador Zé',
        ]);

    Queue::assertPushed(ImprimirComprovante::class, fn ($job) => $job->comprovanteId === $comprovante->id);
});

it('prints nothing while printing is switched off', function () {
    Configuracao::definir(Configuracao::IMPRESSAO_ATIVA, '0');

    pesar(Livewire::test('pages::pesagem.index'), $this->wado, $this->tilapia, '1,775');

    expect(TorneioCaptura::count())->toBe(1)
        ->and(TorneioComprovante::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('does not print a weighing that was blocked as a repeated click', function () {
    $tela = Livewire::test('pages::pesagem.index');
    pesar($tela, $this->wado, $this->tilapia, '1,775');
    pesar($tela, $this->wado, $this->tilapia, '1,775');

    expect(TorneioCaptura::count())->toBe(1)
        ->and(TorneioComprovante::count())->toBe(1);
});

it('prints a correction receipt with the weight before and after and the reason', function () {
    $captura = TorneioCaptura::create(['torneio_id' => $this->torneio->id, 'inscricao_id' => $this->wado->id, 'peixe_id' => $this->tilapia->id, 'peso_gramas' => 1775, 'tempo' => 1]);

    Livewire::test('pages::pesagem.index')
        ->call('abrirCorrecao', $captura->id)
        ->set('editPeixeId', $this->carpa->id)
        ->set('editPeso', '1,575')
        ->set('motivo', 'Digitado errado')
        ->call('salvarCorrecao');

    $dados = TorneioComprovante::where('tipo', TorneioComprovante::CORRECAO)->sole()->dados;
    expect($dados['antes'])->toBe(['peixe' => 'Tilápia', 'peso_g' => 1775])
        ->and($dados['depois'])->toBe(['peixe' => 'Carpa', 'peso_g' => 1575])
        ->and($dados['motivo'])->toBe('Digitado errado')
        ->and($dados['total_pescador_g'])->toBe(1575);
});

it('prints a cancellation receipt with the reason and the totals without the cancelled fish', function () {
    $captura = TorneioCaptura::create(['torneio_id' => $this->torneio->id, 'inscricao_id' => $this->wado->id, 'peixe_id' => $this->tilapia->id, 'peso_gramas' => 1775, 'tempo' => 1]);

    Livewire::test('pages::pesagem.index')
        ->call('abrirCorrecao', $captura->id)
        ->set('motivo', 'Pesagem duplicada')
        ->call('cancelarCaptura');

    $dados = TorneioComprovante::where('tipo', TorneioComprovante::CANCELAMENTO)->sole()->dados;
    expect($dados['peso_g'])->toBe(1775)
        ->and($dados['motivo'])->toBe('Pesagem duplicada')
        ->and($dados['total_pescador_g'])->toBe(0);
});

it('puts the public ranking link in the QR code only when the public address is filled in', function () {
    $tela = Livewire::test('pages::pesagem.index');
    pesar($tela, $this->wado, $this->tilapia, '1,775');

    Configuracao::definir(Configuracao::ENDERECO_PUBLICO, 'https://abc-def.trycloudflare.com');
    pesar($tela, $this->wado, $this->tilapia, '2,000');

    [$semEndereco, $comEndereco] = TorneioComprovante::orderBy('id')->get();
    expect($semEndereco->dados['link'])->toBeNull()
        ->and($comEndereco->dados['link'])->toBe('https://abc-def.trycloudflare.com'.route('ao-vivo', 'abc123', false));
});

it('keeps the weighing and marks the receipt as failed when the print queue is broken', function () {
    Queue::fakeExcept(ImprimirComprovante::class);
    config(['queue.default' => 'fila-que-nao-existe']);

    pesar(Livewire::test('pages::pesagem.index'), $this->wado, $this->tilapia, '1,775')
        ->assertHasNoErrors();

    expect(TorneioCaptura::count())->toBe(1)
        ->and(TorneioComprovante::sole()->status)->toBe(TorneioComprovante::ERRO);
});

it('lets any operator reprint the last receipt of a weighing', function () {
    pesar(Livewire::test('pages::pesagem.index'), $this->wado, $this->tilapia, '1,775');
    $comprovante = TorneioComprovante::sole();
    $comprovante->marcarErro('Impressora sem papel');

    Livewire::test('pages::pesagem.index')->call('reimprimir', $comprovante->captura_id);

    expect($comprovante->fresh()->status)->toBe(TorneioComprovante::PENDENTE);
    Queue::assertPushed(ImprimirComprovante::class, 2);
});

it('prints a second copy on demand even for a weighing made while printing was off', function () {
    Configuracao::definir(Configuracao::IMPRESSAO_ATIVA, '0');
    $captura = TorneioCaptura::create(['torneio_id' => $this->torneio->id, 'inscricao_id' => $this->wado->id, 'peixe_id' => $this->tilapia->id, 'peso_gramas' => 1775, 'tempo' => 1]);
    $cancelada = TorneioCaptura::create(['torneio_id' => $this->torneio->id, 'inscricao_id' => $this->wado->id, 'peixe_id' => $this->tilapia->id, 'peso_gramas' => 900, 'tempo' => 1, 'cancelada_em' => now(), 'motivo_cancelamento' => 'Duplicada']);

    Livewire::test('pages::pesagem.index')
        ->call('reimprimir', $captura->id)
        ->call('reimprimir', $cancelada->id);

    expect(TorneioComprovante::where('captura_id', $captura->id)->sole()->tipo)->toBe(TorneioComprovante::PESAGEM)
        ->and(TorneioComprovante::where('captura_id', $cancelada->id)->sole()->dados)->toMatchArray(['tipo' => 'cancelamento', 'motivo' => 'Duplicada']);
    Queue::assertPushed(ImprimirComprovante::class, 2);
});

it('lets only the administrator switch printing, set the public address and print a test page', function () {
    Livewire::test('pages::pesagem.index')->set('impressaoAtiva', false)->assertForbidden();
    Livewire::test('pages::pesagem.index')->call('salvarEnderecoPublico')->assertForbidden();
    Livewire::test('pages::pesagem.index')->call('imprimirPaginaDeTeste')->assertForbidden();
    expect(Configuracao::impressaoAtiva())->toBeTrue();

    actingAs(User::factory()->admin()->create());
    Livewire::test('pages::pesagem.index')
        ->set('impressaoAtiva', false)
        ->set('enderecoPublico', 'abc-def.trycloudflare.com/qualquer/coisa')
        ->call('salvarEnderecoPublico')
        ->assertHasNoErrors()
        ->call('imprimirPaginaDeTeste');

    expect(Configuracao::impressaoAtiva())->toBeFalse()
        ->and(Configuracao::enderecoPublico())->toBe('https://abc-def.trycloudflare.com')
        ->and(TorneioComprovante::where('tipo', TorneioComprovante::TESTE)->count())->toBe(1);
});

it('rejects an invalid public address', function () {
    actingAs(User::factory()->admin()->create());

    Livewire::test('pages::pesagem.index')
        ->set('enderecoPublico', 'http://não é um link')
        ->call('salvarEnderecoPublico')
        ->assertHasErrors('enderecoPublico');

    expect(Configuracao::enderecoPublico())->toBeNull();
});
