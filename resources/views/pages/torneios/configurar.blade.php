<?php

use App\Enums\Modalidade;
use App\Enums\StatusTorneio;
use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioInscricao;
use App\Support\DistribuicaoRaias;
use Flux\Flux;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Criação/configuração do torneio em etapas.
 * Etapas: dados → pescadores → equipes (se for em equipe) → raias → premiação → conferência/início.
 */
new #[Title('Novo torneio')] class extends Component {
    public const ETAPAS = [
        'dados' => 'Dados e etapas',
        'pescadores' => 'Pescadores',
        'equipes' => 'Equipes',
        'raias' => 'Raias',
        'premiacao' => 'Premiação',
        'conferencia' => 'Conferência',
    ];

    #[Locked]
    public ?int $torneioId = null;

    #[Locked]
    public string $etapa = 'dados';

    // ---- Etapa 1: dados e tempos ----
    public string $nome = '';
    public string $data = '';
    public $qtd_raias = 40;
    public string $hora_inicio = '08:00';
    public $qtd_tempos = 4;
    public $duracao_horas = 2;
    public $duracao_minutos = 0;
    public $almoco_apos_etapa = '';   // '' = sem almoço
    public $almoco_horas = 1;
    public $almoco_minutos = 0;
    public string $modalidade = 'individual';
    public $pescadores_por_equipe = 4;

    // ---- Etapa 2: pescadores ----
    public string $busca = '';

    public function mount(?Torneio $torneio = null, string $etapa = 'dados'): void
    {
        $this->autorizar();

        if ($torneio?->exists) {
            if (! $torneio->isRascunho()) {
                $this->voltarParaLista("O torneio \"{$torneio->nome}\" já foi iniciado e não pode mais ser alterado.");
                return;
            }

            $this->torneioId = $torneio->id;
            $this->nome = $torneio->nome;
            $this->data = $torneio->data->format('Y-m-d');
            $this->qtd_raias = $torneio->qtd_raias;
            $this->hora_inicio = substr((string) $torneio->hora_inicio, 0, 5);
            $this->qtd_tempos = $torneio->qtd_tempos;
            $this->duracao_horas = intdiv($torneio->duracao_tempo_min, 60);
            $this->duracao_minutos = $torneio->duracao_tempo_min % 60;
            $this->almoco_apos_etapa = $torneio->almoco_apos_etapa ? (string) $torneio->almoco_apos_etapa : '';
            if ($torneio->almoco_duracao_min) {
                $this->almoco_horas = intdiv($torneio->almoco_duracao_min, 60);
                $this->almoco_minutos = $torneio->almoco_duracao_min % 60;
            }
            $this->modalidade = $torneio->modalidade->value;
            $this->pescadores_por_equipe = $torneio->pescadores_por_equipe ?? 4;
        } else {
            $this->data = now()->format('Y-m-d');
        }

        $this->etapa = array_key_exists($etapa, self::ETAPAS) && $this->torneioId ? $etapa : 'dados';

        if ($this->etapa === 'equipes' && ! $torneio?->isEquipe()) {
            $this->etapa = 'raias';
        }

        $this->carregarPremios();
    }

    private function autorizar(): void
    {
        abort_unless(auth()->user()?->ativo && auth()->user()->isAdmin(), 403);
    }

    #[Computed]
    public function torneio(): ?Torneio
    {
        return $this->torneioId ? Torneio::find($this->torneioId) : null;
    }

    /** Mensagem do erro de "torneio não está mais em rascunho" (tratado em exception()) */
    private const NAO_EDITAVEL = 'Este torneio não está mais em rascunho.';

    /** O torneio precisa continuar em rascunho para ser alterado */
    private function torneioEditavel(): Torneio
    {
        $t = Torneio::findOrFail($this->torneioId);
        abort_unless($t->isRascunho(), 403, self::NAO_EDITAVEL);

        return $t;
    }

    /**
     * Erros de "outra tela mexeu no mesmo torneio" viram aviso amigável em vez de
     * tela de erro. Em todos os casos nada errado é gravado.
     *  - o torneio foi iniciado em outra tela  → volta para a lista de Torneios
     *  - equipe/inscrição sumiu (refeita em outra tela) → recarrega e avisa
     *  - duas pessoas gravaram a mesma raia ao mesmo tempo → recarrega e avisa
     */
    public function exception(\Throwable $e, callable $stopPropagation): void
    {
        if ($e instanceof HttpException && $e->getStatusCode() === 403 && $e->getMessage() === self::NAO_EDITAVEL) {
            $this->voltarParaLista('Este torneio já foi iniciado em outra tela e não pode mais ser alterado.');
            $stopPropagation();

            return;
        }

        $mudou = $e instanceof ModelNotFoundException
            || ($e instanceof HttpException && $e->getStatusCode() === 404);

        if ($mudou || $e instanceof UniqueConstraintViolationException) {
            $this->recarregarDados();
            Flux::toast(variant: 'warning', duration: 8000, text: $mudou
                ? 'As equipes ou inscrições mudaram em outra tela. A tela foi atualizada, confira.'
                : 'Outra pessoa alterou a grade ao mesmo tempo. A grade foi atualizada, confira e digite de novo.');
            $stopPropagation();
        }
    }

    private function voltarParaLista(string $aviso): void
    {
        session()->flash('torneio_aviso', $aviso);
        $this->redirectRoute('torneios.index', navigate: true);
    }

    /** Descarta o que foi lido do banco nesta requisição, para a tela mostrar o estado atual */
    private function recarregarDados(): void
    {
        unset(
            $this->torneio, $this->inscritos, $this->equipes, $this->grade,
            $this->linhasGrade, $this->celulasVazias, $this->semEquipe,
        );
    }

    private function irPara(string $etapa): void
    {
        $this->redirectRoute('torneios.configurar', ['torneio' => $this->torneioId, 'etapa' => $etapa], navigate: true);
    }

    // =====================================================================
    // Etapa 1: Dados e tempos
    // =====================================================================

    private function duracaoTotal(): int
    {
        return ((int) $this->duracao_horas) * 60 + (int) $this->duracao_minutos;
    }

    /** Minutos que dá para escolher na duração da etapa e do almoço: 0, 5, 10... 55 */
    public const MINUTOS = [0, 5, 10, 15, 20, 25, 30, 35, 40, 45, 50, 55];

    /** Almoço depois de qual etapa (null = sem almoço ou etapa que não existe) */
    private function almocoApos(): ?int
    {
        $apos = (int) $this->almoco_apos_etapa;

        return $apos >= 1 && $apos < (int) $this->qtd_tempos ? $apos : null;
    }

    private function almocoDuracao(): int
    {
        return ((int) $this->almoco_horas) * 60 + (int) $this->almoco_minutos;
    }

    /** Se diminuir as etapas e o almoço ficar depois da última, volta para "Sem almoço" */
    public function updatedQtdTempos(): void
    {
        if ($this->almoco_apos_etapa !== '' && ! $this->almocoApos()) {
            $this->almoco_apos_etapa = '';
        }
        $this->resetValidation('almoco_apos_etapa');
    }

    /** Ex.: "1 h 10 min" (prévia do almoço) */
    public function almocoDuracaoTexto(): string
    {
        return $this->formatarDuracao($this->almocoDuracao());
    }

    /** Prévia das etapas enquanto digita */
    #[Computed]
    public function previaTempos(): array
    {
        return Torneio::calcularTempos(
            $this->hora_inicio,
            (int) $this->qtd_tempos,
            $this->duracaoTotal(),
            $this->almocoApos(),
            $this->almocoDuracao(),
        );
    }

    public function salvarDados(): void
    {
        $this->autorizar();
        $this->nome = trim(preg_replace('/\s+/', ' ', $this->nome));

        $this->validate([
            'nome' => ['required', 'string', 'max:120'],
            'data' => ['required', 'date'],
            'qtd_raias' => ['required', 'integer', 'min:1', 'max:2000'],
            'hora_inicio' => ['required', 'date_format:H:i'],
            'qtd_tempos' => ['required', 'integer', 'min:1', 'max:20'],
            'duracao_horas' => ['required', 'integer', 'min:0', 'max:12'],
            'duracao_minutos' => ['required', 'integer', Rule::in(self::MINUTOS)],
            'almoco_apos_etapa' => ['nullable', 'integer', 'min:1', 'lt:qtd_tempos'],
            'almoco_horas' => ['required', 'integer', 'min:0', 'max:5'],
            'almoco_minutos' => ['required', 'integer', Rule::in(self::MINUTOS)],
            'modalidade' => ['required', Rule::enum(Modalidade::class)],
            'pescadores_por_equipe' => [Rule::requiredIf($this->modalidade === 'equipe'), 'nullable', 'integer', 'min:2', 'max:50'],
        ], [
            'nome.required' => 'Dê um nome para o torneio.',
            'data.required' => 'Informe a data do torneio.',
            'qtd_raias.min' => 'O torneio precisa de pelo menos 1 raia.',
            'qtd_raias.max' => 'Máximo de 2000 raias.',
            'hora_inicio.date_format' => 'Use o formato 08:00.',
            'almoco_apos_etapa.lt' => 'O almoço precisa ser antes da última etapa.',
            'qtd_tempos.min' => 'O torneio precisa de pelo menos 1 etapa.',
            'qtd_tempos.max' => 'Máximo de 20 etapas.',
            'pescadores_por_equipe.required' => 'Informe quantos pescadores tem cada equipe.',
            'pescadores_por_equipe.min' => 'Uma equipe precisa de pelo menos 2 pescadores.',
        ]);

        $duracao = $this->duracaoTotal();
        if ($duracao < 10) {
            $this->addError('duracao_horas', 'Cada etapa precisa ter pelo menos 10 minutos.');
            return;
        }

        $dados = [
            'nome' => $this->nome,
            'data' => $this->data,
            'hora_inicio' => $this->hora_inicio,
            'qtd_raias' => (int) $this->qtd_raias,
            'qtd_tempos' => (int) $this->qtd_tempos,
            'duracao_tempo_min' => $duracao,
            'almoco_apos_etapa' => $this->almocoApos(),
            'almoco_duracao_min' => $this->almocoApos() ? $this->almocoDuracao() : null,
            'modalidade' => $this->modalidade,
            'pescadores_por_equipe' => $this->modalidade === 'equipe' ? (int) $this->pescadores_por_equipe : null,
        ];

        if (! $this->torneioId) {
            $torneio = Torneio::create($dados + [
                'status' => StatusTorneio::Rascunho,
                'criado_por' => auth()->id(),
            ]);
            $this->torneioId = $torneio->id;

            Flux::toast(variant: 'success', text: 'Rascunho do torneio criado.');
            $this->irPara('pescadores');
            return;
        }

        $torneio = $this->torneioEditavel();
        $inscritos = $torneio->inscricoes()->count();

        // Individual: 1 pescador por raia. Equipes: 1 equipe por raia.
        $porRaia = $dados['pescadores_por_equipe'] ?? 1;
        if ($dados['qtd_raias'] * $porRaia < $inscritos) {
            $this->addError('qtd_raias', $porRaia > 1
                ? "Já existem {$inscritos} pescadores inscritos ({$porRaia} por equipe). Precisa de pelo menos ".((int) ceil($inscritos / $porRaia)).' raias.'
                : "Já existem {$inscritos} pescadores inscritos. O número de raias não pode ser menor que isso.");
            return;
        }

        DB::transaction(function () use ($torneio, $dados) {
            $mudouEquipes = $torneio->modalidade->value !== $dados['modalidade']
                || (int) $torneio->pescadores_por_equipe !== (int) $dados['pescadores_por_equipe'];
            // Mudar a modalidade também muda quem é dono da raia (pescador ou equipe)
            $mudouRaias = $mudouEquipes
                || (int) $torneio->qtd_tempos !== $dados['qtd_tempos']
                || (int) $torneio->qtd_raias !== $dados['qtd_raias'];

            // Se a regra mudou, as equipes/raias montadas antes deixam de valer
            if ($mudouEquipes && $torneio->equipes()->exists()) {
                $torneio->equipes()->delete();
                Flux::toast(variant: 'warning', text: 'A modalidade mudou: as equipes montadas foram desfeitas.');
            }
            if ($mudouRaias && $torneio->raias()->exists()) {
                $torneio->raias()->delete();
                Flux::toast(variant: 'warning', text: 'Raias ou etapas mudaram: a distribuição de raias foi apagada.');
            }

            $torneio->update($dados);
        });

        Flux::toast(variant: 'success', text: 'Dados do torneio salvos.');
        $this->irPara('pescadores');
    }

    // =====================================================================
    // Etapa 2: Pescadores
    // =====================================================================

    #[Computed]
    public function inscritos()
    {
        if (! $this->torneioId) {
            return collect();
        }

        return TorneioInscricao::query()
            ->select('torneio_inscricoes.*')
            ->join('pescadores', 'pescadores.id', '=', 'torneio_inscricoes.pescador_id')
            ->with('pescador')
            ->where('torneio_inscricoes.torneio_id', $this->torneioId)
            ->orderBy('pescadores.nome')
            ->get();
    }

    #[Computed]
    public function disponiveis()
    {
        if (! $this->torneioId) {
            return collect();
        }

        $busca = trim($this->busca);
        $numeros = Pescador::limparCelular($busca);

        return Pescador::query()
            ->select('pescadores.*')
            ->where('pescadores.ativo', true)
            ->whereNotIn('pescadores.id', TorneioInscricao::where('torneio_id', $this->torneioId)->select('pescador_id'))
            ->when($busca !== '', function ($q) use ($busca, $numeros) {
                $q->where(function ($q) use ($busca, $numeros) {
                    $q->where('pescadores.nome', 'like', "%{$busca}%")
                      ->orWhere('pescadores.apelido', 'like', "%{$busca}%");
                    if (strlen($numeros) >= 3) {
                        $q->orWhere('pescadores.celular', 'like', "%{$numeros}%");
                    }
                });
            })
            ->orderBy('pescadores.nome')
            ->limit(30)
            ->get();
    }

    #[Computed]
    public function totalDisponiveis(): int
    {
        if (! $this->torneioId) {
            return 0;
        }

        return Pescador::query()
            ->where('pescadores.ativo', true)
            ->whereNotIn('pescadores.id', TorneioInscricao::where('torneio_id', $this->torneioId)->select('pescador_id'))
            ->count();
    }

    public function inscrever(int $pescadorId): void
    {
        $this->autorizar();
        $torneio = $this->torneioEditavel();

        if ($torneio->inscricoes()->count() >= $torneio->vagas()) {
            Flux::toast(variant: 'danger', text: "O torneio já está completo: {$torneio->vagas()} vagas em {$torneio->qtd_raias} raias.");
            return;
        }

        $pescador = Pescador::findOrFail($pescadorId);
        if (! $pescador->ativo) {
            Flux::toast(variant: 'danger', text: 'Pescador inativo não pode ser inscrito.');
            return;
        }

        TorneioInscricao::firstOrCreate([
            'torneio_id' => $torneio->id,
            'pescador_id' => $pescador->id,
        ]);
    }

    public function inscreverTodos(): void
    {
        $this->autorizar();
        $torneio = $this->torneioEditavel();

        $vagas = $torneio->vagas() - $torneio->inscricoes()->count();
        if ($vagas <= 0) {
            Flux::toast(variant: 'danger', text: 'Não há vagas livres.');
            return;
        }

        $ids = Pescador::query()
            ->where('pescadores.ativo', true)
            ->whereNotIn('pescadores.id', TorneioInscricao::where('torneio_id', $torneio->id)->select('pescador_id'))
            ->orderBy('pescadores.nome')
            ->limit($vagas)
            ->pluck('pescadores.id');

        foreach ($ids as $id) {
            TorneioInscricao::firstOrCreate(['torneio_id' => $torneio->id, 'pescador_id' => $id]);
        }

        $sobra = $this->totalDisponiveis;
        Flux::toast(
            variant: 'success',
            text: $sobra > 0
                ? "{$ids->count()} inscritos. Acabaram as vagas: {$sobra} pescadores ficaram de fora."
                : "{$ids->count()} pescadores inscritos.",
        );
    }

    public function remover(int $inscricaoId): void
    {
        $this->autorizar();
        $torneio = $this->torneioEditavel();

        $torneio->inscricoes()->whereKey($inscricaoId)->delete(); // apaga junto as raias dele
    }

    /** Mensagem de erro quando a conta das equipes não fecha (ou null se estiver ok) */
    #[Computed]
    public function problemaEquipes(): ?string
    {
        $t = $this->torneio;
        if (! $t || ! $t->isEquipe()) {
            return null;
        }

        $n = $this->inscritos->count();
        $por = (int) $t->pescadores_por_equipe;
        $sobra = $n % $por;

        if ($n === 0 || $sobra === 0) {
            return null;
        }

        $faltam = $por - $sobra;

        return "Com {$n} inscritos em equipes de {$por}, sobram {$sobra} pescador(es). "
            ."Inscreva mais {$faltam} ou remova {$sobra} para fechar as equipes.";
    }

    public function avancarPescadores(): void
    {
        $this->autorizar();
        $torneio = $this->torneioEditavel();
        $n = $torneio->inscricoes()->count();

        if ($n === 0) {
            Flux::toast(variant: 'danger', text: 'Inscreva pelo menos um pescador.');
            return;
        }

        if ($torneio->isEquipe()) {
            $por = (int) $torneio->pescadores_por_equipe;
            if ($n < $por) {
                Flux::toast(variant: 'danger', text: "Para equipes de {$por}, inscreva pelo menos {$por} pescadores.");
                return;
            }
            if ($n % $por !== 0) {
                Flux::toast(variant: 'danger', text: $this->problemaEquipes);
                return;
            }
        }

        $this->irPara($torneio->isEquipe() ? 'equipes' : 'raias');
    }

    // =====================================================================
    // Etapa 3: Equipes (só torneio em equipes)
    // =====================================================================

    #[Computed]
    public function equipes()
    {
        if (! $this->torneioId) {
            return collect();
        }

        return \App\Models\TorneioEquipe::query()
            ->where('torneio_id', $this->torneioId)
            ->with(['integrantes' => fn ($q) => $q->with('pescador')])
            ->orderBy('ordem')
            ->get();
    }

    /** Inscritos que ainda não estão em nenhuma equipe */
    #[Computed]
    public function semEquipe()
    {
        return $this->inscritos->whereNull('equipe_id')->values();
    }

    /** Problemas que impedem avançar (lista vazia = tudo certo) */
    #[Computed]
    public function problemasEquipes(): array
    {
        $t = $this->torneio;
        if (! $t || ! $t->isEquipe()) {
            return [];
        }

        $por = (int) $t->pescadores_por_equipe;
        $esperadas = intdiv($this->inscritos->count(), $por);
        $erros = [];

        if ($this->equipes->isEmpty()) {
            return ['Sorteie ou monte as equipes para continuar.'];
        }
        if ($this->equipes->count() !== $esperadas) {
            $erros[] = "Devem existir {$esperadas} equipes, mas existem {$this->equipes->count()}.";
        }
        if ($this->semEquipe->count() > 0) {
            $erros[] = "{$this->semEquipe->count()} pescador(es) ainda sem equipe.";
        }
        foreach ($this->equipes as $eq) {
            $n = $eq->integrantes->count();
            if ($n !== $por) {
                $erros[] = "\"{$eq->nome}\" tem {$n} integrante(s); precisa ter {$por}.";
            }
        }
        $nomes = $this->equipes->map(fn ($e) => mb_strtolower(trim($e->nome)));
        if ($nomes->contains('')) {
            $erros[] = 'Toda equipe precisa de um nome.';
        }
        if ($nomes->filter()->duplicates()->isNotEmpty()) {
            $erros[] = 'Existem equipes com o mesmo nome.';
        }

        return $erros;
    }

    /** Sorteia todas as equipes de uma vez (pode repetir quantas vezes quiser) */
    public function sortearEquipes(): void
    {
        $this->autorizar();
        $torneio = $this->torneioEditavel();
        abort_unless($torneio->isEquipe(), 400);

        $por = (int) $torneio->pescadores_por_equipe;
        $inscricoes = $torneio->inscricoes()->get()->shuffle();

        if ($inscricoes->count() === 0 || $inscricoes->count() % $por !== 0) {
            Flux::toast(variant: 'danger', text: 'A quantidade de inscritos não fecha com o tamanho das equipes. Ajuste no passo Pescadores.');
            return;
        }

        DB::transaction(function () use ($torneio, $inscricoes, $por) {
            // Mantém os nomes já dados, na mesma ordem
            $nomesAntigos = $torneio->equipes()->pluck('nome')->values();
            $torneio->inscricoes()->update(['equipe_id' => null]);
            $torneio->equipes()->delete();

            foreach ($inscricoes->chunk($por)->values() as $i => $grupo) {
                $equipe = $torneio->equipes()->create([
                    'nome' => $nomesAntigos[$i] ?? 'Equipe '.($i + 1),
                    'ordem' => $i + 1,
                ]);
                TorneioInscricao::whereIn('id', $grupo->pluck('id'))->update(['equipe_id' => $equipe->id]);
            }
        });

        Flux::toast(variant: 'success', text: 'Equipes sorteadas.');
    }

    /** Modo manual: cria as equipes vazias para você preencher */
    public function montarDoZero(): void
    {
        $this->autorizar();
        $torneio = $this->torneioEditavel();
        abort_unless($torneio->isEquipe(), 400);

        $qtd = intdiv($torneio->inscricoes()->count(), (int) $torneio->pescadores_por_equipe);

        DB::transaction(function () use ($torneio, $qtd) {
            $torneio->inscricoes()->update(['equipe_id' => null]);
            $torneio->equipes()->delete();
            for ($i = 1; $i <= $qtd; $i++) {
                $torneio->equipes()->create(['nome' => "Equipe {$i}", 'ordem' => $i]);
            }
        });

        Flux::toast(variant: 'success', text: "{$qtd} equipes vazias criadas. Agora escolha os integrantes.");
    }

    public function renomearEquipe(int $equipeId, string $nome): void
    {
        $this->autorizar();
        $torneio = $this->torneioEditavel();

        $nome = trim(preg_replace('/\s+/', ' ', $nome));
        if ($nome === '' || mb_strlen($nome) > 80) {
            Flux::toast(variant: 'danger', text: 'O nome da equipe precisa ter entre 1 e 80 caracteres.');
            return;
        }

        $torneio->equipes()->whereKey($equipeId)->update(['nome' => $nome]);
    }

    public function adicionarNaEquipe(int $equipeId, $inscricaoId): void
    {
        $this->autorizar();
        $torneio = $this->torneioEditavel();
        if (! $inscricaoId) {
            return;
        }

        $equipe = $torneio->equipes()->withCount('integrantes')->findOrFail($equipeId);
        if ($equipe->integrantes_count >= (int) $torneio->pescadores_por_equipe) {
            Flux::toast(variant: 'danger', text: "\"{$equipe->nome}\" já está completa.");
            return;
        }

        $torneio->inscricoes()->whereKey((int) $inscricaoId)->update(['equipe_id' => $equipe->id]);
    }

    public function tirarDaEquipe(int $inscricaoId): void
    {
        $this->autorizar();
        $torneio = $this->torneioEditavel();

        $torneio->inscricoes()->whereKey($inscricaoId)->update(['equipe_id' => null]);
    }

    public function avancarEquipes(): void
    {
        $this->autorizar();
        $this->torneioEditavel();

        if ($this->problemasEquipes) {
            Flux::toast(variant: 'danger', text: $this->problemasEquipes[0]);
            return;
        }

        $this->irPara('raias');
    }

    // =====================================================================
    // Etapa 4: Raias (individual: raia de cada pescador; equipes: raia da equipe)
    // =====================================================================

    private function distribuicao(?Torneio $torneio = null): DistribuicaoRaias
    {
        return new DistribuicaoRaias($torneio ?? $this->torneio);
    }

    /**
     * Grade: [dono_id => [etapa => raia]] (dono = equipe ou inscrição)
     */
    #[Computed]
    public function grade(): array
    {
        return $this->torneio ? $this->distribuicao()->grade() : [];
    }

    /**
     * Linhas da grade. Equipes: uma linha por equipe, com os integrantes.
     * Individual: uma linha por pescador, por nome.
     *
     * @return \Illuminate\Support\Collection<int, array{id:int, nome:string, foto_url:?string, iniciais_de:string, detalhe:string}>
     */
    #[Computed]
    public function linhasGrade()
    {
        if ($this->torneio?->isEquipe()) {
            return $this->equipes->map(fn ($eq) => [
                'id' => $eq->id,
                'nome' => $eq->nome,
                'foto_url' => null,
                'iniciais_de' => $eq->nome,
                'detalhe' => $eq->integrantes->map(fn ($i) => $i->pescador->nome_exibicao)->sort()->implode(', '),
            ])->values();
        }

        return $this->inscritos
            ->sortBy(fn ($i) => mb_strtolower($i->pescador->nome))
            ->map(fn ($i) => [
                'id' => $i->id,
                'nome' => $i->pescador->nome_exibicao,
                'foto_url' => $i->pescador->foto_url,
                'iniciais_de' => $i->pescador->nome,
                'detalhe' => '',
            ])->values();
    }

    #[Computed]
    public function celulasVazias(): int
    {
        return $this->torneio ? $this->distribuicao()->pendentes() : 0;
    }

    /** Nome do dono da raia para as mensagens (equipe ou pescador) */
    private function nomeDono(Torneio $torneio, ?int $donoId): string
    {
        if (! $donoId) {
            return '';
        }

        return $torneio->isEquipe()
            ? (string) $torneio->equipes()->whereKey($donoId)->value('nome')
            : (string) $torneio->inscricoes()->with('pescador')->find($donoId)?->pescador->nome;
    }

    /**
     * Define a raia de um dono (equipe ou pescador) em uma etapa.
     * Se a raia já estiver com outro naquela etapa, os dois TROCAM.
     */
    public function definirRaia(int $donoId, int $etapa, $valor): void
    {
        $this->autorizar();
        $torneio = $this->torneioEditavel();
        $distribuicao = $this->distribuicao($torneio);

        abort_unless($etapa >= 1 && $etapa <= $torneio->qtd_tempos, 400);
        abort_unless($distribuicao->pertence($donoId), 404);

        $valor = trim((string) $valor);

        // Campo apagado = tira a raia daquela etapa
        if ($valor === '') {
            $distribuicao->remover($donoId, $etapa);
            return;
        }

        $raia = (int) $valor;
        if ($raia < 1 || $raia > $torneio->qtd_raias || (string) $raia !== ltrim($valor, '0')) {
            Flux::toast(variant: 'danger', text: "Raia inválida. Use um número de 1 a {$torneio->qtd_raias}.");
            unset($this->grade);
            return;
        }

        $resultado = $distribuicao->definir($donoId, $etapa, $raia);

        if ($resultado['ocupante']) {
            $este = $this->nomeDono($torneio, $donoId);
            $outro = $this->nomeDono($torneio, $resultado['ocupante']);
            Flux::toast(text: $resultado['trocou']
                ? "Etapa {$etapa}: {$este} e {$outro} trocaram de raia."
                : "Etapa {$etapa}: a raia {$raia} era de {$outro}, que ficou sem raia nessa etapa.");
        }
    }

    /** Sorteia todas as raias de todas as etapas */
    public function sortearRaias(): void
    {
        $this->autorizar();
        $torneio = $this->torneioEditavel();
        $distribuicao = $this->distribuicao($torneio);

        if (! $distribuicao->donos()) {
            Flux::toast(variant: 'danger', text: $torneio->isEquipe() ? 'Monte as equipes primeiro.' : 'Nenhum pescador inscrito.');
            return;
        }

        $distribuicao->sortearTodos();

        Flux::toast(variant: 'success', text: 'Raias sorteadas para todas as etapas.');
    }

    /** Sorteia só uma equipe (ou um pescador), em todas as etapas, usando as raias livres */
    public function sortearDono(int $donoId): void
    {
        $this->autorizar();
        $torneio = $this->torneioEditavel();
        $distribuicao = $this->distribuicao($torneio);

        abort_unless($distribuicao->pertence($donoId), 404);

        $distribuicao->sortearDono($donoId);
    }

    /** Raia fixa: copia a Etapa 1 para todas as outras */
    public function repetirTempo1(): void
    {
        $this->autorizar();
        $torneio = $this->torneioEditavel();

        if (! $this->distribuicao($torneio)->repetirEtapa1()) {
            Flux::toast(variant: 'danger', text: 'Preencha ou sorteie a Etapa 1 primeiro.');
            return;
        }

        Flux::toast(variant: 'success', text: $torneio->isEquipe()
            ? 'Cada equipe fica na mesma raia em todas as etapas.'
            : 'Cada pescador fica na mesma raia em todas as etapas.');
    }

    public function limparRaias(): void
    {
        $this->autorizar();
        $this->distribuicao($this->torneioEditavel())->limpar();
        Flux::toast(text: 'Todas as raias foram apagadas.');
    }

    public function avancarRaias(): void
    {
        $this->autorizar();
        $this->torneioEditavel();

        if ($this->celulasVazias > 0) {
            Flux::toast(variant: 'danger', text: "Ainda faltam {$this->celulasVazias} raias para preencher na grade.");
            return;
        }

        $this->irPara('premiacao');
    }

    // =====================================================================
    // Etapa 5: Premiação
    // =====================================================================

    /** ['peso' => [['descricao' => 'R$ 1.000']], 'quantidade' => [...], 'maior_peixe' => [...]] */
    public array $premios = ['peso' => [], 'quantidade' => [], 'maior_peixe' => []];

    /** Regra opcional: quem ficou no pódio do peso não leva maior peixe */
    public bool $maiorPeixeForaDoPodio = false;
    public $podioPosicoes = 3;

    /** Corrigiu o número do pódio: o erro antigo some na hora */
    public function updatedPodioPosicoes(): void
    {
        $this->resetValidation('podioPosicoes');
    }

    private function carregarPremios(): void
    {
        $this->premios = ['peso' => [], 'quantidade' => [], 'maior_peixe' => []];

        if (! $this->torneioId) {
            return;
        }

        $podio = Torneio::whereKey($this->torneioId)->value('maior_peixe_exclui_podio');
        $this->maiorPeixeForaDoPodio = (bool) $podio;
        $this->podioPosicoes = $podio ?: 3;

        foreach (\App\Models\TorneioPremio::where('torneio_id', $this->torneioId)->orderBy('colocacao')->get() as $p) {
            if (array_key_exists($p->categoria, $this->premios)) {
                $this->premios[$p->categoria][] = ['descricao' => $p->descricao];
            }
        }
    }

    public function adicionarPremio(string $categoria): void
    {
        $this->autorizar();
        abort_unless(array_key_exists($categoria, $this->premios), 400);

        if (count($this->premios[$categoria]) >= 20) {
            Flux::toast(variant: 'danger', text: 'Máximo de 20 colocações por categoria.');
            return;
        }

        $this->premios[$categoria][] = ['descricao' => ''];
    }

    public function removerPremio(string $categoria, int $indice): void
    {
        $this->autorizar();
        abort_unless(array_key_exists($categoria, $this->premios), 400);

        array_splice($this->premios[$categoria], $indice, 1);
    }

    /**
     * Para torneio em equipe: se o prêmio tiver valor em R$, mostra quanto dá por integrante.
     * Ex.: "R$ 2.000,00 + troféu" com quartetos => "R$ 500,00 por pescador"
     */
    public function divisaoPorIntegrante(?string $descricao): ?string
    {
        $t = $this->torneio;
        if (! $t || ! $t->isEquipe() || ! $descricao) {
            return null;
        }

        if (! preg_match('/R\$\s*([\d.]+(?:,\d{1,2})?)/u', $descricao, $m)) {
            return null;
        }

        $valor = (float) str_replace(',', '.', str_replace('.', '', $m[1]));
        $por = max(1, (int) $t->pescadores_por_equipe);

        if ($valor <= 0) {
            return null;
        }

        return 'R$ '.number_format($valor / $por, 2, ',', '.').' por pescador';
    }

    private function salvarPremios(): bool
    {
        $this->autorizar();
        $torneio = $this->torneioEditavel();

        $this->validate([
            'premios.*.*.descricao' => ['nullable', 'string', 'max:200'],
            'podioPosicoes' => [Rule::requiredIf($this->maiorPeixeForaDoPodio), 'nullable', 'integer', 'min:1', 'max:20'],
        ], [
            'premios.*.*.descricao.max' => 'O prêmio pode ter no máximo 200 caracteres.',
            'podioPosicoes.required' => 'Informe quantas posições do ranking de peso formam o pódio.',
            'podioPosicoes.min' => 'O pódio precisa ter pelo menos 1 posição.',
            'podioPosicoes.max' => 'O pódio pode ter no máximo 20 posições.',
        ]);

        DB::transaction(function () use ($torneio) {
            $torneio->update([
                'maior_peixe_exclui_podio' => $this->maiorPeixeForaDoPodio ? (int) $this->podioPosicoes : null,
            ]);

            $torneio->premios()->delete();

            foreach ($this->premios as $categoria => $lista) {
                $colocacao = 0;
                foreach ($lista as $item) {
                    $descricao = trim((string) ($item['descricao'] ?? ''));
                    if ($descricao === '') {
                        continue; // linha em branco é ignorada
                    }
                    $torneio->premios()->create([
                        'categoria' => $categoria,
                        'colocacao' => ++$colocacao,
                        'descricao' => $descricao,
                    ]);
                }
            }
        });

        $this->carregarPremios();

        return true;
    }

    public function salvarPremiacao(): void
    {
        $this->salvarPremios();
        Flux::toast(variant: 'success', text: 'Premiação salva.');
    }

    public function avancarPremiacao(): void
    {
        $this->salvarPremios();
        $this->irPara('conferencia');
    }

    // =====================================================================
    // Etapa 6: Conferência e início
    // =====================================================================

    /**
     * @return array<int, array{etapa:string, titulo:string, detalhe:string, ok:bool, obrigatorio:bool}>
     */
    #[Computed]
    public function checklist(): array
    {
        $t = $this->torneio;
        if (! $t) {
            return [];
        }

        $tempos = $t->tempos();
        $n = $this->inscritos->count();
        $itens = [];

        $itens[] = [
            'etapa' => 'dados',
            'titulo' => 'Dados e etapas',
            'detalhe' => count($tempos).' etapa(s) de '.$this->formatarDuracao($t->duracao_tempo_min)
                .' · previsto '.($tempos[0]['inicio'] ?? '').' às '.(last($tempos)['fim'] ?? '')
                .($t->almoco_apos_etapa ? " · almoço depois da Etapa {$t->almoco_apos_etapa}" : ''),
            'ok' => count($tempos) > 0,
            'obrigatorio' => true,
        ];

        $okPescadores = $n > 0 && (! $t->isEquipe() || $n % (int) $t->pescadores_por_equipe === 0);
        $itens[] = [
            'etapa' => 'pescadores',
            'titulo' => 'Pescadores',
            'detalhe' => $n > 0 ? "{$n} inscritos em {$t->qtd_raias} raias" : 'Nenhum pescador inscrito',
            'ok' => $okPescadores,
            'obrigatorio' => true,
        ];

        if ($t->isEquipe()) {
            $itens[] = [
                'etapa' => 'equipes',
                'titulo' => 'Equipes',
                'detalhe' => $this->problemasEquipes
                    ? $this->problemasEquipes[0]
                    : $this->equipes->count().' '.mb_strtolower($t->nomeModalidade()),
                'ok' => $this->equipes->isNotEmpty() && ! $this->problemasEquipes,
                'obrigatorio' => true,
            ];
        }

        $donos = $this->linhasGrade->count();
        $total = $donos * $t->qtd_tempos;
        $itens[] = [
            'etapa' => 'raias',
            'titulo' => 'Raias',
            'detalhe' => $this->celulasVazias > 0
                ? "Faltam {$this->celulasVazias} de {$total} raias"
                : "{$total} raias definidas, sem conflito".($t->isEquipe() ? ' (uma por equipe em cada etapa)' : ''),
            'ok' => $donos > 0 && $this->celulasVazias === 0,
            'obrigatorio' => true,
        ];

        $qtdPremios = \App\Models\TorneioPremio::where('torneio_id', $t->id)->count();
        $itens[] = [
            'etapa' => 'premiacao',
            'titulo' => 'Premiação',
            'detalhe' => ($qtdPremios > 0 ? "{$qtdPremios} prêmio(s) cadastrado(s)" : 'Nenhum prêmio cadastrado (opcional)')
                .($t->maior_peixe_exclui_podio ? " · maior peixe não premia os {$t->maior_peixe_exclui_podio} primeiros do peso" : ''),
            'ok' => $qtdPremios > 0,
            'obrigatorio' => false,
        ];

        return $itens;
    }

    private function formatarDuracao(int $minutos): string
    {
        $h = intdiv($minutos, 60);
        $m = $minutos % 60;

        return $m ? "{$h} h {$m} min" : "{$h} h";
    }

    #[Computed]
    public function torneioEmAndamento(): ?Torneio
    {
        return Torneio::where('status', StatusTorneio::EmAndamento)->where('id', '!=', $this->torneioId)->first();
    }

    public function iniciarTorneio(): void
    {
        $this->autorizar();
        $torneio = $this->torneioEditavel();

        foreach ($this->checklist as $item) {
            if ($item['obrigatorio'] && ! $item['ok']) {
                Flux::toast(variant: 'danger', text: "Falta resolver: {$item['titulo']} – {$item['detalhe']}");
                return;
            }
        }

        $iniciou = DB::transaction(function () use ($torneio) {
            // Só pode existir um torneio em andamento por vez
            $outro = Torneio::where('status', StatusTorneio::EmAndamento)->lockForUpdate()->first();
            if ($outro) {
                return $outro->nome;
            }

            $torneio->update([
                'status' => StatusTorneio::EmAndamento,
                'iniciado_em' => now(),
                'link_publico_token' => Torneio::novoCodigoLinkPublico(),
            ]);

            return true;
        });

        if ($iniciou !== true) {
            Flux::toast(variant: 'danger', text: "Já existe um torneio em andamento: \"{$iniciou}\". Encerre-o antes de iniciar outro.");
            return;
        }

        session()->flash('torneio_iniciado', $torneio->nome);
        $this->redirectRoute('torneios.index', navigate: true);
    }
}; ?>

