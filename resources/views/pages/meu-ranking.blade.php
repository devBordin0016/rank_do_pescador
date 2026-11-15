<?php

use App\Enums\StatusTorneio;
use App\Models\Torneio;
use App\Models\TorneioInscricao;
use App\Models\TorneioRaia;
use App\Support\Peso;
use App\Support\Ranking;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Tela do pescador no celular: ranking ao vivo do torneio em que ele está inscrito,
 * ou o resultado final do último torneio encerrado.
 */
new #[Layout('layouts::pescador')] #[Title('Ranking')] class extends Component {
    public string $aba = 'peso';

    public function mount(): void
    {
        $u = auth()->user();
        abort_unless($u?->ativo && $u->isPescador() && $u->pescador, 403);
    }

    public function trocarAba(string $aba): void
    {
        if (in_array($aba, ['peso', 'quantidade', 'maior_peixe'], true)) {
            $this->aba = $aba;
        }
    }

    #[Computed]
    public function pescador()
    {
        return auth()->user()->pescador;
    }

    /** Inscrição do pescador no torneio em andamento ou, se não houver, no último encerrado */
    #[Computed]
    public function inscricao(): ?TorneioInscricao
    {
        $base = TorneioInscricao::query()
            ->select('torneio_inscricoes.*')
            ->join('torneios', 'torneios.id', '=', 'torneio_inscricoes.torneio_id')
            ->with(['torneio', 'equipe'])
            ->where(function ($q) {
                $q->where('torneio_inscricoes.pescador_id', $this->pescador->id)
                  ->orWhere('torneio_inscricoes.pescador_original_id', $this->pescador->id);
            });

        return (clone $base)->where('torneios.status', StatusTorneio::EmAndamento->value)->first()
            ?? (clone $base)->where('torneios.status', StatusTorneio::Encerrado->value)
                ->where('torneios.encerrado_em', '>=', now()->subDays(30))
                ->orderByDesc('torneios.encerrado_em')->first();
    }

    #[Computed]
    public function torneio(): ?Torneio
    {
        $t = $this->inscricao?->torneio;
        $t?->sincronizarTempo();

        return $t;
    }

    #[Computed]
    public function ranking(): ?array
    {
        return $this->torneio ? Ranking::calcular($this->torneio) : null;
    }

    /** Este pescador saiu numa substituição (não é mais o titular da vaga) */
    #[Computed]
    public function foiSubstituido(): bool
    {
        return $this->inscricao && $this->inscricao->pescador_id !== $this->pescador->id;
    }

    /** Linha do pescador (ou da equipe dele) no ranking de peso */
    #[Computed]
    public function minhaLinha(): ?array
    {
        if (! $this->ranking || ! $this->inscricao) {
            return null;
        }

        foreach ($this->ranking['peso'] as $l) {
            if (in_array($this->inscricao->id, $l['inscricao_ids'], true)) {
                return $l;
            }
        }

        return null;
    }

    #[Computed]
    public function minhaRaia(): ?int
    {
        $t = $this->torneio;
        if (! $t || ! $t->isEmAndamento() || ! $this->inscricao) {
            return null;
        }

        return TorneioRaia::where('inscricao_id', $this->inscricao->id)->where('tempo', $t->tempo_atual)->value('raia');
    }

    public function sair()
    {
        auth()->guard('web')->logout();
        session()->invalidate();
        session()->regenerateToken();

        return $this->redirectRoute('login');
    }
}; ?>

