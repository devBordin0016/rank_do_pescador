<?php

use App\Enums\StatusTorneio;
use App\Models\Torneio;
use App\Support\ExportarTorneioExcel;
use App\Support\Peso;
use App\Support\Ranking;
use Flux\Flux;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/*
 * Relatório dos campeonatos: consulta os torneios já iniciados por data,
 * para abrir os dados completos de cada um (e exportar).
 */
new #[Title('Campeonatos')] class extends Component {
    use WithPagination;

    #[Url(as: 'de')]
    public string $dataDe = '';

    #[Url(as: 'ate')]
    public string $dataAte = '';

    #[Url(as: 'status')]
    public string $filtroStatus = '';

    #[Url(as: 'busca')]
    public string $busca = '';

    public function mount(): void
    {
        $this->autorizar();
    }

    private function autorizar(): void
    {
        abort_unless(auth()->user()?->ativo && auth()->user()->isAdmin(), 403);
    }

    public function updated(string $campo): void
    {
        if (in_array($campo, ['dataDe', 'dataAte', 'filtroStatus', 'busca'], true)) {
            $this->resetPage();
        }
    }

    /**
     * Torneios marcados para exportar (ids). Continuam marcados ao trocar de página ou filtro.
     *
     * @var array<int, string>
     */
    public array $selecionados = [];

    /** Marca ou desmarca todos os torneios da página atual */
    public function alternarPagina(): void
    {
        $daPagina = $this->torneios->pluck('id')->map(fn ($id) => (string) $id)->all();

        $this->selecionados = array_diff($daPagina, $this->selecionados) === []
            ? array_values(array_diff($this->selecionados, $daPagina))
            : array_values(array_unique([...$this->selecionados, ...$daPagina]));
    }

    public function limparSelecao(): void
    {
        $this->selecionados = [];
    }

    /** Um torneio: baixa o Excel. Vários: baixa um .zip com um Excel de cada. */
    public function exportarSelecionados(): ?BinaryFileResponse
    {
        $this->autorizar();

        $torneios = Torneio::whereIn('id', array_map('intval', $this->selecionados))
            ->where('status', '!=', StatusTorneio::Rascunho)
            ->orderBy('data')
            ->get();

        if ($torneios->isEmpty()) {
            Flux::toast(variant: 'danger', text: 'Marque pelo menos um torneio para exportar.');

            return null;
        }

        if ($torneios->count() === 1) {
            $torneio = $torneios->first();

            return response()
                ->download(ExportarTorneioExcel::gerar($torneio), ExportarTorneioExcel::nomeArquivo($torneio))
                ->deleteFileAfterSend();
        }

        return response()
            ->download(ExportarTorneioExcel::gerarZip($torneios), 'Campeonatos '.now()->format('Y-m-d').'.zip')
            ->deleteFileAfterSend();
    }

    public function limparFiltros(): void
    {
        $this->reset('dataDe', 'dataAte', 'filtroStatus', 'busca');
        $this->resetPage();
    }

    /** Só torneios iniciados (rascunho ainda não tem dados para relatório) */
    #[Computed]
    public function torneios()
    {
        $statusValidos = [StatusTorneio::EmAndamento->value, StatusTorneio::Encerrado->value];

        return Torneio::query()
            ->withCount('inscricoes')
            ->where('status', '!=', StatusTorneio::Rascunho)
            ->when($this->dataDe !== '', fn ($q) => $q->whereDate('data', '>=', $this->dataDe))
            ->when($this->dataAte !== '', fn ($q) => $q->whereDate('data', '<=', $this->dataAte))
            ->when(in_array($this->filtroStatus, $statusValidos, true), fn ($q) => $q->where('status', $this->filtroStatus))
            ->when(trim($this->busca) !== '', fn ($q) => $q->where('nome', 'like', '%'.trim($this->busca).'%'))
            ->orderByDesc('data')
            ->orderByDesc('id')
            ->paginate(15);
    }

    /**
     * Números rápidos da linha da tabela.
     *
     * @return array{peso_g:int, qtd:int, campeao:?string, campeao_g:int}
     */
    public function numeros(Torneio $torneio): array
    {
        $ranking = Ranking::obter($torneio);
        $lider = $ranking['peso'][0] ?? null;

        return [
            'peso_g' => array_sum(array_column($ranking['peso'], 'peso_g')),
            'qtd' => array_sum(array_column($ranking['peso'], 'qtd')),
            'campeao' => $lider && $lider['peso_g'] > 0 ? $lider['nome'] : null,
            'campeao_g' => $lider['peso_g'] ?? 0,
        ];
    }

    public function kg(int $gramas): string
    {
        return Peso::formatar($gramas);
    }
}; ?>