<div class="flex flex-col gap-6">
    {{-- Título --}}
    <div class="flex flex-col gap-1">
        <h1 class="text-[30px] font-bold leading-tight text-[#003457]">{{ $torneioId ? 'Configurar torneio' : 'Novo torneio' }}</h1>
        <p class="text-[15px] text-[#4a5f6e]">
            @if ($this->torneio)
                {{ $this->torneio->nome }} · <span class="font-semibold text-[#b45309]">rascunho</span>
            @else
                Preencha os dados para criar o rascunho do torneio
            @endif
        </p>
    </div>

    {{-- Etapas --}}
    @php
        $chaves = array_keys($this::ETAPAS);
        $posAtual = array_search($etapa, $chaves);
        $semEquipes = $this->torneio && ! $this->torneio->isEquipe();
    @endphp
    <nav aria-label="Passos do cadastro" class="flex flex-wrap gap-x-4 gap-y-2 rounded-2xl border border-[#dde8ec] bg-white px-5 py-3">
        @foreach ($this::ETAPAS as $chave => $rotulo)
            @php
                $i = array_search($chave, $chaves);
                $pulada = $chave === 'equipes' && $semEquipes;
                $clicavel = $torneioId && ! $pulada;
            @endphp
            <a
                @if ($clicavel) href="{{ route('torneios.configurar', [$torneioId, $chave]) }}" wire:navigate @endif
                @if ($chave === $etapa) aria-current="step" @endif
                class="flex min-h-11 flex-[1_1_140px] items-center gap-2.5 text-sm no-underline
                    {{ $chave === $etapa ? 'font-bold text-[#003457]' : ($i < $posAtual ? 'font-semibold text-[#006b78]' : 'text-[#5b6f7c]') }}
                    {{ $pulada ? 'opacity-40' : '' }} {{ $clicavel ? '' : 'pointer-events-none' }}"
            >
                @if ($chave === $etapa)
                    <span class="flex size-7 items-center justify-center rounded-full bg-[#003457] text-sm font-bold text-white">{{ $i + 1 }}</span>
                @elseif ($i < $posAtual)
                    <span class="flex size-7 items-center justify-center rounded-full bg-[#008291] text-white"><flux:icon.check class="size-4" /></span>
                @else
                    <span class="flex size-7 items-center justify-center rounded-full border-2 border-[#c9d8de] text-[13px] font-bold">{{ $i + 1 }}</span>
                @endif
                <span>{{ $rotulo }}@if ($pulada) <span class="block text-xs font-normal">não se aplica</span>@endif</span>
            </a>
        @endforeach
    </nav>

    {{-- ================= Etapa 1: Dados e tempos ================= --}}
    @if ($etapa === 'dados')
        <form wire:submit="salvarDados" class="flex flex-col gap-6">
            <section class="flex flex-col gap-5 rounded-2xl border border-[#dde8ec] bg-white p-6">
                <div class="flex flex-col gap-1">
                    <h2 class="text-lg font-bold">Dados do torneio</h2>
                    <p class="text-sm text-[#5b6f7c]">Nome, data e quantas raias o lago vai usar</p>
                </div>
                <div class="grid gap-4 md:grid-cols-[3fr_1fr_1fr]">
                    <flux:input wire:model="nome" label="Nome do torneio" placeholder="Ex.: 1º Torneio Arnaldão de Verão" />
                    <flux:input wire:model="data" type="date" label="Data" />
                    <flux:input wire:model="qtd_raias" type="number" min="1" max="2000" label="Nº de raias" />
                </div>
            </section>

            <section class="flex flex-col gap-5 rounded-2xl border border-[#dde8ec] bg-white p-6">
                <div class="flex flex-col gap-1">
                    <h2 class="text-lg font-bold">Etapas de pesca</h2>
                    <p class="text-sm text-[#5b6f7c]">No fim de cada etapa, todos os pescadores trocam de raia juntos</p>
                </div>

                <p class="flex items-start gap-2 rounded-xl border border-[#cfe7ea] bg-[#f2fafb] px-3.5 py-2.5 text-sm text-[#23394a]">
                    <flux:icon.information-circle class="mt-px size-5 shrink-0 text-[#008291]" />
                    O relógio começa quando clicar em "Iniciar Etapa 1" na Pesagem, e cada etapa seguinte começa no clique em "Iniciar Etapa". Os horários abaixo são só a previsão.
                </p>

                <div class="grid gap-4 md:grid-cols-3">
                    <flux:input wire:model.live.debounce.300ms="hora_inicio" type="time" label="Horário previsto" />
                    <flux:input wire:model.live.debounce.300ms="qtd_tempos" type="number" min="1" max="20" label="Quantidade de etapas" />
                    <div class="flex flex-col gap-2">
                        <flux:label>Duração de cada etapa</flux:label>
                        <div class="grid grid-cols-2 gap-3">
                            <flux:select wire:model.live="duracao_horas" aria-label="Horas da etapa">
                                @for ($h = 0; $h <= 12; $h++)
                                    <option value="{{ $h }}">{{ $h }} h</option>
                                @endfor
                            </flux:select>
                            <flux:select wire:model.live="duracao_minutos" aria-label="Minutos da etapa">
                                @foreach ($this::MINUTOS as $m)
                                    <option value="{{ $m }}">{{ str_pad($m, 2, '0', STR_PAD_LEFT) }} min</option>
                                @endforeach
                            </flux:select>
                        </div>
                        <flux:error name="duracao_horas" />
                    </div>
                </div>

                <div class="grid gap-4 md:grid-cols-3">
                    <flux:select wire:model.live="almoco_apos_etapa" label="Intervalo de almoço">
                        <option value="">Sem almoço</option>
                        @for ($e = 1; $e < (int) $qtd_tempos && $e <= 20; $e++)
                            <option value="{{ $e }}">Depois da Etapa {{ $e }}</option>
                        @endfor
                    </flux:select>

                    @if ($almoco_apos_etapa !== '')
                        <div class="flex flex-col gap-2">
                            <flux:label>Duração prevista do almoço</flux:label>
                            <div class="grid grid-cols-2 gap-3">
                                <flux:select wire:model.live="almoco_horas" aria-label="Horas do almoço">
                                    @for ($h = 0; $h <= 5; $h++)
                                        <option value="{{ $h }}">{{ $h }} h</option>
                                    @endfor
                                </flux:select>
                                <flux:select wire:model.live="almoco_minutos" aria-label="Minutos do almoço">
                                    @foreach ($this::MINUTOS as $m)
                                        <option value="{{ $m }}">{{ str_pad($m, 2, '0', STR_PAD_LEFT) }} min</option>
                                    @endforeach
                                </flux:select>
                            </div>
                        </div>
                    @endif
                </div>

                @if (count($this->previaTempos) > 0)
                    <ul aria-label="Prévia das etapas" class="flex flex-wrap items-stretch gap-3">
                        @foreach ($this->previaTempos as $tp)
                            <li class="flex min-w-[140px] flex-1 flex-col gap-0.5 rounded-xl border border-[#cfe7ea] bg-[#f2fafb] px-3.5 py-3">
                                <span class="text-xs font-bold uppercase tracking-wider text-[#006b78]">Etapa {{ $tp['numero'] }}</span>
                                <span class="text-[17px] font-bold text-[#003457]">{{ $tp['inicio'] }} – {{ $tp['fim'] }}</span>
                            </li>
                            @if ($tp['almoco_depois'])
                                <li class="flex flex-col items-center justify-center gap-0.5 rounded-xl border border-dashed border-[#f3d9a4] bg-[#fff7e6] px-3 py-3 text-[#7a4b00]">
                                    <span class="text-xs font-bold uppercase tracking-wider">Almoço</span>
                                    <span class="text-sm font-semibold">{{ $this->almocoDuracaoTexto() }}</span>
                                </li>
                            @endif
                        @endforeach
                    </ul>
                    <p class="text-sm text-[#4a5f6e]">
                        Término previsto: <strong class="text-[#003457]">{{ last($this->previaTempos)['fim'] }}</strong>
                        · {{ count($this->previaTempos) - 1 }} {{ count($this->previaTempos) - 1 === 1 ? 'troca' : 'trocas' }} de raia
                    </p>
                @endif
            </section>

            <section class="flex flex-col gap-5 rounded-2xl border border-[#dde8ec] bg-white p-6">
                <div class="flex flex-col gap-1">
                    <h2 class="text-lg font-bold">Modalidade</h2>
                    <p class="text-sm text-[#5b6f7c]">O peso de cada pescador soma para ele, ou para a equipe dele</p>
                </div>
                <div class="grid gap-3.5 md:grid-cols-2">
                    <label class="flex cursor-pointer items-start gap-3 rounded-xl border p-4 {{ $modalidade === 'individual' ? 'border-2 border-[#008291] bg-[#f2fafb]' : 'border-[#dde8ec]' }}">
                        <input type="radio" wire:model.live="modalidade" value="individual" class="mt-1 size-[18px] accent-[#008291]">
                        <span class="flex flex-col gap-0.5">
                            <span class="font-bold">Individual</span>
                            <span class="text-sm text-[#5b6f7c]">Cada pescador pesca para si</span>
                        </span>
                    </label>
                    <label class="flex cursor-pointer items-start gap-3 rounded-xl border p-4 {{ $modalidade === 'equipe' ? 'border-2 border-[#008291] bg-[#f2fafb]' : 'border-[#dde8ec]' }}">
                        <input type="radio" wire:model.live="modalidade" value="equipe" class="mt-1 size-[18px] accent-[#008291]">
                        <span class="flex flex-1 flex-col gap-2.5">
                            <span class="flex flex-col gap-0.5">
                                <span class="font-bold">Equipes</span>
                                <span class="text-sm text-[#5b6f7c]">A equipe pesca junta na mesma raia, troca de raia junta, e o peso de cada um soma para a equipe</span>
                            </span>
                            @if ($modalidade === 'equipe')
                                <span class="max-w-[220px]">
                                    <flux:input wire:model="pescadores_por_equipe" type="number" min="2" max="50" label="Pescadores por equipe" />
                                </span>
                            @endif
                        </span>
                    </label>
                </div>
                <flux:error name="modalidade" />
            </section>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <flux:button :href="route('torneios.index')" wire:navigate>Cancelar</flux:button>
                <flux:button type="submit" variant="primary">
                    {{ $torneioId ? 'Salvar e continuar' : 'Criar rascunho e continuar' }}
                </flux:button>
            </div>
        </form>
    @endif

    {{-- ================= Etapa 2: Pescadores ================= --}}
    @if ($etapa === 'pescadores' && $this->torneio)
        @php
            $t = $this->torneio;
            $qtdInscritos = $this->inscritos->count();
            $vagas = $t->vagas();
            $percentual = $vagas > 0 ? min(100, round($qtdInscritos / $vagas * 100)) : 0;
        @endphp

        <div class="grid gap-5 lg:grid-cols-2">
            {{-- Disponíveis --}}
            <section class="flex flex-col gap-4 rounded-2xl border border-[#dde8ec] bg-white p-6">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <div class="flex flex-col gap-1">
                        <h2 class="text-lg font-bold">Pescadores disponíveis</h2>
                        <p class="text-sm text-[#5b6f7c]">Só pescadores ativos · {{ $this->totalDisponiveis }} disponíveis</p>
                    </div>
                    <flux:button wire:click="inscreverTodos" :disabled="$this->totalDisponiveis === 0 || $qtdInscritos >= $vagas">
                        Inscrever todos
                    </flux:button>
                </div>

                <flux:input wire:model.live.debounce.300ms="busca" placeholder="Buscar por nome, apelido ou celular" icon="magnifying-glass" aria-label="Buscar pescador" />

                <ul class="flex max-h-[520px] flex-col overflow-y-auto">
                    @forelse ($this->disponiveis as $p)
                        <li wire:key="disp-{{ $p->id }}" class="flex items-center gap-3 border-b border-[#edf3f5] px-1 py-2.5 last:border-0">
                            <x-pescador-avatar :url="$p->foto_url" :nome="$p->nome" size="36" />
                            <span class="flex min-w-0 flex-1 flex-col">
                                <span class="truncate font-semibold">{{ $p->nome }}</span>
                                <span class="truncate text-[13px] text-[#5b6f7c]">
                                    {{ $p->apelido ? '“'.$p->apelido.'” · ' : '' }}{{ $p->cidade ?: $p->celular_formatado }}
                                </span>
                            </span>
                            <flux:button size="sm" icon="plus" wire:click="inscrever({{ $p->id }})" :disabled="$qtdInscritos >= $vagas">
                                Inscrever
                            </flux:button>
                        </li>
                    @empty
                        <li class="py-8 text-center text-sm text-[#5b6f7c]">
                            {{ $busca !== '' ? 'Nenhum pescador encontrado com essa busca.' : 'Todos os pescadores ativos já estão inscritos.' }}
                        </li>
                    @endforelse
                </ul>
                @if ($this->totalDisponiveis > 30 && $busca === '')
                    <p class="text-[13px] text-[#5b6f7c]">Mostrando os 30 primeiros. Use a busca para encontrar os demais.</p>
                @endif
            </section>

            {{-- Inscritos --}}
            <section class="flex flex-col gap-4 rounded-2xl border border-[#dde8ec] bg-white p-6">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <div class="flex flex-col gap-1">
                        <h2 class="text-lg font-bold">Inscritos no torneio</h2>
                        <p class="text-sm text-[#5b6f7c]">{{ $t->isEquipe() ? 'Cada equipe de '.$t->pescadores_por_equipe.' ocupa uma raia' : 'Cada inscrito vai ocupar uma raia' }}</p>
                    </div>
                    <span class="rounded-full bg-[#e3f3f4] px-3 py-1.5 text-sm font-bold text-[#006b78]">
                        {{ $qtdInscritos }} de {{ $vagas }} vagas
                    </span>
                </div>

                <div role="progressbar" aria-label="Vagas ocupadas" aria-valuenow="{{ $qtdInscritos }}" aria-valuemin="0" aria-valuemax="{{ $vagas }}"
                     class="h-2 overflow-hidden rounded-full bg-[#e7eef1]">
                    <div class="h-full bg-[#008291] transition-all" style="width: {{ $percentual }}%"></div>
                </div>

                @if ($t->isEquipe() && $qtdInscritos > 0 && ! $this->problemaEquipes)
                    <p class="text-sm text-[#006b78]">
                        {{ $qtdInscritos }} ÷ {{ $t->pescadores_por_equipe }} = <strong>{{ intdiv($qtdInscritos, (int) $t->pescadores_por_equipe) }} equipes</strong>
                    </p>
                @endif

                <ul class="flex max-h-[520px] flex-col overflow-y-auto">
                    @forelse ($this->inscritos as $ins)
                        <li wire:key="insc-{{ $ins->id }}" class="flex items-center gap-3 border-b border-[#edf3f5] px-1 py-2.5 last:border-0">
                            <x-pescador-avatar :url="$ins->pescador->foto_url" :nome="$ins->pescador->nome" size="36" />
                            <span class="flex min-w-0 flex-1 flex-col">
                                <span class="truncate font-semibold">{{ $ins->pescador->nome }}</span>
                                @if ($ins->pescador->apelido)
                                    <span class="truncate text-[13px] font-semibold text-[#006b78]">“{{ $ins->pescador->apelido }}”</span>
                                @endif
                            </span>
                            <button type="button" wire:click="remover({{ $ins->id }})"
                                class="min-h-10 rounded-lg px-3 text-sm font-semibold text-[#b4441f] hover:bg-red-50"
                                aria-label="Remover {{ $ins->pescador->nome }}">
                                Remover
                            </button>
                        </li>
                    @empty
                        <li class="py-8 text-center text-sm text-[#5b6f7c]">Nenhum pescador inscrito ainda.</li>
                    @endforelse
                </ul>
            </section>
        </div>

        @if ($this->problemaEquipes)
            <p class="flex items-start gap-2 rounded-xl border border-[#f3d9a4] bg-[#fff7e6] px-4 py-3 text-sm text-[#7a4b00]">
                <flux:icon.exclamation-triangle class="size-5 shrink-0" />
                {{ $this->problemaEquipes }}
            </p>
        @endif

        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:button :href="route('torneios.configurar', [$torneioId, 'dados'])" wire:navigate>Voltar</flux:button>
            <flux:button variant="primary" wire:click="avancarPescadores">
                Próximo: {{ $t->isEquipe() ? 'Equipes' : 'Raias' }}
            </flux:button>
        </div>
    @endif

    {{-- ================= Etapa 3: Equipes ================= --}}
    @if ($etapa === 'equipes' && $this->torneio)
        @php
            $t = $this->torneio;
            $por = (int) $t->pescadores_por_equipe;
            $qtdEsperada = intdiv($this->inscritos->count(), max(1, $por));
        @endphp

        <section class="flex flex-col gap-4 rounded-2xl border border-[#dde8ec] bg-white p-6">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div class="flex flex-col gap-1">
                    <h2 class="text-lg font-bold">Montar equipes</h2>
                    <p class="text-sm text-[#5b6f7c]">
                        {{ $this->inscritos->count() }} inscritos ÷ {{ $por }} por equipe =
                        <strong class="text-[#003457]">{{ $qtdEsperada }} equipes</strong>
                    </p>
                </div>
                <div class="flex flex-wrap gap-3">
                    <flux:button icon="squares-plus" wire:click="montarDoZero"
                        wire:confirm="Criar {{ $qtdEsperada }} equipes vazias? As equipes atuais serão desfeitas.">
                        Montar manualmente
                    </flux:button>
                    @if ($this->equipes->isEmpty())
                        <flux:button variant="primary" icon="arrow-path" wire:click="sortearEquipes">Sortear equipes</flux:button>
                    @else
                        <flux:button variant="primary" icon="arrow-path" wire:click="sortearEquipes"
                            wire:confirm="Sortear de novo? As equipes atuais serão desfeitas (os nomes são mantidos).">
                            Sortear de novo
                        </flux:button>
                    @endif
                </div>
            </div>
            <p class="flex items-start gap-2 rounded-xl border border-[#cfe7ea] bg-[#f2fafb] px-4 py-3 text-sm text-[#23394a]">
                <flux:icon.information-circle class="size-5 shrink-0 text-[#008291]" />
                Depois do sorteio, você pode renomear as equipes, tirar e colocar integrantes à mão.
            </p>
        </section>

        @if ($this->equipes->isNotEmpty())
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                @foreach ($this->equipes as $eq)
                    @php
                        $qtd = $eq->integrantes->count();
                        $completa = $qtd === $por;
                    @endphp
                    <article wire:key="equipe-{{ $eq->id }}" class="flex flex-col gap-3 rounded-2xl border bg-white p-4 {{ $completa ? 'border-[#dde8ec]' : 'border-[#f3d9a4]' }}">
                        <div class="flex items-end gap-2">
                            <div class="flex-1">
                                <flux:input label="Nome da equipe" value="{{ $eq->nome }}"
                                    wire:change="renomearEquipe({{ $eq->id }}, $event.target.value)" />
                            </div>
                            <span class="mb-2 rounded-full px-2.5 py-1 text-xs font-bold {{ $completa ? 'bg-[#e3f3f4] text-[#006b78]' : 'bg-[#fff7e6] text-[#7a4b00]' }}">
                                {{ $qtd }}/{{ $por }}
                            </span>
                        </div>

                        <ul class="flex flex-col gap-1.5">
                            @foreach ($eq->integrantes->sortBy(fn ($i) => mb_strtolower($i->pescador->nome)) as $ins)
                                <li wire:key="int-{{ $ins->id }}" class="flex min-h-9 items-center gap-2.5">
                                    <x-pescador-avatar :url="$ins->pescador->foto_url" :nome="$ins->pescador->nome" size="32" />
                                    <span class="min-w-0 flex-1 truncate text-[15px]">{{ $ins->pescador->nome_exibicao }}</span>
                                    <button type="button" wire:click="tirarDaEquipe({{ $ins->id }})"
                                        class="flex size-9 items-center justify-center rounded-lg text-[#b4441f] hover:bg-red-50"
                                        aria-label="Tirar {{ $ins->pescador->nome }} da equipe">
                                        <flux:icon.x-mark class="size-4" />
                                    </button>
                                </li>
                            @endforeach
                        </ul>

                        @if (! $completa && $this->semEquipe->isNotEmpty())
                            <flux:select aria-label="Adicionar integrante em {{ $eq->nome }}"
                                wire:change="adicionarNaEquipe({{ $eq->id }}, $event.target.value)">
                                <option value="">+ Adicionar integrante</option>
                                @foreach ($this->semEquipe as $livre)
                                    <option value="{{ $livre->id }}">{{ $livre->pescador->nome }}</option>
                                @endforeach
                            </flux:select>
                        @endif
                    </article>
                @endforeach
            </div>
        @endif

        @if ($this->semEquipe->isNotEmpty() && $this->equipes->isNotEmpty())
            <section class="flex flex-col gap-3 rounded-2xl border border-[#f3d9a4] bg-[#fffbf2] p-5">
                <h2 class="font-bold text-[#7a4b00]">Sem equipe ({{ $this->semEquipe->count() }})</h2>
                <div class="flex flex-wrap gap-2">
                    @foreach ($this->semEquipe as $livre)
                        <span wire:key="livre-{{ $livre->id }}" class="flex items-center gap-2 rounded-full border border-[#f3d9a4] bg-white py-1 pe-3 ps-1 text-sm">
                            <x-pescador-avatar :url="$livre->pescador->foto_url" :nome="$livre->pescador->nome" size="26" />
                            {{ $livre->pescador->nome_exibicao }}
                        </span>
                    @endforeach
                </div>
            </section>
        @endif

        @if ($this->equipes->isNotEmpty() && $this->problemasEquipes)
            <ul class="flex flex-col gap-1 rounded-xl border border-[#f3d9a4] bg-[#fff7e6] px-4 py-3 text-sm text-[#7a4b00]">
                @foreach ($this->problemasEquipes as $p)
                    <li class="flex items-start gap-2"><flux:icon.exclamation-triangle class="size-4 shrink-0 translate-y-0.5" />{{ $p }}</li>
                @endforeach
            </ul>
        @endif

        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:button :href="route('torneios.configurar', [$torneioId, 'pescadores'])" wire:navigate>Voltar</flux:button>
            <flux:button variant="primary" wire:click="avancarEquipes">Próximo: Raias</flux:button>
        </div>
    @endif

    {{-- ================= Etapa 4: Raias ================= --}}
    @if ($etapa === 'raias' && $this->torneio)
        @php
            $t = $this->torneio;
            $tempos = $t->tempos();
            $grade = $this->grade;
            $equipe = $t->isEquipe();
            $quem = $equipe ? 'equipe' : 'pescador';
        @endphp

        <section class="flex flex-col gap-4 rounded-2xl border border-[#dde8ec] bg-white p-6">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div class="flex flex-col gap-1">
                    <h2 class="text-lg font-bold">Raia de cada {{ $quem }} em cada etapa</h2>
                    <p class="text-sm text-[#5b6f7c]">
                        {{ $t->qtd_raias }} raias ·
                        @if ($equipe)
                            {{ $this->linhasGrade->count() }} equipes ({{ $this->inscritos->count() }} pescadores)
                        @else
                            {{ $this->inscritos->count() }} pescadores
                        @endif
                        · {{ $t->qtd_tempos }} etapas
                        @if ($this->celulasVazias > 0)
                            · <span class="font-semibold text-[#b45309]">{{ $this->celulasVazias }} pendentes</span>
                        @else
                            · <span class="font-semibold text-[#006b78]">tudo preenchido</span>
                        @endif
                    </p>
                </div>
                <div class="flex flex-wrap gap-3">
                    <flux:button variant="ghost" wire:click="limparRaias" wire:confirm="Apagar todas as raias da grade?">Limpar tudo</flux:button>
                    @if ($t->qtd_tempos > 1)
                        <flux:button wire:click="repetirTempo1" wire:confirm="Usar a raia da Etapa 1 em todas as etapas (raia fixa)?">Raia fixa (repetir Etapa 1)</flux:button>
                    @endif
                    @if (count($grade) === 0)
                        <flux:button variant="primary" icon="arrow-path" wire:click="sortearRaias">Sortear todos</flux:button>
                    @else
                        <flux:button variant="primary" icon="arrow-path" wire:click="sortearRaias"
                            wire:confirm="Sortear tudo de novo? As raias atuais serão substituídas.">
                            Sortear todos
                        </flux:button>
                    @endif
                </div>
            </div>

            <p class="flex items-start gap-2 rounded-xl border border-[#cfe7ea] bg-[#f2fafb] px-4 py-3 text-sm text-[#23394a]">
                <flux:icon.information-circle class="size-5 shrink-0 text-[#008291]" />
                @if ($equipe)
                    A equipe inteira pesca junta na mesma raia e troca de raia junta. Digite a raia direto na grade: se a raia já estiver com outra equipe naquela etapa, as duas trocam.
                    O sorteio usa todas as {{ $t->qtd_raias }} raias e evita que a equipe repita a mesma raia em etapas diferentes.
                @else
                    Digite a raia direto na grade. Se a raia já estiver com outro pescador naquela etapa, os dois trocam automaticamente.
                    O sorteio evita que o pescador repita a mesma raia em etapas diferentes.
                @endif
            </p>

            <div class="overflow-x-auto">
                <table class="w-full min-w-[760px] text-left text-[15px]">
                    <thead>
                        <tr class="border-b border-[#dde8ec] text-sm text-[#23394a]">
                            <th class="py-3 pe-4 font-semibold">{{ $equipe ? 'Equipe' : 'Pescador' }}</th>
                            @foreach ($tempos as $tp)
                                <th class="py-3 pe-3 font-semibold">
                                    Etapa {{ $tp['numero'] }}
                                    <span class="block font-normal text-[#5b6f7c]">{{ $tp['inicio'] }}</span>
                                </th>
                            @endforeach
                            <th class="py-3 text-end font-semibold">Ação</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->linhasGrade as $linha)
                            <tr wire:key="linha-{{ $linha['id'] }}" class="border-b border-[#eef3f5] last:border-0">
                                <td class="py-2 pe-4">
                                    <span class="flex items-center gap-2.5">
                                        <x-pescador-avatar :url="$linha['foto_url']" :nome="$linha['iniciais_de']" size="32" />
                                        <span class="flex min-w-0 flex-col leading-tight">
                                            <span class="font-semibold">{{ $linha['nome'] }}</span>
                                            @if ($linha['detalhe'] !== '')
                                                <span class="text-[13px] text-[#5b6f7c]">{{ $linha['detalhe'] }}</span>
                                            @endif
                                        </span>
                                    </span>
                                </td>
                                @foreach ($tempos as $tp)
                                    @php
                                        $valor = $grade[$linha['id']][$tp['numero']] ?? null;
                                    @endphp
                                    <td class="py-2 pe-3">
                                        <input
                                            type="number" inputmode="numeric" min="1" max="{{ $t->qtd_raias }}"
                                            wire:key="cel-{{ $linha['id'] }}-{{ $tp['numero'] }}-{{ $valor ?? 'x' }}"
                                            value="{{ $valor }}"
                                            placeholder="—"
                                            aria-label="Raia de {{ $linha['nome'] }} na etapa {{ $tp['numero'] }}"
                                            wire:change="definirRaia({{ $linha['id'] }}, {{ $tp['numero'] }}, $event.target.value)"
                                            class="h-10 w-[84px] rounded-lg border px-3 text-center font-semibold outline-none focus:border-[#008291] focus:ring-[3px] focus:ring-[#008291]/20
                                                {{ $valor ? 'border-[#c9d8de] text-[#0f2a3d]' : 'border-dashed border-[#e0a24a] bg-[#fffbf2]' }}"
                                        >
                                    </td>
                                @endforeach
                                <td class="py-2 text-end">
                                    <flux:button size="sm" icon="arrow-path" wire:click="sortearDono({{ $linha['id'] }})"
                                        aria-label="Sortear raias de {{ $linha['nome'] }}">
                                        Sortear
                                    </flux:button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:button :href="route('torneios.configurar', [$torneioId, $t->isEquipe() ? 'equipes' : 'pescadores'])" wire:navigate>Voltar</flux:button>
            <flux:button variant="primary" wire:click="avancarRaias">Próximo: Premiação</flux:button>
        </div>
    @endif

    {{-- ================= Etapa 5: Premiação ================= --}}
    @if ($etapa === 'premiacao' && $this->torneio)
        @php
            $t = $this->torneio;
            $categorias = \App\Models\TorneioPremio::CATEGORIAS;
            $subtitulos = [
                'peso' => 'Soma de todos os peixes',
                'quantidade' => 'Quem pegou mais peixes',
                'maior_peixe' => 'Prêmio individual: vai para o pescador que pegou o peixe. Cada pescador leva no máximo uma colocação.',
            ];
        @endphp

        <p class="text-[15px] text-[#4a5f6e]">
            @if ($t->isEquipe())
                Torneio em <strong>equipes</strong>: os prêmios vão para a equipe vencedora. Se tiver valor em R$, o sistema mostra a divisão por integrante.
            @else
                Torneio <strong>individual</strong>: os prêmios vão para o pescador.
            @endif
            Escreva o prêmio do jeito que quiser. Linhas em branco são ignoradas.
        </p>

        <div class="grid items-start gap-5 lg:grid-cols-3">
            @foreach ($categorias as $cat => $tituloCat)
                <section wire:key="cat-{{ $cat }}" class="flex flex-col gap-4 rounded-2xl border border-[#dde8ec] bg-white p-6">
                    <div class="flex flex-col gap-1">
                        <h2 class="text-lg font-bold">{{ $tituloCat }}</h2>
                        <p class="text-sm text-[#5b6f7c]">{{ $subtitulos[$cat] }}</p>
                    </div>

                    <ul class="flex flex-col gap-3">
                        @forelse ($premios[$cat] as $i => $item)
                            @php
                                $divisao = $cat === 'maior_peixe' ? null : $this->divisaoPorIntegrante($item['descricao'] ?? '');
                            @endphp
                            <li wire:key="premio-{{ $cat }}-{{ $i }}" class="flex flex-col gap-1">
                                <div class="grid grid-cols-[92px_minmax(0,1fr)_40px] items-center gap-2">
                                    <span class="flex items-center gap-1.5 font-bold text-[#003457]">
                                        <flux:icon.trophy class="size-5 text-[#008291]" />
                                        {{ $i + 1 }}º
                                    </span>
                                    <flux:input wire:model.live.debounce.500ms="premios.{{ $cat }}.{{ $i }}.descricao"
                                        placeholder="Ex.: R$ 1.000,00 + troféu" aria-label="Prêmio do {{ $i + 1 }}º lugar" />
                                    <button type="button" wire:click="removerPremio('{{ $cat }}', {{ $i }})"
                                        class="flex size-10 items-center justify-center rounded-lg text-[#b4441f] hover:bg-red-50"
                                        aria-label="Remover prêmio do {{ $i + 1 }}º lugar">
                                        <flux:icon.x-mark class="size-5" />
                                    </button>
                                </div>
                                @if ($divisao)
                                    <span class="ps-[100px] text-[13px] text-[#006b78]">≈ {{ $divisao }}</span>
                                @endif
                                <flux:error name="premios.{{ $cat }}.{{ $i }}.descricao" />
                            </li>
                        @empty
                            <li class="text-sm text-[#5b6f7c]">Nenhum prêmio nesta categoria.</li>
                        @endforelse
                    </ul>

                    <flux:button icon="plus" class="self-start" wire:click="adicionarPremio('{{ $cat }}')">
                        Adicionar colocação
                    </flux:button>

                    @if ($cat === 'maior_peixe')
                        <p class="text-[13px] text-[#5b6f7c]">Cada linha é uma colocação de maior peixe (1º maior, 2º maior…).</p>

                        <div class="flex flex-col gap-3 border-t border-[#edf3f5] pt-4">
                            <flux:checkbox wire:model.live="maiorPeixeForaDoPodio" label="Pódio do peso não leva maior peixe" />

                            @if ($maiorPeixeForaDoPodio)
                                <div class="flex flex-col gap-2 ps-7 text-sm text-[#23394a]">
                                    <span class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                        Não premiar com maior peixe quem terminar entre os
                                        <span class="w-20">
                                            <flux:input wire:model.live.debounce.400ms="podioPosicoes" type="number" min="1" max="20" aria-label="Quantas posições do peso ficam fora do maior peixe" />
                                        </span>
                                        primeiros no peso.
                                    </span>
                                    <span class="text-[13px] text-[#5b6f7c]">
                                        O prêmio passa para o maior peixe de quem ficou fora.{{ $t->isEquipe() ? ' Em equipes, conta a posição da equipe do pescador.' : '' }}
                                    </span>
                                    <flux:error name="podioPosicoes" />
                                </div>
                            @endif
                        </div>
                    @endif
                </section>
            @endforeach
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:button :href="route('torneios.configurar', [$torneioId, 'raias'])" wire:navigate>Voltar</flux:button>
            <span class="flex flex-wrap gap-3">
                <flux:button wire:click="salvarPremiacao">Salvar premiação</flux:button>
                <flux:button variant="primary" wire:click="avancarPremiacao">Próximo: Conferência</flux:button>
            </span>
        </div>
    @endif

    {{-- ================= Etapa 6: Conferência ================= --}}
    @if ($etapa === 'conferencia' && $this->torneio)
        @php
            $t = $this->torneio;
            $tempos = $t->tempos();
            $pronto = collect($this->checklist)->every(fn ($i) => $i['ok'] || ! $i['obrigatorio']);
        @endphp

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <div class="flex flex-col gap-1 rounded-2xl border border-[#dde8ec] bg-white p-5">
                <span class="text-[13px] font-semibold text-[#5b6f7c]">Data</span>
                <span class="text-2xl font-bold text-[#003457]">{{ $t->data->format('d/m/Y') }}</span>
                <span class="text-[13px] text-[#4a5f6e]">{{ ucfirst($t->data->translatedFormat('l')) }} · {{ $tempos[0]['inicio'] ?? '' }} às {{ last($tempos)['fim'] ?? '' }}</span>
            </div>
            <div class="flex flex-col gap-1 rounded-2xl border border-[#dde8ec] bg-white p-5">
                <span class="text-[13px] font-semibold text-[#5b6f7c]">Modalidade</span>
                <span class="text-2xl font-bold text-[#003457]">{{ $t->nomeModalidade() }}</span>
                <span class="text-[13px] text-[#4a5f6e]">{{ $t->isEquipe() ? $this->equipes->count().' equipes' : 'cada um por si' }}</span>
            </div>
            <div class="flex flex-col gap-1 rounded-2xl border border-[#dde8ec] bg-white p-5">
                <span class="text-[13px] font-semibold text-[#5b6f7c]">Pescadores</span>
                <span class="text-2xl font-bold text-[#003457]">{{ $this->inscritos->count() }}</span>
                <span class="text-[13px] text-[#4a5f6e]">em {{ $t->qtd_raias }} raias</span>
            </div>
            <div class="flex flex-col gap-1 rounded-2xl border border-[#dde8ec] bg-white p-5">
                <span class="text-[13px] font-semibold text-[#5b6f7c]">Etapas</span>
                <span class="text-2xl font-bold text-[#003457]">{{ $t->qtd_tempos }} × {{ intdiv($t->duracao_tempo_min, 60) }}h{{ $t->duracao_tempo_min % 60 ? str_pad($t->duracao_tempo_min % 60, 2, '0', STR_PAD_LEFT) : '' }}</span>
                <span class="text-[13px] text-[#4a5f6e]">{{ max(0, $t->qtd_tempos - 1) }} troca(s) de raia</span>
            </div>
        </div>

        <section class="flex flex-col gap-4 rounded-2xl border border-[#dde8ec] bg-white p-6">
            <div class="flex flex-col gap-1">
                <h2 class="text-lg font-bold">{{ $pronto ? 'Tudo pronto para começar' : 'Ainda falta resolver alguns pontos' }}</h2>
                <p class="text-sm text-[#5b6f7c]">Confira antes de iniciar. Depois de iniciado, o torneio não pode mais ser editado.</p>
            </div>

            <ul class="flex flex-col">
                @foreach ($this->checklist as $item)
                    <li wire:key="check-{{ $item['etapa'] }}" class="flex items-center gap-3 border-b border-[#edf3f5] py-3 last:border-0">
                        @if ($item['ok'])
                            <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-[#e3f3f4] text-[#006b78]"><flux:icon.check class="size-4" /></span>
                        @elseif ($item['obrigatorio'])
                            <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-[#fff4ed] text-[#c2410c]"><flux:icon.exclamation-triangle class="size-4" /></span>
                        @else
                            <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-[#eef1f3] text-[#5b6f7c]"><flux:icon.minus class="size-4" /></span>
                        @endif
                        <span class="flex min-w-0 flex-1 flex-col">
                            <span class="font-semibold">{{ $item['titulo'] }}</span>
                            <span class="text-sm {{ $item['ok'] || ! $item['obrigatorio'] ? 'text-[#5b6f7c]' : 'text-[#c2410c]' }}">{{ $item['detalhe'] }}</span>
                        </span>
                        <flux:link :href="route('torneios.configurar', [$torneioId, $item['etapa']])" wire:navigate class="text-sm font-semibold">Editar</flux:link>
                    </li>
                @endforeach
            </ul>

            @if ($this->torneioEmAndamento)
                <p class="flex items-start gap-2 rounded-xl border border-[#f3d9a4] bg-[#fff7e6] px-4 py-3 text-sm text-[#7a4b00]">
                    <flux:icon.exclamation-triangle class="size-5 shrink-0" />
                    O torneio "{{ $this->torneioEmAndamento->nome }}" está em andamento. Só pode existir um por vez: encerre-o na lista de Torneios antes de iniciar este.
                </p>
            @else
                <p class="flex items-start gap-2 rounded-xl border border-[#cfe7ea] bg-[#f2fafb] px-4 py-3 text-sm text-[#23394a]">
                    <flux:icon.information-circle class="size-5 shrink-0 text-[#008291]" />
                    Ao iniciar, a pesagem, a tela da TV e o ranking no celular dos pescadores passam a usar este torneio.
                </p>
            @endif
        </section>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:button :href="route('torneios.configurar', [$torneioId, 'premiacao'])" wire:navigate>Voltar</flux:button>
            <span class="flex flex-wrap gap-3">
                <flux:button :href="route('torneios.index')" wire:navigate>Salvar rascunho e sair</flux:button>
                @if ($pronto && ! $this->torneioEmAndamento)
                    <flux:button variant="primary" icon="play" wire:click="iniciarTorneio"
                        wire:confirm="Iniciar o torneio agora? Depois de iniciado, ele não pode mais ser editado.">
                        Iniciar torneio
                    </flux:button>
                @else
                    <flux:button variant="primary" icon="play" disabled>Iniciar torneio</flux:button>
                @endif
            </span>
        </div>
    @endif

</div>
