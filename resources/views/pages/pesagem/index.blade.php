<?php

use App\Enums\StatusTorneio;
use App\Models\Configuracao;
use App\Models\Peixe;
use App\Models\Torneio;
use App\Models\TorneioCaptura;
use App\Models\TorneioCapturaHistorico;
use App\Models\TorneioComprovante;
use App\Models\TorneioInscricao;
use App\Models\TorneioInscricaoOcorrencia;
use App\Support\Comprovantes;
use App\Support\DistribuicaoRaias;
use App\Support\Peso;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Pesagem')] class extends Component {
    use WithPagination;

    /** Pesagens por página na lista */
    public const PESAGENS_POR_PAGINA = 15;

    #[Locked]
    public ?int $torneioId = null;

    // ---- Registrar pesagem ----
    public string $busca = '';
    public ?int $inscricaoId = null;
    public ?int $equipeRaiaId = null;   // equipe encontrada pela raia (falta escolher quem pegou)
    public ?int $peixeId = null;
    public string $peso = '';

    /**
     * Mesmo pescador + mesmo peixe + mesmo peso dentro deste tempo = provável clique repetido.
     * Não é uma espera: pesagens diferentes são registradas na hora.
     */
    public const SEGUNDOS_REPETIDO = 30;

    /** Aviso de pesagem repetida, esperando o operador confirmar ou desistir */
    public ?string $avisoRepetido = null;

    // ---- Corrigir / cancelar ----
    public ?int $editCapturaId = null;
    public ?int $editPeixeId = null;
    public string $editPeso = '';
    public string $motivo = '';

    // ---- Lista de pesagens (filtros) ----
    public string $filtroPescador = '';   // nome/apelido do pescador ou nome da equipe
    public string $filtroEtapa = '';
    public string $filtroNumero = '';     // nº da pesagem

    public function updatedFiltroPescador(): void { $this->resetPage(); }
    public function updatedFiltroEtapa(): void { $this->resetPage(); }
    public function updatedFiltroNumero(): void { $this->resetPage(); }

    public function limparFiltros(): void
    {
        $this->reset(['filtroPescador', 'filtroEtapa', 'filtroNumero']);
        $this->resetPage();
    }

    // ---- Impressora dos comprovantes (só administrador altera) ----
    public bool $impressaoAtiva = false;
    public string $enderecoPublico = '';   // link do túnel do Cloudflare, para o QR code

    // ---- Ocorrências (desistência) ----
    public $ocInscricaoId = '';

    // ---- Ajustar horários da etapa (só administrador) ----
    public string $ajusteInicio = '';
    public string $ajusteTermino = '';

    public function mount(): void
    {
        $this->autorizar();
        $this->torneioId = Torneio::emAndamento()?->id;
        $this->impressaoAtiva = Configuracao::impressaoAtiva();
        $this->enderecoPublico = (string) Configuracao::enderecoPublico();
    }

    private function autorizar(): void
    {
        $u = auth()->user();
        abort_unless($u?->ativo && ($u->isAdmin() || $u->isOperador()), 403);
    }

    /** A tela trocou de torneio nesta requisição (a ação pedida deve ser cancelada) */
    private bool $trocouTorneio = false;

    /**
     * Roda em toda atualização da tela (a cada 20 s e a cada clique):
     * se o torneio desta aba foi encerrado ou outro foi iniciado, troca sozinha.
     */
    public function hydrate(): void
    {
        $this->conferirTorneio();
    }

    #[Computed]
    public function torneio(): ?Torneio
    {
        return $this->torneioId ? Torneio::find($this->torneioId) : null;
    }

    /** Troca para o torneio em andamento agora (ou nenhum), limpa o formulário e avisa */
    private function conferirTorneio(): void
    {
        $atual = Torneio::emAndamento();

        if ($this->torneioId === $atual?->id) {
            return;
        }

        $antigo = $this->torneioId ? Torneio::find($this->torneioId) : null;

        $this->torneioId = $atual?->id;
        $this->trocouTorneio = true;
        $this->reset([
            'busca', 'inscricaoId', 'equipeRaiaId', 'peixeId', 'peso', 'avisoRepetido',
            'editCapturaId', 'editPeixeId', 'editPeso', 'motivo',
            'ocInscricaoId', 'ajusteInicio', 'ajusteTermino',
            'filtroPescador', 'filtroEtapa', 'filtroNumero',
        ]);
        $this->resetPage();
        $this->resetValidation();
        unset($this->torneio);

        Flux::modals()->close();
        Flux::toast(variant: 'warning', duration: 10000, text: match (true) {
            $antigo && $atual => "O torneio \"{$antigo->nome}\" foi encerrado. Agora a pesagem é do torneio \"{$atual->nome}\".",
            (bool) $antigo => "O torneio \"{$antigo->nome}\" foi encerrado. A pesagem está fechada.",
            default => "O torneio \"{$atual->nome}\" foi iniciado. A pesagem já está liberada.",
        });
    }

    /**
     * Garante que o torneio continua em andamento antes de qualquer alteração.
     * Se a tela estava desatualizada, troca de torneio e cancela a ação, sem gravar nada.
     */
    private function torneioAtivo(): Torneio
    {
        $this->autorizar();

        $t = $this->trocouTorneio || ! $this->torneioId ? null : Torneio::find($this->torneioId);

        if (! $t?->isEmAndamento()) {
            $this->conferirTorneio();

            throw ValidationException::withMessages([
                'torneio' => 'O torneio desta tela mudou. Confira antes de continuar.',
            ]);
        }

        return $t;
    }

    /** Ajustes de horário são só do administrador */
    private function torneioAtivoAdmin(): Torneio
    {
        $t = $this->torneioAtivo();
        abort_unless(auth()->user()->isAdmin(), 403, 'Só o administrador ajusta os horários.');

        return $t;
    }

    // =====================================================================
    // Busca do pescador: nº da raia (no tempo atual) ou nome/apelido
    // =====================================================================

    /**
     * Digitou um número: procura quem está nessa raia na etapa atual.
     * Individual: já seleciona o pescador. Equipes: mostra a equipe para escolher quem pegou
     * (se só sobrou um integrante ativo, já seleciona ele).
     */
    public function updatedBusca(): void
    {
        $this->inscricaoId = null;
        $this->equipeRaiaId = null;
        $t = $this->torneio;
        $termo = trim($this->busca);

        if (! $t || ! $t->tempo_atual || ! ctype_digit($termo)) {
            return;
        }

        $naRaia = (new DistribuicaoRaias($t))->naRaia($t->tempo_atual, (int) $termo);
        if (! $naRaia) {
            return;
        }

        if (! $t->isEquipe()) {
            if (TorneioInscricao::whereKey($naRaia->inscricao_id)->where('situacao', 'ativo')->exists()) {
                $this->inscricaoId = $naRaia->inscricao_id;
            }
            return;
        }

        $ativos = TorneioInscricao::where('equipe_id', $naRaia->equipe_id)->where('situacao', 'ativo')->pluck('id');
        if ($ativos->count() === 1) {
            $this->inscricaoId = $ativos->first();
        } elseif ($ativos->isNotEmpty()) {
            $this->equipeRaiaId = $naRaia->equipe_id;
        }
    }

    /** Integrantes ativos da equipe encontrada pela raia */
    #[Computed]
    public function integrantesDaRaia()
    {
        if (! $this->equipeRaiaId || $this->inscricaoId) {
            return collect();
        }

        return TorneioInscricao::query()
            ->select('torneio_inscricoes.*')
            ->join('pescadores', 'pescadores.id', '=', 'torneio_inscricoes.pescador_id')
            ->with(['pescador', 'equipe'])
            ->where('torneio_inscricoes.torneio_id', $this->torneioId)
            ->where('torneio_inscricoes.equipe_id', $this->equipeRaiaId)
            ->where('torneio_inscricoes.situacao', 'ativo')
            ->orderBy('pescadores.nome')
            ->get();
    }

    #[Computed]
    public function sugestoes()
    {
        $termo = trim($this->busca);
        if (! $this->torneioId || $this->inscricaoId || $this->equipeRaiaId || mb_strlen($termo) < 2 || ctype_digit($termo)) {
            return collect();
        }

        return TorneioInscricao::query()
            ->select('torneio_inscricoes.*')
            ->join('pescadores', 'pescadores.id', '=', 'torneio_inscricoes.pescador_id')
            ->with(['pescador', 'equipe'])
            ->where('torneio_inscricoes.torneio_id', $this->torneioId)
            ->where('torneio_inscricoes.situacao', 'ativo')
            ->where(fn ($q) => $q->where('pescadores.nome', 'like', "%{$termo}%")->orWhere('pescadores.apelido', 'like', "%{$termo}%"))
            ->orderBy('pescadores.nome')
            ->limit(8)
            ->get();
    }

    public function selecionar(int $inscricaoId): void
    {
        $this->inscricaoId = $inscricaoId;
    }

    /** Volta para a escolha do integrante da equipe (ou limpa a seleção) */
    public function trocarPescador(): void
    {
        $this->inscricaoId = null;
    }

    #[Computed]
    public function selecionado(): ?array
    {
        if (! $this->inscricaoId || ! $this->torneio) {
            return null;
        }

        $ins = TorneioInscricao::with(['pescador', 'equipe'])
            ->where('torneio_id', $this->torneioId)
            ->find($this->inscricaoId);

        if (! $ins) {
            return null;
        }

        $raia = (new DistribuicaoRaias($this->torneio))->raiaDoPescador($ins, $this->torneio->tempo_atual);
        $tot = TorneioCaptura::validas()->where('inscricao_id', $ins->id)
            ->selectRaw('count(*) as qtd, coalesce(sum(peso_gramas), 0) as total')->first();

        return [
            'ins' => $ins,
            'raia' => $raia,
            'qtd' => (int) $tot->qtd,
            'total' => (int) $tot->total,
        ];
    }

    #[Computed]
    public function peixes()
    {
        return Peixe::ativos()->orderBy('nome')->get();
    }

    // =====================================================================
    // Registrar
    // =====================================================================

    /**
     * @param  bool  $mesmoAssim  o operador confirmou que é outro peixe igual (não um clique repetido)
     */
    public function registrar(bool $mesmoAssim = false): void
    {
        $this->avisoRepetido = null;
        $t = $this->torneioAtivo();

        if (! $t->tempo_atual) {
            $this->addError('busca', 'Clique em "Iniciar Etapa 1" antes de registrar pesagens.');
            return;
        }

        $ins = $this->inscricaoId
            ? TorneioInscricao::with('pescador')->where('torneio_id', $t->id)->find($this->inscricaoId)
            : null;

        if (! $ins) {
            $this->addError('busca', 'Escolha o pescador (digite a raia ou o nome).');
            return;
        }
        if (! $ins->isAtivo()) {
            $this->addError('busca', 'Este pescador desistiu do torneio.');
            return;
        }

        $peixe = $this->peixeId ? Peixe::ativos()->find($this->peixeId) : null;
        if (! $peixe) {
            $this->addError('peixeId', 'Escolha a espécie do peixe.');
            return;
        }

        $gramas = Peso::paraGramas($this->peso);
        if (! $gramas) {
            $this->addError('peso', 'Peso inválido. Ex.: 4,850 (de 0,001 a 99,999 kg).');
            return;
        }

        $raia = (new DistribuicaoRaias($t))->raiaDoPescador($ins, $t->tempo_atual);

        // Trava o pescador enquanto confere e grava: dois envios iguais ao mesmo tempo
        // (internet lenta, toque duplo) passam um de cada vez e o segundo é barrado
        [$repetida, $captura] = DB::transaction(function () use ($t, $ins, $peixe, $gramas, $raia, $mesmoAssim) {
            TorneioInscricao::whereKey($ins->id)->lockForUpdate()->first();

            $repetida = $mesmoAssim ? null : TorneioCaptura::validas()
                ->where('inscricao_id', $ins->id)
                ->where('peixe_id', $peixe->id)
                ->where('peso_gramas', $gramas)
                ->where('created_at', '>=', now()->subSeconds(self::SEGUNDOS_REPETIDO))
                ->latest('id')
                ->first();

            if ($repetida) {
                return [$repetida, null];
            }

            return [null, TorneioCaptura::create([
                'torneio_id' => $t->id,
                'inscricao_id' => $ins->id,
                'peixe_id' => $peixe->id,
                'peso_gramas' => $gramas,
                'tempo' => $t->tempo_atual,
                'raia' => $raia,
                'registrado_por' => auth()->id(),
            ])];
        });

        if ($repetida) {
            $this->avisoRepetido = 'Este peixe já foi registrado às '.$repetida->created_at->format('H:i:s')
                .': '.Peso::formatar($gramas)." de {$peixe->nome} para {$ins->pescador->nome_exibicao}."
                .' Se for outro peixe igual, confirme abaixo.';

            return;
        }

        // Pesagem já gravada: o comprovante vai para a fila e nunca derruba a pesagem
        Comprovantes::pesagem($captura);

        Flux::toast(variant: 'success', text: 'Registrado: '.Peso::formatar($gramas)." de {$peixe->nome} para {$ins->pescador->nome_exibicao}".($raia ? " (raia {$raia})" : '').'.');

        $this->reset(['busca', 'inscricaoId', 'equipeRaiaId', 'peixeId', 'peso']);
        $this->resetValidation();
        $this->dispatch('pesagem-registrada');
    }

    /**
     * Todas as pesagens do torneio (canceladas também), das mais novas para as mais antigas,
     * com os filtros da lista: pescador/equipe, etapa e nº da pesagem.
     */
    #[Computed]
    public function pesagens(): LengthAwarePaginator
    {
        $busca = trim($this->filtroPescador);
        $numero = (int) preg_replace('/\D/', '', $this->filtroNumero);
        $etapa = (int) $this->filtroEtapa;

        return TorneioCaptura::with(['inscricao.pescador', 'inscricao.equipe', 'peixe', 'historico.user', 'comprovantes'])
            ->where('torneio_id', $this->torneioId)
            ->when($busca !== '', fn ($q) => $q->whereHas('inscricao', function ($q) use ($busca) {
                $q->whereHas('pescador', fn ($q) => $q->where('nome', 'like', "%{$busca}%")->orWhere('apelido', 'like', "%{$busca}%"))
                    ->orWhereHas('equipe', fn ($q) => $q->where('nome', 'like', "%{$busca}%"));
            }))
            ->when($etapa > 0, fn ($q) => $q->where('tempo', $etapa))
            ->when($numero > 0, fn ($q) => $q->whereKey($numero))
            ->latest('id')
            ->paginate(self::PESAGENS_POR_PAGINA);
    }

    public function temFiltro(): bool
    {
        return trim($this->filtroPescador) !== '' || $this->filtroEtapa !== '' || trim($this->filtroNumero) !== '';
    }

    #[Computed]
    public function totalPesagens(): int
    {
        return $this->torneioId ? TorneioCaptura::validas()->where('torneio_id', $this->torneioId)->count() : 0;
    }

    // =====================================================================
    // Corrigir / cancelar uma pesagem
    // =====================================================================

    public function abrirCorrecao(int $capturaId): void
    {
        $this->torneioAtivo();
        $c = TorneioCaptura::where('torneio_id', $this->torneioId)->whereNull('cancelada_em')->findOrFail($capturaId);

        $this->editCapturaId = $c->id;
        $this->editPeixeId = $c->peixe_id;
        $this->editPeso = Peso::formatar($c->peso_gramas, false);
        $this->motivo = '';
        $this->resetValidation();

        Flux::modal('corrigir')->show();
    }

    public function salvarCorrecao(): void
    {
        $this->torneioAtivo();
        $c = TorneioCaptura::where('torneio_id', $this->torneioId)->whereNull('cancelada_em')->findOrFail($this->editCapturaId);

        $gramas = Peso::paraGramas($this->editPeso);
        if (! $gramas) {
            $this->addError('editPeso', 'Peso inválido. Ex.: 4,850');
            return;
        }
        if (! Peixe::whereKey($this->editPeixeId)->exists()) {
            $this->addError('editPeixeId', 'Escolha a espécie.');
            return;
        }

        $antes = ['peixe_id' => $c->peixe_id, 'peso_gramas' => $c->peso_gramas];
        $depois = ['peixe_id' => (int) $this->editPeixeId, 'peso_gramas' => $gramas];

        if ($antes == $depois) {
            Flux::modal('corrigir')->close();
            return;
        }

        DB::transaction(function () use ($c, $antes, $depois) {
            $c->update($depois);
            TorneioCapturaHistorico::create([
                'captura_id' => $c->id,
                'user_id' => auth()->id(),
                'acao' => 'corrigida',
                'antes' => $antes,
                'depois' => $depois,
                'motivo' => trim($this->motivo) ?: null,
            ]);
        });

        Comprovantes::correcao($c, $antes, $depois, trim($this->motivo) ?: null);

        Flux::modal('corrigir')->close();
        Flux::toast(variant: 'success', text: 'Pesagem corrigida.');
    }

    public function cancelarCaptura(): void
    {
        $this->torneioAtivo();
        $c = TorneioCaptura::where('torneio_id', $this->torneioId)->whereNull('cancelada_em')->findOrFail($this->editCapturaId);

        $motivo = trim($this->motivo);
        if (mb_strlen($motivo) < 3) {
            $this->addError('motivo', 'Para cancelar, escreva o motivo (ex.: pesado no pescador errado).');
            return;
        }

        DB::transaction(function () use ($c, $motivo) {
            $c->update([
                'cancelada_em' => now(),
                'cancelada_por' => auth()->id(),
                'motivo_cancelamento' => mb_substr($motivo, 0, 200),
            ]);
            TorneioCapturaHistorico::create([
                'captura_id' => $c->id,
                'user_id' => auth()->id(),
                'acao' => 'cancelada',
                'antes' => ['peixe_id' => $c->peixe_id, 'peso_gramas' => $c->peso_gramas],
                'motivo' => mb_substr($motivo, 0, 200),
            ]);
        });

        Comprovantes::cancelamento($c, mb_substr($motivo, 0, 200));

        Flux::modal('corrigir')->close();
        Flux::toast(text: 'Pesagem cancelada. Ela não conta mais no ranking.');
    }

    // =====================================================================
    // Comprovantes impressos
    // =====================================================================

    /**
     * Segunda via (qualquer operador): reimprime o último comprovante da pesagem
     * ou, se ela nunca teve (impressão desligada na hora), gera um agora.
     */
    public function reimprimir(int $capturaId): void
    {
        $this->torneioAtivo();
        $captura = TorneioCaptura::where('torneio_id', $this->torneioId)->findOrFail($capturaId);
        $comprovante = $captura->comprovantes()->first();

        $enviado = $comprovante
            ? Comprovantes::reimprimir($comprovante)
            : Comprovantes::segundaVia($captura) !== null;

        $enviado
            ? Flux::toast(text: 'Comprovante da pesagem nº '.$captura->id.' enviado para a impressora.')
            : Flux::toast(variant: 'danger', text: 'Não foi possível mandar para a impressora. Tente de novo.');
    }

    /** Comprovantes deste torneio que não saíram (o último de cada pesagem) */
    #[Computed]
    public function comprovantesComErro(): int
    {
        return $this->torneioId
            ? TorneioComprovante::where('torneio_id', $this->torneioId)->where('status', TorneioComprovante::ERRO)->count()
            : 0;
    }

    /** Há mais de 1 minuto na fila sem imprimir: a fila provavelmente não está rodando */
    #[Computed]
    public function comprovantesParados(): int
    {
        return $this->torneioId
            ? TorneioComprovante::where('torneio_id', $this->torneioId)
                ->where('status', TorneioComprovante::PENDENTE)
                ->where('created_at', '<', now()->subMinute())
                ->count()
            : 0;
    }

    private function autorizarAdmin(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
    }

    public function updatedImpressaoAtiva(): void
    {
        $this->autorizarAdmin();
        Configuracao::definir(Configuracao::IMPRESSAO_ATIVA, $this->impressaoAtiva ? '1' : '0');

        Flux::toast(text: $this->impressaoAtiva ? 'Impressão de comprovantes ligada.' : 'Impressão de comprovantes desligada.');
    }

    public function salvarEnderecoPublico(): void
    {
        $this->autorizarAdmin();
        $endereco = Comprovantes::normalizarEndereco($this->enderecoPublico);

        if ($endereco === false) {
            $this->addError('enderecoPublico', 'Endereço inválido. Cole o link do Cloudflare, ex.: https://abc-def.trycloudflare.com');
            return;
        }

        Configuracao::definir(Configuracao::ENDERECO_PUBLICO, $endereco);
        $this->enderecoPublico = (string) $endereco;
        $this->resetValidation('enderecoPublico');

        Flux::toast(variant: 'success', text: $endereco ? 'Endereço salvo. Os próximos comprovantes saem com o QR code.' : 'Endereço apagado. Os comprovantes saem sem QR code.');
    }

    /** Endereço do túnel por onde o administrador está acessando agora (para preencher com um clique) */
    public function enderecoAtual(): ?string
    {
        $host = request()->getHost();

        return str_ends_with($host, '.trycloudflare.com') ? 'https://'.$host : null;
    }

    public function usarEnderecoAtual(): void
    {
        $this->autorizarAdmin();
        $this->enderecoPublico = (string) $this->enderecoAtual();
        $this->salvarEnderecoPublico();
    }

    public function imprimirPaginaDeTeste(): void
    {
        $this->autorizarAdmin();

        Comprovantes::paginaDeTeste($this->torneio)
            ? Flux::toast(text: 'Página de teste enviada. Se não sair em alguns segundos, veja o aviso abaixo do botão.')
            : Flux::toast(variant: 'danger', text: 'Não foi possível mandar a página de teste. Veja o log do sistema.');
    }

    /** Última página de teste (para mostrar se imprimiu ou o erro) */
    #[Computed]
    public function ultimoTeste(): ?TorneioComprovante
    {
        return TorneioComprovante::where('tipo', TorneioComprovante::TESTE)->latest('id')->first();
    }

    // =====================================================================
    // Ocorrências: desistência (não existe substituição de pescador)
    // =====================================================================

    #[Computed]
    public function inscritosAtivos()
    {
        if (! $this->torneioId) {
            return collect();
        }

        return TorneioInscricao::query()
            ->select('torneio_inscricoes.*')
            ->join('pescadores', 'pescadores.id', '=', 'torneio_inscricoes.pescador_id')
            ->with(['pescador', 'equipe'])
            ->where('torneio_inscricoes.torneio_id', $this->torneioId)
            ->where('torneio_inscricoes.situacao', 'ativo')
            ->orderBy('pescadores.nome')
            ->get();
    }

    public function abrirDesistencia(): void
    {
        $this->torneioAtivo();
        $this->reset('ocInscricaoId');
        $this->resetValidation();
        Flux::modal('desistencia')->show();
    }

    public function confirmarDesistencia(): void
    {
        $t = $this->torneioAtivo();
        $ins = TorneioInscricao::with('pescador')->where('torneio_id', $t->id)->where('situacao', 'ativo')->find((int) $this->ocInscricaoId);

        if (! $ins) {
            $this->addError('ocInscricaoId', 'Escolha quem desistiu.');
            return;
        }

        $ins->desistir(auth()->id());

        Flux::modal('desistencia')->close();
        Flux::toast(text: "{$ins->pescador->nome} desistiu e saiu do ranking.");
    }

    /**
     * Desistentes do torneio, com quem marcou e quando (última ocorrência).
     */
    #[Computed]
    public function desistentes()
    {
        if (! $this->torneioId) {
            return collect();
        }

        return TorneioInscricao::query()
            ->select('torneio_inscricoes.*')
            ->join('pescadores', 'pescadores.id', '=', 'torneio_inscricoes.pescador_id')
            ->with(['pescador', 'equipe', 'ocorrencias.user'])
            ->where('torneio_inscricoes.torneio_id', $this->torneioId)
            ->where('torneio_inscricoes.situacao', 'desistiu')
            ->orderBy('pescadores.nome')
            ->get();
    }

    /** Últimas ocorrências do torneio: quem marcou e quem desfez cada desistência */
    #[Computed]
    public function historicoOcorrencias()
    {
        if (! $this->torneioId) {
            return collect();
        }

        return TorneioInscricaoOcorrencia::query()
            ->with(['user', 'inscricao.pescador'])
            ->whereHas('inscricao', fn ($q) => $q->where('torneio_id', $this->torneioId))
            ->latest('id')
            ->limit(10)
            ->get();
    }

    /** Desistência marcada por engano: o pescador volta ao ranking */
    public function desfazerDesistencia(int $inscricaoId): void
    {
        $t = $this->torneioAtivo();
        $ins = TorneioInscricao::with('pescador')->where('torneio_id', $t->id)->findOrFail($inscricaoId);

        if (! $ins->desfazerDesistencia(auth()->id())) {
            Flux::toast(variant: 'danger', text: "{$ins->pescador->nome} não está como desistente.");
            return;
        }

        Flux::toast(variant: 'success', text: "Desistência desfeita: {$ins->pescador->nome} voltou ao ranking e as pesagens dele voltaram a contar.");
    }

    // =====================================================================
    // Relógio das etapas e encerramento
    // =====================================================================

    /** Operador ou administrador: começa a etapa na hora do clique */
    public function iniciarEtapa(int $numero): void
    {
        $t = $this->torneioAtivo();
        $erro = $t->iniciarEtapa($numero, auth()->id());

        if ($erro) {
            Flux::toast(variant: 'danger', text: $erro);
        } else {
            Flux::toast(variant: 'success', text: "Etapa {$numero} iniciada às {$t->etapaAtual()->iniciada_em->format('H:i')}. Termina às {$t->fimEtapaAtual()->format('H:i')}.");
        }

        unset($this->torneio);
    }

    /** +5 min, +10 min na etapa que está rodando */
    public function prorrogarEtapa(int $minutos): void
    {
        abort_unless(in_array($minutos, [5, 10], true), 400);
        $t = $this->torneioAtivoAdmin();
        $erro = $t->prorrogarEtapa($minutos);

        Flux::toast(
            variant: $erro ? 'danger' : 'success',
            text: $erro ?? "Etapa {$t->tempo_atual} prorrogada em {$minutos} min. Agora termina às {$t->fimEtapaAtual()->format('H:i')}.",
        );
        unset($this->torneio);
    }

    /** O organizador apitou antes do relógio */
    public function encerrarEtapa(): void
    {
        $t = $this->torneioAtivoAdmin();
        $erro = $t->encerrarEtapaAgora();

        Flux::toast(
            variant: $erro ? 'danger' : 'success',
            text: $erro ?? "Etapa {$t->tempo_atual} encerrada às {$t->fimEtapaAtual()->format('H:i')}.",
        );
        unset($this->torneio);
    }

    public function abrirAjuste(): void
    {
        $t = $this->torneioAtivoAdmin();
        $etapa = $t->etapaAtual();
        abort_unless($etapa, 400);

        $this->ajusteInicio = $etapa->iniciada_em->format('H:i');
        $this->ajusteTermino = $etapa->termina_em->format('H:i');
        $this->resetValidation();

        Flux::modal('ajustar-horarios')->show();
    }

    /** Corrige a hora real de início e de término da etapa atual */
    public function salvarAjuste(): void
    {
        $t = $this->torneioAtivoAdmin();
        $etapa = $t->etapaAtual();
        abort_unless($etapa, 400);

        $this->validate([
            'ajusteInicio' => ['required', 'date_format:H:i'],
            'ajusteTermino' => ['required', 'date_format:H:i'],
        ], [
            'ajusteInicio.date_format' => 'Use o formato 08:20.',
            'ajusteTermino.date_format' => 'Use o formato 10:00.',
        ]);

        // Mesmo dia em que a etapa começou
        $dia = $etapa->iniciada_em;
        $inicio = $dia->setTimeFromTimeString($this->ajusteInicio);
        $termino = $dia->setTimeFromTimeString($this->ajusteTermino);

        $erro = $t->ajustarHorariosEtapa($inicio, $termino);
        if ($erro) {
            $this->addError('ajusteInicio', $erro);
            return;
        }

        Flux::modal('ajustar-horarios')->close();
        Flux::toast(variant: 'success', text: "Etapa {$etapa->numero}: das {$this->ajusteInicio} às {$this->ajusteTermino}.");
        unset($this->torneio);
    }

    public function encerrarTorneio(): void
    {
        $t = $this->torneioAtivo();
        abort_unless(auth()->user()->isAdmin(), 403);

        $t->update(['status' => StatusTorneio::Encerrado, 'encerrado_em' => now()]);

        session()->flash('torneio_encerrado', $t->nome);
        $this->redirectRoute('torneios.index', navigate: true);
    }

    /** Chamado pelo relógio da tela quando a etapa termina */
    public function atualizar(): void
    {
        unset($this->torneio);
    }
}; ?>

