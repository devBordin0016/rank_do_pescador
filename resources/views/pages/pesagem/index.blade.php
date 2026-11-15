<?php

use App\Enums\StatusTorneio;
use App\Models\Peixe;
use App\Models\Pescador;
use App\Models\Torneio;
use App\Models\TorneioCaptura;
use App\Models\TorneioCapturaHistorico;
use App\Models\TorneioInscricao;
use App\Models\TorneioRaia;
use App\Support\Peso;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Pesagem')] class extends Component {
    #[Locked]
    public ?int $torneioId = null;

    // ---- Registrar pesagem ----
    public string $busca = '';
    public ?int $inscricaoId = null;
    public ?int $peixeId = null;
    public string $peso = '';

    // ---- Corrigir / cancelar ----
    public ?int $editCapturaId = null;
    public ?int $editPeixeId = null;
    public string $editPeso = '';
    public string $motivo = '';

    // ---- Ocorrências ----
    public $ocInscricaoId = '';
    public $ocNovoPescadorId = '';

    public function mount(): void
    {
        $this->autorizar();
        $this->torneioId = Torneio::emAndamento()?->id;
    }

    private function autorizar(): void
    {
        $u = auth()->user();
        abort_unless($u?->ativo && ($u->isAdmin() || $u->isOperador()), 403);
    }

    #[Computed]
    public function torneio(): ?Torneio
    {
        $t = $this->torneioId ? Torneio::find($this->torneioId) : null;
        $t?->sincronizarTempo();

        return $t;
    }

    /** Garante que o torneio continua em andamento antes de qualquer alteração */
    private function torneioAtivo(): Torneio
    {
        $this->autorizar();
        $t = Torneio::findOrFail($this->torneioId);
        abort_unless($t->isEmAndamento(), 403, 'Este torneio não está em andamento.');
        $t->sincronizarTempo();

        return $t;
    }

    // =====================================================================
    // Busca do pescador: nº da raia (no tempo atual) ou nome/apelido
    // =====================================================================

    public function updatedBusca(): void
    {
        $this->inscricaoId = null;
        $t = $this->torneio;
        $termo = trim($this->busca);

        if ($t && ctype_digit($termo)) {
            $raia = TorneioRaia::where('torneio_id', $t->id)
                ->where('tempo', $t->tempo_atual)
                ->where('raia', (int) $termo)
                ->first();

            if ($raia && TorneioInscricao::whereKey($raia->inscricao_id)->where('situacao', 'ativo')->exists()) {
                $this->inscricaoId = $raia->inscricao_id;
            }
        }
    }

    #[Computed]
    public function sugestoes()
    {
        $termo = trim($this->busca);
        if (! $this->torneioId || $this->inscricaoId || mb_strlen($termo) < 2 || ctype_digit($termo)) {
            return collect();
        }

        return TorneioInscricao::query()
            ->select('torneio_inscricoes.*')
            ->join('pescadores', 'pescadores.id', '=', 'torneio_inscricoes.pescador_id')
            ->join('users', 'users.id', '=', 'pescadores.user_id')
            ->with(['pescador.user', 'equipe'])
            ->where('torneio_inscricoes.torneio_id', $this->torneioId)
            ->where('torneio_inscricoes.situacao', 'ativo')
            ->where(fn ($q) => $q->where('users.name', 'like', "%{$termo}%")->orWhere('pescadores.apelido', 'like', "%{$termo}%"))
            ->orderBy('users.name')
            ->limit(8)
            ->get();
    }

    public function selecionar(int $inscricaoId): void
    {
        $this->inscricaoId = $inscricaoId;
    }

    #[Computed]
    public function selecionado(): ?array
    {
        if (! $this->inscricaoId || ! $this->torneio) {
            return null;
        }

        $ins = TorneioInscricao::with(['pescador.user', 'equipe'])
            ->where('torneio_id', $this->torneioId)
            ->find($this->inscricaoId);

        if (! $ins) {
            return null;
        }

        $raia = TorneioRaia::where('inscricao_id', $ins->id)->where('tempo', $this->torneio->tempo_atual)->value('raia');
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

    #[Computed]
    public function pesoGramas(): ?int
    {
        return Peso::paraGramas($this->peso);
    }

    // =====================================================================
    // Registrar
    // =====================================================================

    public function registrar(): void
    {
        $t = $this->torneioAtivo();

        $ins = $this->inscricaoId
            ? TorneioInscricao::with('pescador.user')->where('torneio_id', $t->id)->find($this->inscricaoId)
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

        $raia = TorneioRaia::where('inscricao_id', $ins->id)->where('tempo', $t->tempo_atual)->value('raia');

        TorneioCaptura::create([
            'torneio_id' => $t->id,
            'inscricao_id' => $ins->id,
            'peixe_id' => $peixe->id,
            'peso_gramas' => $gramas,
            'tempo' => $t->tempo_atual,
            'raia' => $raia,
            'registrado_por' => auth()->id(),
        ]);

        Flux::toast(variant: 'success', text: 'Registrado: '.Peso::formatar($gramas)." de {$peixe->nome} para {$ins->pescador->nome_exibicao}".($raia ? " (raia {$raia})" : '').'.');

        $this->reset(['busca', 'inscricaoId', 'peixeId', 'peso']);
        $this->resetValidation();
        $this->dispatch('pesagem-registrada');
    }

    #[Computed]
    public function ultimas()
    {
        if (! $this->torneioId) {
            return collect();
        }

        return TorneioCaptura::with(['inscricao.pescador.user', 'peixe', 'historico.user'])
            ->where('torneio_id', $this->torneioId)
            ->latest('id')
            ->limit(15)
            ->get();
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

        Flux::modal('corrigir')->close();
        Flux::toast(text: 'Pesagem cancelada. Ela não conta mais no ranking.');
    }

    // =====================================================================
    // Ocorrências: desistência e substituição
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
            ->join('users', 'users.id', '=', 'pescadores.user_id')
            ->with(['pescador.user', 'equipe'])
            ->where('torneio_inscricoes.torneio_id', $this->torneioId)
            ->where('torneio_inscricoes.situacao', 'ativo')
            ->orderBy('users.name')
            ->get();
    }

    #[Computed]
    public function pescadoresLivres()
    {
        if (! $this->torneioId) {
            return collect();
        }

        return Pescador::query()
            ->select('pescadores.*')
            ->join('users', 'users.id', '=', 'pescadores.user_id')
            ->with('user')
            ->where('users.ativo', true)
            ->whereNotIn('pescadores.id', TorneioInscricao::where('torneio_id', $this->torneioId)->select('pescador_id'))
            ->orderBy('users.name')
            ->get();
    }

    public function abrirOcorrencia(string $tipo): void
    {
        $this->torneioAtivo();
        $this->reset(['ocInscricaoId', 'ocNovoPescadorId']);
        $this->resetValidation();
        Flux::modal($tipo === 'desistencia' ? 'desistencia' : 'substituicao')->show();
    }

    public function confirmarDesistencia(): void
    {
        $t = $this->torneioAtivo();
        $ins = TorneioInscricao::with('pescador.user')->where('torneio_id', $t->id)->where('situacao', 'ativo')->find((int) $this->ocInscricaoId);

        if (! $ins) {
            $this->addError('ocInscricaoId', 'Escolha quem desistiu.');
            return;
        }

        $ins->update(['situacao' => 'desistiu', 'desistiu_em' => now()]);

        Flux::modal('desistencia')->close();
        Flux::toast(text: "{$ins->pescador->user->name} desistiu e saiu do ranking.");
    }

    public function confirmarSubstituicao(): void
    {
        $t = $this->torneioAtivo();
        $ins = TorneioInscricao::with('pescador.user')->where('torneio_id', $t->id)->where('situacao', 'ativo')->find((int) $this->ocInscricaoId);
        $novo = Pescador::with('user')->find((int) $this->ocNovoPescadorId);

        if (! $ins) {
            $this->addError('ocInscricaoId', 'Escolha quem vai sair.');
            return;
        }
        if (! $novo || ! $novo->user->ativo) {
            $this->addError('ocNovoPescadorId', 'Escolha quem vai entrar.');
            return;
        }
        if (TorneioInscricao::where('torneio_id', $t->id)->where('pescador_id', $novo->id)->exists()) {
            $this->addError('ocNovoPescadorId', 'Este pescador já está no torneio.');
            return;
        }

        $saiu = $ins->pescador->user->name;

        $ins->update([
            'pescador_original_id' => $ins->pescador_original_id ?: $ins->pescador_id,
            'pescador_id' => $novo->id,
            'substituido_em' => now(),
        ]);

        Flux::modal('substituicao')->close();
        Flux::toast(variant: 'success', text: "{$novo->user->name} entrou no lugar de {$saiu}, mantendo a raia e o peso já feito.");
    }

    // =====================================================================
    // Tempos e encerramento
    // =====================================================================

    public function avancarTempo(): void
    {
        $t = $this->torneioAtivo();

        if ($t->avancarTempo()) {
            Flux::toast(variant: 'success', text: "Tempo {$t->tempo_atual} iniciado. Todos trocam de raia.");
        } else {
            Flux::toast(variant: 'danger', text: 'Este já é o último tempo.');
        }
    }

    public function encerrarTorneio(): void
    {
        $t = $this->torneioAtivo();
        abort_unless(auth()->user()->isAdmin(), 403);

        $t->update(['status' => StatusTorneio::Encerrado, 'encerrado_em' => now()]);

        session()->flash('torneio_encerrado', $t->nome);
        $this->redirectRoute('torneios.index', navigate: true);
    }

    /** Chamado pelo relógio da tela quando o tempo zera */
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
            $esgotado = $t->temposEsgotados();
            $fimIso = $t->fimTempoAtual()?->toIso8601String();
            $sel = $this->selecionado;
            $gramas = $this->pesoGramas;
        @endphp

        {{-- Cabeçalho do torneio + relógio --}}
        <section class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-[#dde8ec] bg-white px-5 py-4">
            <div class="flex flex-col">
                <span class="flex items-center gap-2 text-lg font-bold text-[#003457]">
                    <span class="size-2.5 rounded-full bg-green-600"></span>{{ $t->nome }}
                </span>
                <span class="text-sm text-[#5b6f7c]">Em andamento · {{ $t->nomeModalidade() }} · {{ $this->totalPesagens }} pesagens</span>
            </div>

            <div class="flex flex-wrap items-center gap-3">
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
                    class="flex items-center gap-2 rounded-full px-3.5 py-1.5 font-bold text-white {{ $esgotado ? 'bg-[#b45309]' : 'bg-[#003457]' }}">
                    <flux:icon.clock class="size-5" />
                    @if ($esgotado)
                        Tempos encerrados · aguardando encerrar
                    @else
                        Tempo {{ $t->tempo_atual }} de {{ $t->qtd_tempos }} · faltam <span x-text="resta" class="tabular-nums"></span>
                    @endif
                </span>

                @if ($t->tempo_atual < $t->qtd_tempos)
                    <flux:button wire:click="avancarTempo"
                        wire:confirm="Encerrar o Tempo {{ $t->tempo_atual }} agora e começar o Tempo {{ $t->tempo_atual + 1 }}? Todos trocam de raia.">
                        Avançar tempo
                    </flux:button>
                @endif

                @if (auth()->user()->isAdmin())
                    <flux:button variant="danger" icon="stop-circle" wire:click="encerrarTorneio"
                        wire:confirm="Encerrar o torneio {{ $t->nome }}? A pesagem fecha e o resultado fica final.">
                        Encerrar torneio
                    </flux:button>
                @endif
            </div>
        </section>

        <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)]">
            {{-- ===== Registrar ===== --}}
            <form wire:submit="registrar" class="flex flex-col gap-5 rounded-2xl border border-[#dde8ec] bg-white p-5 sm:p-6"
                x-on:pesagem-registrada.window="$nextTick(() => $refs.busca.focus())">
                <div class="flex flex-col gap-1">
                    <h1 class="text-[26px] font-bold leading-tight text-[#003457]">Registrar pesagem</h1>
                    <p class="text-sm text-[#5b6f7c]">Digite a raia ou o nome do pescador, escolha o peixe e o peso</p>
                </div>

                {{-- 1. Pescador --}}
                <div class="flex flex-col gap-2">
                    <label for="busca" class="text-sm font-bold">1. Pescador</label>
                    <input id="busca" x-ref="busca" type="text" autocomplete="off" autofocus
                        wire:model.live.debounce.250ms="busca"
                        placeholder="Nº da raia (ex.: 19) ou nome"
                        class="h-14 rounded-xl border border-[#c9d8de] px-4 text-[22px] font-bold outline-none focus:border-[#008291] focus:ring-[3px] focus:ring-[#008291]/20">
                    <flux:error name="busca" />

                    @if ($sel)
                        <div class="flex items-center gap-3 rounded-xl border-2 border-[#008291] bg-[#f2fafb] p-3">
                            <x-pescador-avatar :url="$sel['ins']->pescador->foto_url" :nome="$sel['ins']->pescador->user->name" size="48" />
                            <span class="flex min-w-0 flex-1 flex-col">
                                <span class="truncate text-[17px] font-bold">{{ $sel['ins']->pescador->nome_exibicao }}</span>
                                <span class="text-sm text-[#4a5f6e]">
                                    {{ $sel['raia'] ? 'Raia '.$sel['raia'].' no Tempo '.$t->tempo_atual : 'Sem raia neste tempo' }}{{ $sel['ins']->equipe ? ' · '.$sel['ins']->equipe->nome : '' }}
                                </span>
                            </span>
                            <span class="flex flex-col items-end">
                                <span class="text-[13px] text-[#5b6f7c]">até agora</span>
                                <span class="font-bold text-[#003457]">{{ \App\Support\Peso::formatar($sel['total']) }} · {{ $sel['qtd'] }} {{ $sel['qtd'] === 1 ? 'peixe' : 'peixes' }}</span>
                            </span>
                        </div>
                    @elseif ($this->sugestoes->isNotEmpty())
                        <ul class="flex flex-col overflow-hidden rounded-xl border border-[#dde8ec]">
                            @foreach ($this->sugestoes as $s)
                                <li wire:key="sug-{{ $s->id }}">
                                    <button type="button" wire:click="selecionar({{ $s->id }})"
                                        class="flex min-h-12 w-full items-center gap-3 border-b border-[#edf3f5] px-3 py-2 text-left hover:bg-[#f2fafb]">
                                        <x-pescador-avatar :url="$s->pescador->foto_url" :nome="$s->pescador->user->name" size="32" />
                                        <span class="flex-1 font-semibold">{{ $s->pescador->user->name }}</span>
                                        <span class="text-sm text-[#5b6f7c]">{{ $s->equipe?->nome }}</span>
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    @elseif (trim($busca) !== '')
                        <p class="text-sm text-[#b45309]">
                            {{ ctype_digit(trim($busca)) ? 'Ninguém na raia '.trim($busca).' no Tempo '.$t->tempo_atual.'.' : 'Nenhum pescador encontrado.' }}
                        </p>
                    @endif
                </div>

                {{-- 2. Espécie --}}
                <div class="flex flex-col gap-2">
                    <span class="text-sm font-bold">2. Espécie</span>
                    <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-3">
                        @foreach ($this->peixes as $px)
                            <button type="button" wire:key="px-{{ $px->id }}" wire:click="$set('peixeId', {{ $px->id }})"
                                aria-pressed="{{ $peixeId === $px->id ? 'true' : 'false' }}"
                                class="flex min-h-[100px] flex-col items-center justify-center gap-1.5 rounded-2xl p-2.5 text-sm font-semibold
                                    {{ $peixeId === $px->id ? 'border-2 border-[#008291] bg-[#f2fafb]' : 'border border-[#dde8ec] bg-white hover:bg-[#f8fbfc]' }}">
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
                        <input id="peso" type="text" inputmode="decimal" autocomplete="off"
                            wire:model.live.debounce.200ms="peso" placeholder="0,000"
                            class="h-16 flex-1 rounded-xl border border-[#c9d8de] px-4 text-right text-[34px] font-bold tabular-nums outline-none focus:border-[#008291] focus:ring-[3px] focus:ring-[#008291]/20">
                        <span class="text-2xl font-bold text-[#4a5f6e]">kg</span>
                    </div>
                    <span class="text-[13px] text-[#5b6f7c]">Use vírgula para os gramas: 4,850 = 4 kg e 850 g</span>
                    <flux:error name="peso" />
                </div>

                <button type="submit" wire:loading.attr="disabled" wire:target="registrar"
                    class="flex min-h-[60px] items-center justify-center gap-2.5 rounded-xl bg-[#008291] px-4 text-[19px] font-bold text-white hover:bg-[#006b78] disabled:opacity-60">
                    <flux:icon.check class="size-6" />
                    @if ($sel && $gramas)
                        Registrar {{ \App\Support\Peso::formatar($gramas) }} para {{ $sel['ins']->pescador->nome_exibicao }}
                    @else
                        Registrar pesagem
                    @endif
                </button>
            </form>

            <div class="flex flex-col gap-6">
                {{-- ===== Últimas pesagens ===== --}}
                <section class="flex flex-col gap-3 rounded-2xl border border-[#dde8ec] bg-white p-5 sm:p-6">
                    <div class="flex items-end justify-between gap-3">
                        <h2 class="text-lg font-bold">Últimas pesagens</h2>
                        <span class="text-[13px] text-[#5b6f7c]">{{ $this->totalPesagens }} no total</span>
                    </div>

                    <ul class="flex flex-col">
                        @forelse ($this->ultimas as $c)
                            <li wire:key="cap-{{ $c->id }}" class="grid grid-cols-[48px_36px_minmax(0,1fr)_auto_40px] items-center gap-3 border-b border-[#edf3f5] py-2.5 last:border-0 {{ $c->cancelada_em ? 'opacity-50' : '' }}">
                                <span class="text-[13px] text-[#5b6f7c]">{{ $c->created_at->format('H:i') }}</span>
                                <x-pescador-avatar :url="$c->inscricao->pescador->foto_url" :nome="$c->inscricao->pescador->user->name" size="36" />
                                <span class="flex min-w-0 flex-col">
                                    <span class="truncate font-semibold">{{ $c->inscricao->pescador->nome_exibicao }}</span>
                                    <span class="truncate text-[13px] text-[#5b6f7c]">
                                        {{ $c->raia ? 'Raia '.$c->raia.' · ' : '' }}{{ $c->peixe->nome }} · T{{ $c->tempo }}
                                        @if ($c->cancelada_em) · <span class="font-semibold text-[#b4441f]">cancelada</span>@elseif ($c->historico->isNotEmpty()) · <span class="text-[#b45309]">corrigida por {{ $c->historico->first()->user?->name }}</span>@endif
                                    </span>
                                </span>
                                <span class="font-bold tabular-nums text-[#003457] {{ $c->cancelada_em ? 'line-through' : '' }}">{{ $c->peso_formatado }}</span>
                                @if (! $c->cancelada_em)
                                    <button type="button" wire:click="abrirCorrecao({{ $c->id }})"
                                        class="flex size-10 items-center justify-center rounded-lg text-[#5b6f7c] hover:bg-[#f2fafb]"
                                        aria-label="Corrigir pesagem de {{ $c->inscricao->pescador->user->name }}">
                                        <flux:icon.pencil-square class="size-5" />
                                    </button>
                                @else
                                    <span></span>
                                @endif
                            </li>
                        @empty
                            <li class="py-8 text-center text-sm text-[#5b6f7c]">Nenhuma pesagem ainda.</li>
                        @endforelse
                    </ul>
                    <p class="text-[13px] text-[#5b6f7c]">Errou? Clique no lápis para corrigir ou cancelar. Fica registrado quem alterou.</p>
                </section>

                {{-- ===== Ocorrências ===== --}}
                <section class="flex flex-col gap-3 rounded-2xl border border-[#dde8ec] bg-white p-5 sm:p-6">
                    <h2 class="text-lg font-bold">Ocorrências</h2>
                    <div class="flex flex-wrap gap-2.5">
                        <flux:button wire:click="abrirOcorrencia('desistencia')">Desistência</flux:button>
                        <flux:button wire:click="abrirOcorrencia('substituicao')">Substituir pescador</flux:button>
                    </div>
                    <p class="text-[13px] text-[#5b6f7c]">Desistiu: sai do ranking. Substituição: o novo pescador assume a raia e o peso já feito.</p>
                </section>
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

        {{-- ===== Modal: desistência ===== --}}
        <flux:modal name="desistencia" class="w-full max-w-md">
            <div class="flex flex-col gap-4">
                <h2 class="text-xl font-bold text-[#003457]">Desistência</h2>
                <p class="text-sm text-[#4a5f6e]">O pescador sai do ranking e o peso dele não conta mais{{ $t->isEquipe() ? ', nem para a equipe' : '' }}.</p>
                <flux:select wire:model="ocInscricaoId" label="Quem desistiu?">
                    <option value="">Escolha o pescador</option>
                    @foreach ($this->inscritosAtivos as $i)
                        <option value="{{ $i->id }}">{{ $i->pescador->user->name }}{{ $i->equipe ? ' · '.$i->equipe->nome : '' }}</option>
                    @endforeach
                </flux:select>
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Cancelar</flux:button></flux:modal.close>
                    <flux:button variant="danger" wire:click="confirmarDesistencia">Confirmar desistência</flux:button>
                </div>
            </div>
        </flux:modal>

        {{-- ===== Modal: substituição ===== --}}
        <flux:modal name="substituicao" class="w-full max-w-md">
            <div class="flex flex-col gap-4">
                <h2 class="text-xl font-bold text-[#003457]">Substituir pescador</h2>
                <p class="text-sm text-[#4a5f6e]">Quem entra assume a raia, a equipe e o peso já feito.</p>
                <flux:select wire:model="ocInscricaoId" label="Quem sai?">
                    <option value="">Escolha o pescador</option>
                    @foreach ($this->inscritosAtivos as $i)
                        <option value="{{ $i->id }}">{{ $i->pescador->user->name }}{{ $i->equipe ? ' · '.$i->equipe->nome : '' }}</option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="ocNovoPescadorId" label="Quem entra?">
                    <option value="">Escolha o pescador</option>
                    @foreach ($this->pescadoresLivres as $p)
                        <option value="{{ $p->id }}">{{ $p->user->name }}</option>
                    @endforeach
                </flux:select>
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Cancelar</flux:button></flux:modal.close>
                    <flux:button variant="primary" wire:click="confirmarSubstituicao">Confirmar substituição</flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>
