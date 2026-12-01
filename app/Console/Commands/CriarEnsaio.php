<?php

namespace App\Console\Commands;

use App\Enums\Modalidade;
use App\Enums\StatusTorneio;
use App\Models\Peixe;
use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioCaptura;
use App\Models\TorneioEtapa;
use App\Models\TorneioInscricao;
use App\Models\TorneioPremio;
use App\Models\TorneioRaia;
use App\Models\User;
use App\Support\DistribuicaoRaias;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Monta um torneio de treino igual ao do dia (20 duplas, 4 etapas, almoço depois da Etapa 2):
 *   php artisan torneio:ensaio               rascunho pronto para iniciar (treinar o fluxo real)
 *   php artisan torneio:ensaio --raias=30    escolhe quantas raias ficam em jogo (padrão 40)
 *   php artisan torneio:ensaio --simular     já inicia, com Etapas 1 e 2 feitas e a 3 rodando, cheio de peixes
 *   php artisan torneio:ensaio --apagar      apaga o torneio de ensaio e os pescadores fictícios
 *
 * Só mexe no que ele mesmo cria: o torneio com o nome NOME_TORNEIO e os pescadores da cidade CIDADE.
 */
class CriarEnsaio extends Command
{
    public const NOME_TORNEIO = 'Ensaio Geral – Vara Lisa';

    /** Marca dos pescadores fictícios (é por ela que o --apagar encontra quem remover) */
    public const CIDADE = 'Ensaio';

    public const DUPLAS = 20;

    protected $signature = 'torneio:ensaio
        {--raias=40 : Quantas raias ficam em jogo (no mínimo uma por dupla)}
        {--simular : Inicia o torneio e simula as Etapas 1 e 2 concluídas e a 3 rodando, com peixes pesados}
        {--apagar : Apaga o torneio de ensaio e os pescadores fictícios}
        {--force : Recria o ensaio sem perguntar, se ele já existir}';

    protected $description = 'Cria (ou apaga) um torneio de ensaio com 20 duplas fictícias para treinar';

    /** Espécies criadas só se não houver nenhum peixe ativo cadastrado */
    private const ESPECIES = ['Tambaqui', 'Pacu', 'Tambacu', 'Pintado', 'Carpa', 'Piauçu'];

    private const NOMES = [
        'Carlos Mendes', 'José Pereira', 'Ana Ribeiro', 'Paulo Souza', 'Marcos Lima', 'Tiago Alves', 'Rafael Costa', 'Bruno Dias',
        'Edson Rocha', 'Luiz Fernandes', 'Juliana Martins', 'Rodrigo Nunes', 'Fábio Teixeira', 'Gustavo Reis', 'André Moreira', 'Sérgio Cardoso',
        'Diego Barbosa', 'Mateus Lopes', 'Renato Gomes', 'Vinícius Araújo', 'Leandro Pinto', 'Felipe Castro', 'Antônio Silva', 'Joaquim Melo',
        'Ricardo Freitas', 'Hugo Batista', 'Cláudio Ramos', 'Wagner Duarte', 'Patrícia Lima', 'Roberta Campos', 'Marcelo Vieira', 'Otávio Prado',
        'Gilberto Assis', 'Caio Monteiro', 'Nelson Farias', 'Igor Peixoto', 'Rogério Brandão', 'Luan Moura', 'Thiago Neves', 'Danilo Couto',
    ];

    public function handle(): int
    {
        if ($this->option('apagar')) {
            [$torneios, $pescadores] = self::apagar();
            $this->info("Ensaio apagado: {$torneios} torneio(s) e {$pescadores} pescador(es) fictício(s).");

            return self::SUCCESS;
        }

        $raias = (int) $this->option('raias');
        if ($raias < self::DUPLAS || $raias > 200) {
            $this->error('Use de '.self::DUPLAS.' a 200 raias (no mínimo uma por dupla).');

            return self::FAILURE;
        }

        if ($this->option('simular') && Torneio::emAndamento()) {
            $this->error('Já existe um torneio em andamento ("'.Torneio::emAndamento()->nome.'"). Encerre-o antes de simular o ensaio.');

            return self::FAILURE;
        }

        if (Torneio::where('nome', self::NOME_TORNEIO)->exists()) {
            if (! $this->option('force') && ! $this->confirm('O ensaio já existe. Apagar e criar de novo?', true)) {
                $this->warn('Nada foi alterado.');

                return self::FAILURE;
            }
            self::apagar();
        }

        $torneio = DB::transaction(fn () => $this->criarRascunho($raias));

        if ($this->option('simular')) {
            DB::transaction(fn () => $this->simular($torneio));
        }

        $this->mostrarResumo($torneio->fresh());

        return self::SUCCESS;
    }