<div class="flex flex-col gap-6" wire:poll.20s>
    @if (! $this->torneio)
        <section class="flex min-h-[320px] flex-col items-center justify-center gap-3 rounded-2xl border border-dashed border-[#c9d8de] bg-white p-8 text-center">
            <flux:icon.scale class="size-10 text-[#8aa3b0]" />
            <p class="text-lg font-semibold text-[#23394a]">Nenhum torneio em andamento</p>
            <p class="max-w-md text-sm text-[#5b6f7c]">A pesagem abre quando um torneio é iniciado na tela de Torneios.</p>
            @if (auth()->user()->isAdmin())
                <flux:button :href="route('torneios.index')" wire:navigate>Ir para Torneios</flux:button>
            @endif
        </section>
    @else
        @php
            $t = $this->torneio;
            $ehAdmin = auth()->user()->isAdmin();
            $etapa = $t->etapaAtual();
            $rodando = $t->etapaRodando();
            $proxima = $t->proximaEtapa();
            $fimIso = $t->fimEtapaAtual()?->toIso8601String();
            $sel = $this->selecionado;
        @endphp

        {{-- Cabeçalho do torneio + relógio das etapas --}}
        <section class="flex flex-col gap-4 rounded-2xl border border-[#dde8ec] bg-white px-5 py-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-col">
                    <span class="flex items-center gap-2 text-lg font-bold text-[#003457]">
                        <span class="size-2.5 rounded-full bg-green-600"></span>{{ $t->nome }}
                    </span>
                    <span class="text-sm text-[#5b6f7c]">Em andamento · {{ $t->nomeModalidade() }} · {{ $this->totalPesagens }} pesagens</span>
                </div>

                @if ($ehAdmin)
                    <flux:button variant="danger" icon="stop-circle" wire:click="encerrarTorneio"
                        wire:confirm="Encerrar o torneio {{ $t->nome }}? A pesagem fecha e o resultado fica final.">
                        Encerrar torneio
                    </flux:button>
                @endif
            </div>

            <div class="flex flex-wrap items-center gap-3 border-t border-[#edf3f5] pt-4">
                @if ($t->aguardandoEtapa1())
                    {{-- Ninguém iniciou ainda --}}
                    <span class="flex items-center gap-2 rounded-full bg-[#e7eef1] px-3.5 py-1.5 font-bold text-[#23394a]">
                        <flux:icon.clock class="size-5" />
                        Aguardando o início da Etapa 1
                    </span>
                    <flux:button variant="primary" icon="play" wire:click="iniciarEtapa(1)"
                        wire:confirm="Iniciar a Etapa 1 agora? O relógio começa a contar a partir deste clique.">
                        Iniciar Etapa 1
                    </flux:button>
                @elseif ($rodando)
                    {{-- Etapa rodando --}}
                    <span wire:key="relogio-{{ $t->tempo_atual }}-{{ $fimIso }}"
                        x-data="{
                            fim: new Date('{{ $fimIso }}').getTime(),
                            resta: '',
                            avisou: false,
                            tick() {
                                const s = Math.max(0, Math.floor((this.fim - Date.now()) / 1000));
                                const h = String(Math.floor(s / 3600)).padStart(2, '0');
                                const m = String(Math.floor(s % 3600 / 60)).padStart(2, '0');
                                const x = String(s % 60).padStart(2, '0');
                                this.resta = h + ':' + m + ':' + x;
                                if (s === 0 && ! this.avisou) { this.avisou = true; $wire.atualizar(); }
                            }
                        }"
                        x-init="tick(); setInterval(() => tick(), 1000)"
                        class="flex items-center gap-2 rounded-full bg-[#003457] px-3.5 py-1.5 font-bold text-white">
                        <flux:icon.clock class="size-5" />
                        Etapa {{ $t->tempo_atual }} de {{ $t->qtd_tempos }} · faltam <span x-text="resta" class="tabular-nums"></span>
                    </span>
                    <span class="text-sm text-[#4a5f6e]">
                        Começou {{ $etapa->iniciada_em->format('H:i') }} · termina <strong class="text-[#003457]">{{ $etapa->termina_em->format('H:i') }}</strong>
                    </span>

                    @if ($ehAdmin)
                        <span class="flex flex-wrap gap-2 sm:ms-auto">
                            <flux:button size="sm" wire:click="prorrogarEtapa(5)">+5 min</flux:button>
                            <flux:button size="sm" wire:click="prorrogarEtapa(10)">+10 min</flux:button>
                            <flux:button size="sm" icon="pencil-square" wire:click="abrirAjuste">Ajustar horários</flux:button>
                            <flux:button size="sm" variant="danger" wire:click="encerrarEtapa"
                                wire:confirm="Encerrar a Etapa {{ $t->tempo_atual }} agora? O relógio para e começa o intervalo.">
                                Encerrar etapa
                            </flux:button>
                        </span>
                    @endif
                @elseif ($proxima)
                    {{-- Intervalo (troca de raia ou almoço) --}}
                    <span class="flex items-center gap-2 rounded-full bg-[#b45309] px-3.5 py-1.5 font-bold text-white">
                        <flux:icon.pause class="size-5" />
                        {{ $t->emAlmoco() ? 'Almoço' : 'Intervalo – troca de raia' }}
                    </span>
                    <span class="text-sm text-[#4a5f6e]">
                        Etapa {{ $t->tempo_atual }} terminou às {{ $etapa?->termina_em->format('H:i') }}. Pesagens agora contam para a Etapa {{ $t->tempo_atual }}.
                    </span>
                    <span class="flex flex-wrap gap-2 sm:ms-auto">
                        @if ($ehAdmin)
                            <flux:button size="sm" icon="pencil-square" wire:click="abrirAjuste">Ajustar horários</flux:button>
                        @endif
                        <flux:button variant="primary" icon="play" wire:click="iniciarEtapa({{ $proxima }})"
                            wire:confirm="Iniciar a Etapa {{ $proxima }} agora? Todos já trocaram de raia?">
                            Iniciar Etapa {{ $proxima }}
                        </flux:button>
                    </span>
                @else
                    {{-- Todas as etapas terminaram --}}
                    <span class="flex items-center gap-2 rounded-full bg-[#b45309] px-3.5 py-1.5 font-bold text-white">
                        <flux:icon.flag class="size-5" />
                        Etapas encerradas · aguardando encerrar o torneio
                    </span>
                    <span class="text-sm text-[#4a5f6e]">Última etapa terminou às {{ $etapa?->termina_em->format('H:i') }}.</span>
                    @if ($ehAdmin)
                        <flux:button size="sm" icon="pencil-square" wire:click="abrirAjuste" class="sm:ms-auto">Ajustar horários</flux:button>
                    @endif
                @endif
            </div>
        </section>

        <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)]">
            {{-- ===== Registrar ===== --}}
            <form wire:submit="registrar" class="flex flex-col gap-5 rounded-2xl border border-[#dde8ec] bg-white p-5 sm:p-6"
                x-on:pesagem-registrada.window="$nextTick(() => $refs.busca.focus())">
                <div class="flex flex-col gap-1">
                    <h1 class="text-[26px] font-bold leading-tight text-[#003457]">Registrar pesagem</h1>
                    <p class="text-sm text-[#5b6f7c]">
                        {{ $t->isEquipe() ? 'Digite a raia (e toque em quem pegou) ou o nome do pescador, escolha o peixe e o peso' : 'Digite a raia ou o nome do pescador, escolha o peixe e o peso' }}
                    </p>
                </div>

                {{-- 1. Pescador --}}
                <div class="flex flex-col gap-2">
                    <label for="busca" class="text-sm font-bold">1. Pescador</label>
                    <div class="relative">
                        <input id="busca" x-ref="busca" type="text" autocomplete="off" autofocus
                            wire:model.live.debounce.250ms="busca"
                            placeholder="Nº da raia (ex.: 19) ou nome"
                            class="h-14 w-full rounded-xl border border-[#c9d8de] px-4 pe-12 text-[22px] font-bold outline-none focus:border-[#008291] focus:ring-[3px] focus:ring-[#008291]/20">
                        {{-- Rodinha enquanto procura o pescador --}}
                        <flux:icon.loading wire:loading.delay wire:target="busca, selecionar, trocarPescador"
                            class="pointer-events-none absolute end-4 top-1/2 size-6 -translate-y-1/2 text-[#008291]" />
                    </div>
                    <flux:error name="busca" />

                    @if ($sel)
                        <div class="flex items-center gap-3 rounded-xl border-2 border-[#008291] bg-[#f2fafb] p-3">
                            <x-pescador-avatar :url="$sel['ins']->pescador->foto_url" :nome="$sel['ins']->pescador->nome" size="48" />
                            <span class="flex min-w-0 flex-1 flex-col">
                                <span class="truncate text-[17px] font-bold">{{ $sel['ins']->pescador->nome_exibicao }}</span>
                                <span class="text-sm text-[#4a5f6e]">
                                    {{ $sel['raia'] ? 'Raia '.$sel['raia'].' na Etapa '.$t->tempo_atual : 'Sem raia nesta etapa' }}{{ $sel['ins']->equipe ? ' · '.$sel['ins']->equipe->nome : '' }}
                                </span>
                            </span>
                            <span class="flex flex-col items-end">
                                <span class="text-[13px] text-[#5b6f7c]">até agora</span>
                                <span class="font-bold text-[#003457]">{{ \App\Support\Peso::formatar($sel['total']) }} · {{ $sel['qtd'] }} {{ $sel['qtd'] === 1 ? 'peixe' : 'peixes' }}</span>
                                @if ($equipeRaiaId)
                                    <button type="button" wire:click="trocarPescador" class="mt-1 text-[13px] font-semibold text-[#006b78] underline">Trocar integrante</button>
                                @endif
                            </span>
                        </div>
                    @elseif ($this->integrantesDaRaia->isNotEmpty())
                        {{-- Equipe encontrada pela raia: quem pegou o peixe? --}}
                        @php
                            $equipeDaRaia = $this->integrantesDaRaia->first()->equipe;
                        @endphp
                        <div class="flex flex-col gap-2.5 rounded-xl border-2 border-[#008291] bg-[#f2fafb] p-3">
                            <span class="text-sm text-[#23394a]">
                                Raia {{ trim($busca) }} na Etapa {{ $t->tempo_atual }} · <strong>{{ $equipeDaRaia?->nome }}</strong> · quem pegou o peixe?
                            </span>
                            <div class="grid gap-2 sm:grid-cols-2">
                                @foreach ($this->integrantesDaRaia as $integrante)
                                    <button type="button" wire:key="int-{{ $integrante->id }}" wire:click="selecionar({{ $integrante->id }})"
                                        wire:loading.attr="disabled" wire:target="selecionar"
                                        class="flex min-h-14 items-center gap-3 rounded-xl border border-[#c9d8de] bg-white px-3 py-2 text-left font-semibold hover:border-[#008291] disabled:opacity-60 data-loading:border-2 data-loading:border-[#008291] data-loading:bg-[#f2fafb] data-loading:opacity-100">
                                        <x-pescador-avatar :url="$integrante->pescador->foto_url" :nome="$integrante->pescador->nome" size="36" />
                                        <span class="min-w-0 flex-1 truncate text-[16px]">{{ $integrante->pescador->nome_exibicao }}</span>
                                        <flux:icon.loading wire:loading wire:target="selecionar({{ $integrante->id }})" class="size-5 text-[#008291]" />
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @elseif ($this->sugestoes->isNotEmpty())
                        <ul class="flex flex-col overflow-hidden rounded-xl border border-[#dde8ec]">
                            @foreach ($this->sugestoes as $s)
                                <li wire:key="sug-{{ $s->id }}">
                                    <button type="button" wire:click="selecionar({{ $s->id }})"
                                        wire:loading.attr="disabled" wire:target="selecionar"
                                        class="flex min-h-12 w-full items-center gap-3 border-b border-[#edf3f5] px-3 py-2 text-left hover:bg-[#f2fafb] disabled:opacity-60 data-loading:bg-[#e3f3f4] data-loading:opacity-100">
                                        <x-pescador-avatar :url="$s->pescador->foto_url" :nome="$s->pescador->nome" size="32" />
                                        <span class="flex-1 font-semibold">{{ $s->pescador->nome }}</span>
                                        <span class="text-sm text-[#5b6f7c]">{{ $s->equipe?->nome }}</span>
                                        <flux:icon.loading wire:loading wire:target="selecionar({{ $s->id }})" class="size-5 text-[#008291]" />
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    @elseif (trim($busca) !== '')
                        <p class="text-sm text-[#b45309]">
                            {{ ctype_digit(trim($busca)) ? 'Ninguém na raia '.trim($busca).' na Etapa '.$t->tempo_atual.'.' : 'Nenhum pescador encontrado.' }}
                        </p>
                    @endif
                </div>

                {{-- 2. Espécie --}}
                <div class="flex flex-col gap-2">
                    <span class="text-sm font-bold">2. Espécie</span>
                    {{-- O peixe fica marcado na hora do toque (sem esperar o servidor); vai junto no Registrar --}}
                    <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-3">
                        @foreach ($this->peixes as $px)
                            <button type="button" wire:key="px-{{ $px->id }}" x-on:click="$wire.peixeId = {{ $px->id }}"
                                x-bind:aria-pressed="$wire.peixeId === {{ $px->id }} ? 'true' : 'false'"
                                x-bind:class="$wire.peixeId === {{ $px->id }} ? 'border-2 border-[#008291] bg-[#f2fafb]' : 'border border-[#dde8ec] bg-white hover:bg-[#f8fbfc]'"
                                class="flex min-h-[100px] flex-col items-center justify-center gap-1.5 rounded-2xl p-2.5 text-sm font-semibold">
                                <x-peixe-foto :url="$px->foto_url" :nome="$px->nome" size="56" />
                                <span class="text-center leading-tight">{{ $px->nome }}</span>
                            </button>
                        @endforeach
                    </div>
                    <flux:error name="peixeId" />
                </div>

                {{-- 3. Peso --}}
                <div class="flex flex-col gap-2">
                    <label for="peso" class="text-sm font-bold">3. Peso</label>
                    <div class="flex items-center gap-2.5">
                        {{-- Não envia a cada tecla: o peso vai junto no Registrar (bem mais leve em internet ruim) --}}
                        <input id="peso" type="text" inputmode="decimal" autocomplete="off"
                            wire:model="peso" placeholder="0,000"
                            class="h-16 flex-1 rounded-xl border border-[#c9d8de] px-4 text-right text-[34px] font-bold tabular-nums outline-none focus:border-[#008291] focus:ring-[3px] focus:ring-[#008291]/20">
                        <span class="text-2xl font-bold text-[#4a5f6e]">kg</span>
                    </div>
                    <span class="text-[13px] text-[#5b6f7c]">Use vírgula para os gramas: 4,850 = 4 kg e 850 g</span>
                    <flux:error name="peso" />
                </div>

                {{-- Pesagem repetida: o mesmo peixe acabou de ser registrado (provável toque duplo) --}}
                @if ($avisoRepetido)
                    <div class="flex flex-col gap-3 rounded-xl border-2 border-[#f3d9a4] bg-[#fff7e6] p-4 text-[#7a4b00]" role="alert">
                        <p class="flex items-start gap-2 text-[15px] font-semibold">
                            <flux:icon.exclamation-triangle class="size-5 shrink-0" />
                            {{ $avisoRepetido }}
                        </p>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" wire:click="registrar(true)" wire:loading.attr="disabled" wire:target="registrar"
                                class="flex min-h-11 items-center gap-2 rounded-lg bg-[#b45309] px-4 font-bold text-white disabled:opacity-60">
                                <flux:icon.loading wire:loading wire:target="registrar" class="size-5" />
                                É outro peixe, registrar mesmo assim
                            </button>
                            <button type="button" wire:click="$set('avisoRepetido', null)"
                                class="min-h-11 rounded-lg border border-[#d9b56b] bg-white px-4 font-semibold">
                                Não, foi repetido
                            </button>
                        </div>
                    </div>
                @endif

                {{-- Enquanto registra: rodinha, texto "Registrando..." e botão travado (libera assim que o servidor responde) --}}
                <button type="submit" wire:loading.attr="disabled" wire:target="registrar"
                    class="flex min-h-[60px] items-center justify-center gap-2.5 rounded-xl bg-[#008291] px-4 text-[19px] font-bold text-white hover:bg-[#006b78] disabled:opacity-60">
                    <span wire:loading.remove wire:target="registrar" class="flex items-center gap-2.5">
                        <flux:icon.check class="size-6" />
                        <span x-text="$wire.peso && @js($sel !== null) ? 'Registrar ' + $wire.peso + ' kg para ' + @js($sel ? $sel['ins']->pescador->nome_exibicao : '') : 'Registrar pesagem'">Registrar pesagem</span>
                    </span>
                    <span wire:loading wire:target="registrar" class="flex items-center gap-2.5">
                        <flux:icon.loading class="size-6" />
                        Registrando... aguarde
                    </span>
                </button>
            </form>

            <div class="flex flex-col gap-6">
                {{-- ===== Pesagens (todas, com filtro) ===== --}}
                @php
                    $pesagens = $this->pesagens;
                @endphp
                <section id="lista-pesagens" class="flex scroll-mt-4 flex-col gap-3 rounded-2xl border border-[#dde8ec] bg-white p-5 sm:p-6">
                    <div class="flex items-end justify-between gap-3">
                        <h2 class="text-lg font-bold">Pesagens</h2>
                        <span class="text-[13px] text-[#5b6f7c]">
                            @if ($this->temFiltro())
                                {{ $pesagens->total() }} encontrada(s) de {{ $this->totalPesagens }}
                            @else
                                {{ $this->totalPesagens }} no total
                            @endif
                        </span>
                    </div>

                    <div class="grid grid-cols-[minmax(0,1fr)_auto_auto] items-end gap-2">
                        <flux:input wire:model.live.debounce.300ms="filtroPescador" size="sm" icon="magnifying-glass"
                            placeholder="Pescador ou equipe" aria-label="Filtrar por pescador ou equipe" />
                        <flux:select wire:model.live="filtroEtapa" size="sm" aria-label="Filtrar por etapa" class="w-32">
                            <option value="">Todas etapas</option>
                            @for ($n = 1; $n <= max(1, (int) $t->tempo_atual); $n++)
                                <option value="{{ $n }}">Etapa {{ $n }}</option>
                            @endfor
                        </flux:select>
                        <flux:input wire:model.live.debounce.300ms="filtroNumero" size="sm" inputmode="numeric"
                            placeholder="Nº" aria-label="Filtrar pelo nº da pesagem" class="w-20" />
                    </div>
                    @if ($this->temFiltro())
                        <button type="button" wire:click="limparFiltros" class="self-start text-[13px] font-semibold text-[#006b78] underline">Limpar filtros</button>
                    @endif

                    {{-- Avisos da impressora: a pesagem já está gravada, só o papel que não saiu --}}
                    @if ($this->comprovantesComErro > 0)
                        <div class="rounded-xl border border-[#f1c6b5] bg-[#fdf3ef] px-3.5 py-2.5 text-[13px] text-[#8a3416]" role="alert">
                            <strong>{{ $this->comprovantesComErro }} comprovante(s) não saíram na impressora.</strong>
                            As pesagens estão gravadas. Clique na impressora ao lado da pesagem marcada "não imprimiu" para tentar de novo.
                        </div>
                    @endif
                    @if ($this->comprovantesParados > 0)
                        <div class="rounded-xl border border-[#f3dca4] bg-[#fdf8eb] px-3.5 py-2.5 text-[13px] text-[#7a5300]" role="alert">
                            <strong>{{ $this->comprovantesParados }} comprovante(s) esperando há mais de 1 minuto.</strong>
                            A fila de impressão parece parada: confira se o terminal do <code>composer run torneio</code> está aberto.
                        </div>
                    @endif

                    <ul class="flex flex-col">
                        @forelse ($pesagens as $c)
                            @php
                                $comprovante = $c->comprovantes->first();
                            @endphp
                            <li wire:key="cap-{{ $c->id }}" class="grid grid-cols-[48px_36px_minmax(0,1fr)_auto_auto] items-center gap-3 border-b border-[#edf3f5] py-2.5 last:border-0 {{ $c->cancelada_em ? 'opacity-50' : '' }}">
                                <span class="text-[13px] text-[#5b6f7c]">{{ $c->created_at->format('H:i') }}</span>
                                <x-pescador-avatar :url="$c->inscricao->pescador->foto_url" :nome="$c->inscricao->pescador->nome" size="36" />
                                <span class="flex min-w-0 flex-col">
                                    <span class="truncate font-semibold">{{ $c->inscricao->pescador->nome_exibicao }}</span>
                                    <span class="truncate text-[13px] text-[#5b6f7c]">
                                        nº {{ $c->id }} · {{ $c->inscricao->equipe ? $c->inscricao->equipe->nome.' · ' : '' }}{{ $c->raia ? 'Raia '.$c->raia.' · ' : '' }}{{ $c->peixe->nome }} · Etapa {{ $c->tempo }}
                                        @if ($c->cancelada_em) · <span class="font-semibold text-[#b4441f]">cancelada</span>@elseif ($c->historico->isNotEmpty()) · <span class="text-[#b45309]">corrigida por {{ $c->historico->first()->user?->name }}</span>@endif
                                        @if ($comprovante?->status === \App\Models\TorneioComprovante::ERRO)
                                            · <span class="font-semibold text-[#b4441f]" title="{{ $comprovante->erro }}">não imprimiu</span>
                                        @elseif ($comprovante?->status === \App\Models\TorneioComprovante::PENDENTE)
                                            · <span class="text-[#7a5300]">imprimindo…</span>
                                        @endif
                                    </span>
                                </span>
                                <span class="font-bold tabular-nums text-[#003457] {{ $c->cancelada_em ? 'line-through' : '' }}">{{ $c->peso_formatado }}</span>
                                <span class="flex items-center">
                                    <button type="button" wire:click="reimprimir({{ $c->id }})"
                                        class="flex size-10 items-center justify-center rounded-lg hover:bg-[#f2fafb] {{ $comprovante?->status === \App\Models\TorneioComprovante::ERRO ? 'text-[#b4441f]' : 'text-[#5b6f7c]' }}"
                                        aria-label="Imprimir 2ª via do comprovante da pesagem nº {{ $c->id }}" title="Imprimir 2ª via">
                                        <flux:icon.printer class="size-5" />
                                    </button>
                                    @if (! $c->cancelada_em)
                                        <button type="button" wire:click="abrirCorrecao({{ $c->id }})"
                                            class="flex size-10 items-center justify-center rounded-lg text-[#5b6f7c] hover:bg-[#f2fafb]"
                                            aria-label="Corrigir pesagem de {{ $c->inscricao->pescador->nome }}">
                                            <flux:icon.pencil-square class="size-5" />
                                        </button>
                                    @endif
                                </span>
                            </li>
                        @empty
                            <li class="py-8 text-center text-sm text-[#5b6f7c]">{{ $this->temFiltro() ? 'Nenhuma pesagem com esse filtro.' : 'Nenhuma pesagem ainda.' }}</li>
                        @endforelse
                    </ul>
                    @if ($pesagens->hasPages())
                        {{ $pesagens->links(data: ['scrollTo' => '#lista-pesagens']) }}
                    @endif
                    <p class="text-[13px] text-[#5b6f7c]">Errou? Clique no lápis para corrigir ou cancelar, inclusive pesagens de etapas anteriores. Fica registrado quem alterou.</p>
                </section>

                {{-- ===== Ocorrências ===== --}}
                <section class="flex flex-col gap-3 rounded-2xl border border-[#dde8ec] bg-white p-5 sm:p-6">
                    <h2 class="text-lg font-bold">Ocorrências</h2>
                    <div class="flex flex-wrap gap-2.5">
                        <flux:button wire:click="abrirDesistencia">Desistência</flux:button>
                    </div>
                    <p class="text-[13px] text-[#5b6f7c]">Quem desiste sai do ranking e o peso dele não conta mais. Marcou errado? Clique em "Desfazer".</p>

                    @if ($this->desistentes->isNotEmpty())
                        <ul class="flex flex-col border-t border-[#edf3f5]">
                            @foreach ($this->desistentes as $d)
                                @php
                                    $marcou = $d->ocorrencias->firstWhere('acao', \App\Models\TorneioInscricaoOcorrencia::DESISTIU);
                                    $desfeitas = $d->ocorrencias->where('acao', \App\Models\TorneioInscricaoOcorrencia::DESISTENCIA_DESFEITA);
                                @endphp
                                <li wire:key="desist-{{ $d->id }}" class="flex items-center gap-3 border-b border-[#edf3f5] py-2.5 last:border-0">
                                    <x-pescador-avatar :url="$d->pescador->foto_url" :nome="$d->pescador->nome" size="36" :inativo="true" />
                                    <span class="flex min-w-0 flex-1 flex-col">
                                        <span class="truncate font-semibold">{{ $d->pescador->nome_exibicao }}{{ $d->equipe ? ' · '.$d->equipe->nome : '' }}</span>
                                        <span class="text-[13px] text-[#5b6f7c]">
                                            Desistiu às {{ $d->desistiu_em?->format('H:i') }} · marcado por {{ $marcou?->user?->name ?? '—' }}
                                            @if ($desfeitas->isNotEmpty())
                                                · já foi desfeita {{ $desfeitas->count() }}× antes
                                            @endif
                                        </span>
                                    </span>
                                    <flux:button size="sm" icon="arrow-uturn-left" wire:click="desfazerDesistencia({{ $d->id }})"
                                        wire:confirm="Desfazer a desistência de {{ $d->pescador->nome }}? Ele volta ao ranking e as pesagens dele voltam a contar.">
                                        Desfazer
                                    </flux:button>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    @if ($this->historicoOcorrencias->isNotEmpty())
                        <div x-data="{ aberto: false }" class="text-[13px] text-[#4a5f6e]">
                            <button type="button" x-on:click="aberto = ! aberto" x-bind:aria-expanded="aberto"
                                class="font-semibold text-[#006b78] underline">
                                <span x-text="aberto ? 'Esconder histórico de ocorrências' : 'Ver histórico de ocorrências'"></span>
                            </button>
                            <ul x-show="aberto" x-cloak class="mt-2 flex flex-col gap-1">
                                @foreach ($this->historicoOcorrencias as $oc)
                                    <li wire:key="oc-{{ $oc->id }}">
                                        {{ $oc->created_at->format('H:i') }} ·
                                        <strong>{{ $oc->user?->name ?? '—' }}</strong>
                                        {{ $oc->acao === \App\Models\TorneioInscricaoOcorrencia::DESISTIU ? 'marcou a desistência de' : 'desfez a desistência de' }}
                                        {{ $oc->inscricao->pescador->nome }}
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </section>

                {{-- ===== Impressora dos comprovantes (administrador) ===== --}}
                @if ($ehAdmin)
                    @php
                        $teste = $this->ultimoTeste;
                        $enderecoAtual = $this->enderecoAtual();
                    @endphp
                    <section class="flex flex-col gap-3 rounded-2xl border border-[#dde8ec] bg-white p-5 sm:p-6">
                        <div class="flex items-center justify-between gap-3">
                            <h2 class="text-lg font-bold">Impressora</h2>
                            <flux:switch wire:model.live="impressaoAtiva" label="Imprimir comprovantes" align="left" />
                        </div>
                        <p class="text-[13px] text-[#5b6f7c]">
                            Cada pesagem, correção e cancelamento sai em 2 vias (organização e pescador) na impressora
                            <strong>{{ \App\Support\Impressora\ImpressoraEscpos::destino() }}</strong>, mesmo feita pelo celular.
                            Se a impressora falhar, a pesagem continua gravada normalmente.
                        </p>

                        <form wire:submit="salvarEnderecoPublico" class="flex flex-col gap-2">
                            <flux:input wire:model="enderecoPublico" label="Endereço público (para o QR code)"
                                placeholder="https://abc-def.trycloudflare.com" />
                            <flux:error name="enderecoPublico" />
                            <p class="text-[13px] text-[#5b6f7c]">
                                É o link que o <code>cloudflared</code> mostra quando sobe o túnel. Ele muda a cada vez: cole o do dia.
                                Vazio = o comprovante sai sem QR code.
                            </p>
                            <div class="flex flex-wrap gap-2">
                                <flux:button type="submit" size="sm">Salvar endereço</flux:button>
                                @if ($enderecoAtual && $enderecoAtual !== $enderecoPublico)
                                    <flux:button type="button" size="sm" variant="primary" wire:click="usarEnderecoAtual">
                                        Usar o endereço que estou acessando
                                    </flux:button>
                                @endif
                            </div>
                        </form>

                        <div class="flex flex-col gap-1.5 border-t border-[#edf3f5] pt-3">
                            <div>
                                <flux:button size="sm" icon="printer" wire:click="imprimirPaginaDeTeste">Página de teste</flux:button>
                            </div>
                            <p class="text-[13px] text-[#5b6f7c]">Imprime mesmo com a impressão desligada. Confira o corte, os acentos e o QR code.</p>
                            @if ($teste)
                                <p class="text-[13px] {{ $teste->status === \App\Models\TorneioComprovante::ERRO ? 'text-[#b4441f]' : 'text-[#4a5f6e]' }}">
                                    Último teste ({{ $teste->created_at->format('d/m H:i') }}):
                                    @if ($teste->status === \App\Models\TorneioComprovante::IMPRESSO)
                                        entregue à impressora às {{ $teste->impresso_em?->format('H:i:s') }}.
                                    @elseif ($teste->status === \App\Models\TorneioComprovante::ERRO)
                                        não imprimiu: {{ $teste->erro }}
                                    @else
                                        aguardando a fila de impressão… (se não mudar, o <code>composer run torneio</code> não está rodando)
                                    @endif
                                </p>
                            @endif
                        </div>
                    </section>
                @endif
            </div>
        </div>

        {{-- ===== Modal: corrigir / cancelar ===== --}}
        <flux:modal name="corrigir" class="w-full max-w-md">
            <div class="flex flex-col gap-4">
                <h2 class="text-xl font-bold text-[#003457]">Corrigir pesagem</h2>

                <flux:select wire:model="editPeixeId" label="Espécie">
                    @foreach (\App\Models\Peixe::orderBy('nome')->get() as $px)
                        <option value="{{ $px->id }}">{{ $px->nome }}</option>
                    @endforeach
                </flux:select>
                <flux:error name="editPeixeId" />

                <flux:input wire:model="editPeso" label="Peso (kg)" inputmode="decimal" />

                <flux:textarea wire:model="motivo" label="Motivo" rows="2" placeholder="Obrigatório para cancelar. Ex.: pesado no pescador errado" />

                <div class="flex flex-wrap justify-between gap-2">
                    <flux:button variant="danger" wire:click="cancelarCaptura"
                        wire:confirm="Cancelar esta pesagem? Ela deixa de contar no ranking.">
                        Cancelar pesagem
                    </flux:button>
                    <span class="flex gap-2">
                        <flux:modal.close><flux:button variant="ghost">Fechar</flux:button></flux:modal.close>
                        <flux:button variant="primary" wire:click="salvarCorrecao">Salvar correção</flux:button>
                    </span>
                </div>
            </div>
        </flux:modal>

        {{-- ===== Modal: ajustar horários da etapa (administrador) ===== --}}
        <flux:modal name="ajustar-horarios" class="w-full max-w-md">
            <form wire:submit="salvarAjuste" class="flex flex-col gap-4">
                <h2 class="text-xl font-bold text-[#003457]">Ajustar horários da Etapa {{ $t->tempo_atual }}</h2>
                <p class="text-sm text-[#4a5f6e]">
                    Use para deixar o horário exato. Ex.: a pesca começou 08:20, mas clicaram 08:23.
                    Se o término ficar depois de agora, a etapa volta a rodar até esse horário.
                </p>
                <div class="grid grid-cols-2 gap-3">
                    <flux:input wire:model="ajusteInicio" type="time" label="Começou às" />
                    <flux:input wire:model="ajusteTermino" type="time" label="Termina às" />
                </div>
                <flux:error name="ajusteInicio" />
                <flux:error name="ajusteTermino" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Cancelar</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary">Salvar horários</flux:button>
                </div>
            </form>
        </flux:modal>

        {{-- ===== Modal: desistência ===== --}}
        <flux:modal name="desistencia" class="w-full max-w-md">
            <div class="flex flex-col gap-4">
                <h2 class="text-xl font-bold text-[#003457]">Desistência</h2>
                <p class="text-sm text-[#4a5f6e]">O pescador sai do ranking e o peso dele não conta mais{{ $t->isEquipe() ? ', nem para a equipe' : '' }}.</p>
                <flux:select wire:model="ocInscricaoId" label="Quem desistiu?">
                    <option value="">Escolha o pescador</option>
                    @foreach ($this->inscritosAtivos as $i)
                        <option value="{{ $i->id }}">{{ $i->pescador->nome }}{{ $i->equipe ? ' · '.$i->equipe->nome : '' }}</option>
                    @endforeach
                </flux:select>
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Cancelar</flux:button></flux:modal.close>
                    <flux:button variant="danger" wire:click="confirmarDesistencia">Confirmar desistência</flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>