<div class="flex flex-col gap-7">
    <div class="flex flex-col gap-1">
        <h1 class="text-[30px] font-bold leading-tight text-[#003457]">Campeonatos</h1>
        <p class="text-[15px] text-[#4a5f6e]">Consulte os torneios realizados e abra todos os dados de cada um</p>
    </div>

    <section class="grid gap-4 rounded-2xl border border-[#dde8ec] bg-white p-5 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_1fr_2fr_auto] lg:items-end">
        <flux:input type="date" wire:model.live="dataDe" label="Data de" />
        <flux:input type="date" wire:model.live="dataAte" label="Até" />
        <flux:select wire:model.live="filtroStatus" label="Situação">
            <option value="">Todos</option>
            <option value="{{ \App\Enums\StatusTorneio::EmAndamento->value }}">Em andamento</option>
            <option value="{{ \App\Enums\StatusTorneio::Encerrado->value }}">Encerrado</option>
        </flux:select>
        <flux:input wire:model.live.debounce.400ms="busca" label="Nome do torneio" placeholder="Buscar pelo nome" icon="magnifying-glass" />
        <flux:button variant="ghost" icon="x-mark" wire:click="limparFiltros">Limpar</flux:button>
    </section>

    <section class="flex flex-col gap-4 rounded-2xl border border-[#dde8ec] bg-white p-6">
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-[#f4f8f9] px-4 py-3">
            <span class="text-sm text-[#4a5f6e]">
                @if (count($selecionados) > 0)
                    <strong class="text-[#0f2a3d]">{{ count($selecionados) }}</strong> {{ count($selecionados) === 1 ? 'torneio marcado' : 'torneios marcados' }}
                    · <button type="button" class="font-medium text-[#006b78] underline" wire:click="limparSelecao">desmarcar</button>
                @else
                    Marque os torneios para exportar. Um torneio baixa o Excel; vários baixam um .zip com um Excel de cada.
                @endif
            </span>
            <flux:button variant="primary" icon="arrow-down-tray" wire:click="exportarSelecionados" :disabled="count($selecionados) === 0">
                {{ count($selecionados) > 1 ? 'Exportar marcados (.zip)' : 'Exportar Excel' }}
            </flux:button>
        </div>

        <div class="flex flex-col gap-1">
            <h2 class="text-[17px] font-bold">Torneios encontrados</h2>
            <p class="text-sm text-[#5b6f7c]">
                @if ($this->torneios->total() > 0)
                    Mostrando {{ $this->torneios->firstItem() }} a {{ $this->torneios->lastItem() }} de {{ $this->torneios->total() }} torneios
                @else
                    Nenhum torneio iniciado com esses filtros.
                @endif
            </p>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full min-w-[900px] text-left text-[15px]">
                <thead>
                    <tr class="border-b border-[#dde8ec] text-sm text-[#4a5f6e]">
                        <th class="w-10 py-3 pe-2">
                            <input type="checkbox" class="size-4 accent-[#008291]" aria-label="Marcar todos desta página"
                                wire:click="alternarPagina"
                                @checked($this->torneios->count() > 0 && $this->torneios->every(fn ($t) => in_array((string) $t->id, $selecionados, true)))>
                        </th>
                        <th class="py-3 pe-4 font-semibold">Torneio</th>
                        <th class="py-3 pe-4 font-semibold">Data</th>
                        <th class="py-3 pe-4 font-semibold">Modalidade</th>
                        <th class="py-3 pe-4 font-semibold">Situação</th>
                        <th class="py-3 pe-4 text-end font-semibold">Inscritos</th>
                        <th class="py-3 pe-4 text-end font-semibold">Peixes</th>
                        <th class="py-3 pe-4 text-end font-semibold">Total pescado</th>
                        <th class="py-3 pe-4 font-semibold">1º no peso</th>
                        <th class="py-3 text-end font-semibold">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($this->torneios as $t)
                        @php
                            $n = $this->numeros($t);
                        @endphp
                        <tr wire:key="campeonato-{{ $t->id }}" class="border-b border-[#eef3f5] last:border-0">
                            <td class="py-3 pe-2">
                                <input type="checkbox" class="size-4 accent-[#008291]" value="{{ $t->id }}" wire:model.live="selecionados"
                                    aria-label="Marcar {{ $t->nome }}">
                            </td>
                            <td class="py-3 pe-4 font-semibold text-[#0f2a3d]">{{ $t->nome }}</td>
                            <td class="whitespace-nowrap py-3 pe-4">{{ $t->data->format('d/m/Y') }}</td>
                            <td class="py-3 pe-4">{{ $t->nomeModalidade() }}</td>
                            <td class="py-3 pe-4">
                                <flux:badge size="sm" :color="$t->status->cor()">{{ $t->status->label() }}</flux:badge>
                            </td>
                            <td class="py-3 pe-4 text-end tabular-nums">{{ $t->inscricoes_count }}</td>
                            <td class="py-3 pe-4 text-end tabular-nums">{{ $n['qtd'] }}</td>
                            <td class="whitespace-nowrap py-3 pe-4 text-end tabular-nums">{{ $this->kg($n['peso_g']) }}</td>
                            <td class="py-3 pe-4">
                                @if ($n['campeao'])
                                    <span class="font-semibold">{{ $n['campeao'] }}</span>
                                    <span class="whitespace-nowrap text-sm text-[#5b6f7c]">· {{ $this->kg($n['campeao_g']) }}</span>
                                @else
                                    <span class="text-sm text-[#5b6f7c]">—</span>
                                @endif
                            </td>
                            <td class="py-3 text-end">
                                <flux:button size="sm" variant="ghost" icon="document-magnifying-glass"
                                    :href="route('relatorios.campeonato', $t)" wire:navigate>
                                    Abrir
                                </flux:button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{ $this->torneios->links() }}
    </section>
</div>