    /**
     * Apaga o torneio de ensaio (inscrições, equipes, raias, etapas e pesagens vão junto)
     * e os pescadores fictícios que não estão em nenhum outro torneio.
     *
     * @return array{0:int, 1:int} [torneios apagados, pescadores apagados]
     */
    public static function apagar(): array
    {
        return DB::transaction(function () {
            $torneios = Torneio::where('nome', self::NOME_TORNEIO)->get();
            $torneios->each->delete();

            $emUso = TorneioInscricao::pluck('pescador_id');
            $pescadores = Pescador::where('cidade', self::CIDADE)->whereNotIn('id', $emUso)->delete();

            return [$torneios->count(), $pescadores];
        });
    }

    private function criarRascunho(int $raias): Torneio
    {
        $torneio = Torneio::create([
            'nome' => self::NOME_TORNEIO,
            'data' => '2026-12-12',
            'hora_inicio' => '08:00',
            'qtd_raias' => $raias,
            'qtd_tempos' => 4,
            'duracao_tempo_min' => 100,
            'almoco_apos_etapa' => 2,
            'almoco_duracao_min' => 70,
            'maior_peixe_exclui_podio' => 3,
            'modalidade' => Modalidade::Equipe,
            'pescadores_por_equipe' => 2,
            'status' => StatusTorneio::Rascunho,
        ]);

        foreach (array_chunk(self::NOMES, 2) as $i => $dupla) {
            $equipe = $torneio->equipes()->create([
                'nome' => sprintf('Dupla %02d', $i + 1),
                'ordem' => $i + 1,
            ]);

            foreach ($dupla as $j => $nome) {
                // Celular é obrigatório e único: número claramente falso (00000000001 a 00000000040)
                $pescador = Pescador::firstOrCreate(
                    ['celular' => sprintf('%011d', $i * 2 + $j + 1)],
                    ['nome' => $nome, 'cidade' => self::CIDADE, 'uf' => 'SP', 'ativo' => true],
                );
                TorneioInscricao::create(['torneio_id' => $torneio->id, 'pescador_id' => $pescador->id, 'equipe_id' => $equipe->id]);
            }
        }

        (new DistribuicaoRaias($torneio))->sortearTodos();

        $premios = [
            ['peso', 1, 'Troféu + R$ 1.500'], ['peso', 2, 'Troféu + R$ 1.000'], ['peso', 3, 'Troféu + R$ 500'],
            ['quantidade', 1, 'Troféu + R$ 300'],
            ['maior_peixe', 1, 'Troféu + R$ 400'], ['maior_peixe', 2, 'Medalha + R$ 200'], ['maior_peixe', 3, 'Medalha'],
        ];
        foreach ($premios as [$categoria, $colocacao, $descricao]) {
            TorneioPremio::create(['torneio_id' => $torneio->id, 'categoria' => $categoria, 'colocacao' => $colocacao, 'descricao' => $descricao]);
        }

        return $torneio;
    }