<div class="mx-auto flex min-h-screen w-full max-w-md flex-col" @if ($this->torneio?->isEmAndamento()) wire:poll.5s @endif>
    @php
        $t = $this->torneio;
        $ins = $this->inscricao;
        $rk = $this->ranking;
        $minha = $this->minhaLinha;
        $porMim = $rk && $ins ? ($rk['por_inscricao'][$ins->id] ?? null) : null;
        $abas = ['peso' => 'Peso', 'quantidade' => 'Quantidade', 'maior_peixe' => 'Maior peixe'];
        $medalhas = [1 => 'bg-[#d4a017]', 2 => 'bg-[#9aa5ad]', 3 => 'bg-[#b87333]'];
    @endphp

    {{-- Topo --}}
    <header class="flex items-center justify-between gap-3 bg-[#003457] px-4 py-3 text-white">
        <span class="flex min-w-0 items-center gap-2.5">
            <img src="{{ asset('images/logo-arnaldao.png') }}" alt="" class="size-9 rounded-full" />
            <span class="flex min-w-0 flex-col leading-tight">
                <span class="text-[11px] uppercase tracking-wider opacity-80">Pesqueiro do Arnaldão</span>
                <span class="truncate font-bold">{{ $t?->nome ?? 'Torneio de Pesca' }}</span>
            </span>
        </span>
        <button type="button" wire:click="sair" class="min-h-11 px-2 text-sm font-semibold text-white">Sair</button>
    </header>

    @if (! $t)
        {{-- Não inscrito --}}
        <main class="flex flex-1 flex-col items-center justify-center gap-4 px-6 py-10 text-center">
            <x-pescador-avatar :url="$this->pescador->foto_url" :nome="auth()->user()->name" size="88" />
            <h1 class="text-2xl font-bold text-[#003457]">Olá, {{ $this->pescador->nome_exibicao }}!</h1>
            <div class="flex w-full flex-col items-center gap-2 rounded-2xl border border-dashed border-[#c9d8de] bg-white p-6">
                <flux:icon.trophy class="size-10 text-[#008291]" />
                <p class="font-semibold text-[#23394a]">Você não está inscrito no torneio em andamento</p>
                <p class="text-sm text-[#5b6f7c]">Quando você for inscrito e o torneio começar, o ranking ao vivo aparece aqui.</p>
            </div>
        </main>
    @else
        {{-- Faixa de situação --}}
        @if ($t->isEmAndamento())
            <div class="flex items-center justify-between gap-2 bg-[#e3f3f4] px-4 py-2.5 text-sm text-[#003457]">
                <span class="flex items-center gap-1.5 font-bold"><span class="size-2 animate-pulse rounded-full bg-green-600"></span>Ao vivo</span>
                @if ($t->temposEsgotados())
                    <span>Tempos encerrados · aguardando resultado</span>
                @else
                    <span wire:key="tempo-{{ $t->tempo_atual }}"
                        x-data="{ fim: new Date('{{ $t->fimTempoAtual()?->toIso8601String() }}').getTime(), resta: '', tick() { const s = Math.max(0, Math.floor((this.fim - Date.now()) / 1000)); this.resta = String(Math.floor(s / 3600)).padStart(2, '0') + ':' + String(Math.floor(s % 3600 / 60)).padStart(2, '0'); } }"
                        x-init="tick(); setInterval(() => tick(), 1000)">
                        Tempo {{ $t->tempo_atual }} de {{ $t->qtd_tempos }} · faltam <span x-text="resta" class="tabular-nums"></span>
                    </span>
                @endif
            </div>
        @else
            <div class="bg-[#fff7e6] px-4 py-2.5 text-center text-sm font-bold text-[#7a4b00]">
                Torneio encerrado · resultado final
            </div>
        @endif

        <main class="flex flex-1 flex-col gap-3 px-4 py-4">
            {{-- Avisos de desistência / substituição --}}
            @if ($this->foiSubstituido)
                <p class="rounded-xl border border-[#f3d9a4] bg-[#fff7e6] px-3 py-2 text-sm text-[#7a4b00]">Você foi substituído neste torneio. Acompanhe o ranking abaixo.</p>
            @elseif ($ins->situacao === 'desistiu')
                <p class="rounded-xl border border-[#f3d9a4] bg-[#fff7e6] px-3 py-2 text-sm text-[#7a4b00]">Você desistiu deste torneio e saiu do ranking.</p>
            @endif

            {{-- Meu cartão --}}
            @if ($t->isEmAndamento() && $minha)
                @php
                    $lista = $rk['peso'];
                    $acima = $minha['posicao'] > 1 ? $lista[$minha['posicao'] - 2] : null;
                @endphp
                <section class="flex flex-col gap-2.5 rounded-2xl border border-[#dde8ec] bg-white p-4">
                    <span class="text-[13px] text-[#5b6f7c]">
                        @if ($t->isEquipe()) Sua equipe · <strong class="text-[#003457]">{{ $minha['nome'] }}</strong> @else Sua posição @endif
                    </span>
                    <div class="flex items-baseline justify-between gap-2">
                        <span class="text-[34px] font-bold leading-none text-[#003457]">{{ $minha['posicao'] }}º lugar</span>
                        <span class="text-xl font-bold tabular-nums text-[#006b78]">{{ \App\Support\Peso::formatar($minha['peso_g']) }}</span>
                    </div>
                    <div class="grid grid-cols-3 gap-2 text-[13px]">
                        <span class="flex flex-col rounded-xl bg-[#f2fafb] p-2">
                            <span class="text-[#5b6f7c]">Sua raia agora</span>
                            <strong class="text-lg text-[#003457]">{{ $this->minhaRaia ?? '—' }}</strong>
                        </span>
                        <span class="flex flex-col rounded-xl bg-[#f2fafb] p-2">
                            <span class="text-[#5b6f7c]">Seus peixes</span>
                            <strong class="text-lg text-[#003457]">{{ $porMim['qtd'] ?? 0 }}</strong>
                        </span>
                        <span class="flex flex-col rounded-xl bg-[#f2fafb] p-2">
                            <span class="text-[#5b6f7c]">Seu maior</span>
                            <strong class="text-lg text-[#003457]">{{ ($porMim['maior_g'] ?? 0) > 0 ? number_format($porMim['maior_g'] / 1000, 1, ',', '.').' kg' : '—' }}</strong>
                        </span>
                    </div>
                    @if ($acima)
                        <span class="text-[13px] font-semibold text-[#b45309]">
                            Faltam {{ \App\Support\Peso::formatar($acima['peso_g'] - $minha['peso_g']) }} para o {{ $acima['posicao'] }}º lugar
                        </span>
                    @elseif ($minha['peso_g'] > 0)
                        <span class="text-[13px] font-semibold text-[#006b78]">Você está na liderança!</span>
                    @endif
                </section>
            @endif

            {{-- Resultado final: destaque do maior peixe --}}
            @if ($t->isEncerrado() && ! empty($rk['maior_peixe']))
                @php
                    $mp = $rk['maior_peixe'][0];
                @endphp
                <section class="flex flex-col items-center gap-2 rounded-2xl border border-[#dde8ec] bg-white p-4 text-center">
                    <span class="text-[13px] text-[#5b6f7c]">Maior peixe do torneio</span>
                    <x-peixe-foto :url="$mp['foto_url']" :nome="$mp['peixe']" size="72" />
                    <span class="text-2xl font-bold text-[#003457]">{{ $mp['peixe'] }} · {{ \App\Support\Peso::formatar($mp['peso_g']) }}</span>
                    <span class="text-sm text-[#4a5f6e]">{{ $mp['pescador'] }}{{ $t->isEquipe() ? ' · '.$mp['nome'] : '' }}</span>
                    @if (! empty($rk['premios']['maior_peixe'][1]))
                        <span class="text-[13px] font-bold text-[#006b78]">Prêmio: {{ $rk['premios']['maior_peixe'][1] }}</span>
                    @endif
                </section>
            @endif

            {{-- Abas --}}
            <div role="tablist" aria-label="Rankings" class="flex gap-1 rounded-xl bg-[#e3ebee] p-1">
                @foreach ($abas as $chave => $rotulo)
                    <button type="button" role="tab" aria-selected="{{ $aba === $chave ? 'true' : 'false' }}"
                        wire:click="trocarAba('{{ $chave }}')"
                        class="min-h-10 flex-1 rounded-lg text-sm {{ $aba === $chave ? 'bg-white font-bold text-[#003457] shadow-sm' : 'font-semibold text-[#4a5f6e]' }}">
                        {{ $rotulo }}
                    </button>
                @endforeach
            </div>

            {{-- Lista --}}
            <ol class="flex flex-col gap-2">
                @forelse ($rk[$aba] as $l)
                    @php
                        $eu = $ins && in_array($ins->id, $l['inscricao_ids'], true);
                        $premio = $t->isEncerrado() && $aba !== 'maior_peixe' ? ($rk['premios'][$aba][$l['posicao']] ?? null) : null;
                        if ($t->isEncerrado() && $aba === 'maior_peixe' && $l['posicao'] === 1) { $premio = $rk['premios']['maior_peixe'][1] ?? null; }
                    @endphp
                    <li wire:key="l-{{ $aba }}-{{ $l['chave'] }}"
                        class="flex flex-col gap-1.5 rounded-2xl px-3 py-2.5 {{ $eu ? 'border-2 border-[#008291] bg-[#e3f3f4]' : 'border border-[#dde8ec] bg-white' }}">
                        <div class="flex items-center gap-2.5">
                            @if (isset($medalhas[$l['posicao']]))
                                <span class="flex size-[30px] shrink-0 items-center justify-center rounded-full text-sm font-bold text-white {{ $medalhas[$l['posicao']] }}">{{ $l['posicao'] }}</span>
                            @else
                                <span class="w-[30px] shrink-0 text-center font-bold text-[#4a5f6e]">{{ $l['posicao'] }}º</span>
                            @endif

                            @if ($aba === 'maior_peixe')
                                <x-peixe-foto :url="$l['foto_url']" :nome="$l['peixe']" size="38" />
                            @else
                                <x-pescador-avatar :url="$l['foto_url']" :nome="$l['iniciais_de']" size="38" />
                            @endif

                            <span class="flex min-w-0 flex-1 flex-col">
                                <span class="truncate font-bold">{{ $l['nome'] }}</span>
                                <span class="truncate text-xs text-[#5b6f7c]">
                                    @if ($premio)
                                        <span class="font-semibold text-[#006b78]">{{ $premio }}</span>
                                    @elseif ($aba === 'maior_peixe')
                                        {{ $l['sub'] }}
                                    @elseif ($aba === 'quantidade')
                                        {{ \App\Support\Peso::formatar($l['peso_g']) }} no total
                                    @else
                                        {{ $l['qtd'] }} {{ $l['qtd'] === 1 ? 'peixe' : 'peixes' }}{{ $l['sub'] ? ' · '.$l['sub'] : '' }}
                                    @endif
                                </span>
                            </span>

                            <span class="font-bold tabular-nums text-[#003457]">
                                @if ($aba === 'quantidade')
                                    {{ $l['qtd'] }} {{ $l['qtd'] === 1 ? 'peixe' : 'peixes' }}
                                @else
                                    {{ \App\Support\Peso::formatar($l['peso_g']) }}
                                @endif
                            </span>
                        </div>

                        {{-- Em equipe: quanto cada integrante pegou --}}
                        @if ($aba === 'peso' && count($l['integrantes']) > 0 && ($eu || $t->isEncerrado()))
                            <ul class="flex flex-col gap-0.5 ps-10 text-[13px] text-[#4a5f6e]">
                                @foreach ($l['integrantes'] as $int)
                                    <li class="flex justify-between gap-2"><span class="truncate">{{ $int['nome'] }}</span><span class="tabular-nums">{{ \App\Support\Peso::formatar($int['peso_g']) }}</span></li>
                                @endforeach
                            </ul>
                        @endif
                    </li>
                @empty
                    <li class="rounded-2xl border border-dashed border-[#c9d8de] bg-white p-6 text-center text-sm text-[#5b6f7c]">
                        Nenhum peixe pesado ainda.
                    </li>
                @endforelse
            </ol>

            <p class="pb-2 text-center text-xs text-[#5b6f7c]">
                {{ $t->isEmAndamento() ? 'Atualiza sozinho a cada poucos segundos' : 'Resultado oficial do torneio' }}
            </p>
        </main>
    @endif
</div>