    /**
     * Inicia o torneio como se o dia estivesse no meio da Etapa 3:
     * Etapa 1 e 2 concluídas (com almoço depois da 2) e a 3 começada há 30 minutos.
     */
    private function simular(Torneio $torneio): void
    {
        $agora = CarbonImmutable::now()->startOfMinute();
        $inicio3 = $agora->subMinutes(30);
        $fim2 = $inicio3->subMinutes(70);
        $inicio2 = $fim2->subMinutes(100);
        $fim1 = $inicio2->subMinutes(10);
        $inicio1 = $fim1->subMinutes(100);

        $janelas = [
            1 => [$inicio1, $fim1],
            2 => [$inicio2, $fim2],
            3 => [$inicio3, $inicio3->addMinutes(100)],
        ];

        $torneio->update([
            'status' => StatusTorneio::EmAndamento,
            'iniciado_em' => $inicio1->subMinutes(15),
            'link_publico_token' => Torneio::novoCodigoLinkPublico(),
            'tempo_atual' => 3,
        ]);

        foreach ($janelas as $numero => [$inicio, $fim]) {
            TorneioEtapa::create(['torneio_id' => $torneio->id, 'numero' => $numero, 'iniciada_em' => $inicio, 'termina_em' => $fim]);
        }

        $peixes = $this->peixes();
        $operador = User::where('ativo', true)->orderBy('id')->value('id');
        $inscricoes = $torneio->inscricoes()->get();
        $raiaDaEquipe = TorneioRaia::where('torneio_id', $torneio->id)->get()->keyBy(fn ($r) => $r->equipe_id.'-'.$r->tempo);

        // Mais peixes nas etapas completas; a Etapa 3 ainda está no começo
        foreach ([1 => 50, 2 => 50, 3 => 20] as $etapa => $quantos) {
            [$inicio, $fim] = $janelas[$etapa];
            $limite = min($fim, $agora);

            for ($n = 0; $n < $quantos; $n++) {
                $inscricao = $inscricoes->random();
                $hora = $inicio->addSeconds(random_int(60, max(60, (int) $inicio->diffInSeconds($limite))));

                $captura = new TorneioCaptura([
                    'torneio_id' => $torneio->id,
                    'inscricao_id' => $inscricao->id,
                    'peixe_id' => $peixes->random()->id,
                    'peso_gramas' => $this->pesoAleatorio(),
                    'tempo' => $etapa,
                    'raia' => $raiaDaEquipe->get($inscricao->equipe_id.'-'.$etapa)?->raia,
                    'registrado_por' => $operador,
                ]);
                $captura->created_at = $hora;
                $captura->updated_at = $hora;
                $captura->save();
            }
        }

        // Algumas pesagens canceladas, para aparecerem no relatório
        TorneioCaptura::where('torneio_id', $torneio->id)->inRandomOrder()->limit(3)->get()
            ->each(fn (TorneioCaptura $c) => $c->update([
                'cancelada_em' => $c->created_at->addMinutes(2),
                'cancelada_por' => $operador,
                'motivo_cancelamento' => 'Peso digitado errado (ensaio)',
            ]));
    }

    /** Pesos de pesqueiro: a maioria entre 1 e 4 kg, alguns grandes, raros acima de 8 kg */
    private function pesoAleatorio(): int
    {
        $sorte = random_int(1, 100);

        return match (true) {
            $sorte <= 70 => random_int(800, 4000),
            $sorte <= 95 => random_int(4000, 7000),
            default => random_int(7000, 9000),
        };
    }

    /** @return Collection<int, Peixe> */
    private function peixes(): Collection
    {
        $ativos = Peixe::where('ativo', true)->get();

        if ($ativos->isNotEmpty()) {
            return $ativos;
        }

        return collect(self::ESPECIES)->map(fn (string $nome) => Peixe::firstOrCreate(['nome' => $nome], ['ativo' => true]));
    }

    private function mostrarResumo(Torneio $torneio): void
    {
        $this->info('Ensaio criado: "'.$torneio->nome.'"');
        $this->table(['Item', 'Situação'], [
            ['Duplas', self::DUPLAS.' (40 pescadores fictícios, cidade "'.self::CIDADE.'")'],
            ['Raias em jogo', $torneio->qtd_raias.' (sorteadas nas 4 etapas)'],
            ['Etapas', '4 de 1h40, almoço depois da Etapa 2'],
            ['Prêmios', 'Peso 1º–3º, quantidade 1º, maior peixe 1º–3º (pódio de 3 fora do maior peixe)'],
            ['Situação', $torneio->status->label().($torneio->isEmAndamento() ? ' – Etapa 3 rodando, '.$torneio->capturas()->count().' pesagens' : '')],
        ]);

        if ($torneio->isEmAndamento()) {
            $this->line('Link público: '.route('ao-vivo', $torneio->link_publico_token));
        } else {
            $this->line('Abra Torneios → "'.$torneio->nome.'" → Continuar, confira e clique em Iniciar torneio.');
        }

        $this->line('Para apagar tudo depois: php artisan torneio:ensaio --apagar');
    }
}
