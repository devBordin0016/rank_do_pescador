<?php

use App\Models\Torneio;
use App\Support\ExportarTorneioExcel;
use App\Support\Peso;
use App\Support\RelatorioTorneio;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * Relatório completo de um torneio para a administração (mesmos dados da planilha do Excel).
 */
new #[Title('Relatório do campeonato')] class extends Component {
    #[Locked]
    public int $torneioId;

    /** Até o fim de qual etapa ('' = tudo) */
    #[Url(as: 'etapa')]
    public string $ateEtapa = '';

    public function mount(Torneio $torneio): void
    {
        $this->autorizar();
        abort_if($torneio->isRascunho(), 404);

        $this->torneioId = $torneio->id;
    }

    private function autorizar(): void
    {
        abort_unless(auth()->user()?->ativo && auth()->user()->isAdmin(), 403);
    }

    #[Computed]
    public function torneio(): Torneio
    {
        return Torneio::findOrFail($this->torneioId);
    }

    /** Etapa escolhida no filtro, só se for uma etapa válida do torneio */
    public function etapaFiltrada(): ?int
    {
        $etapa = (int) $this->ateEtapa;

        return $etapa >= 1 && $etapa <= $this->torneio->qtd_tempos ? $etapa : null;
    }

    #[Computed]
    public function dados(): array
    {
        return RelatorioTorneio::montar($this->torneio, $this->etapaFiltrada());
    }

    /** Baixa a planilha com os mesmos dados da tela (respeitando o filtro de etapa) */
    public function exportarExcel(): BinaryFileResponse
    {
        $this->autorizar();

        return response()
            ->download(ExportarTorneioExcel::gerar($this->torneio, $this->etapaFiltrada()), ExportarTorneioExcel::nomeArquivo($this->torneio))
            ->deleteFileAfterSend();
    }

    public function kg(int $gramas): string
    {
        return Peso::formatar($gramas);
    }
}; ?>

@php
    $t = $this->torneio;
    $d = $this->dados;
    $r = $d['resumo'];
    $secoes = [
        'premiacao' => 'Premiação',
        'peso' => 'Ranking por peso',
        'quantidade' => 'Ranking por quantidade',
        'maior-peixe' => 'Maiores peixes',
        'pescadores' => 'Por pescador',
        'etapas' => 'Etapas',
        'pesagens' => 'Pesagens',
        'desistencias' => 'Desistências',
    ];
    $th = 'py-2.5 pe-4 font-semibold';
    $td = 'py-2.5 pe-4';
@endphp

<div class="flex flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div class="flex flex-col gap-1">
            <flux:link :href="route('relatorios.campeonatos')" wire:navigate class="text-sm">← Campeonatos</flux:link>
            <h1 class="text-[30px] font-bold leading-tight text-[#003457]">{{ $t->nome }}</h1>
            <p class="flex flex-wrap items-center gap-2 text-[15px] text-[#4a5f6e]">
                {{ $t->data->format('d/m/Y') }} · {{ $t->nomeModalidade() }}
                <flux:badge size="sm" :color="$t->status->cor()">{{ $t->status->label() }}</flux:badge>
            </p>
        </div>

        <div class="flex w-full flex-wrap items-end gap-3 sm:w-auto">
            <flux:button variant="primary" icon="arrow-down-tray" wire:click="exportarExcel">Exportar Excel</flux:button>
            <flux:select wire:model.live="ateEtapa" label="Mostrar até" class="sm:w-56">
                <option value="">Todas as etapas</option>
                @for ($n = 1; $n <= $t->qtd_tempos; $n++)
                    <option value="{{ $n }}">Fim da Etapa {{ $n }}</option>
                @endfor
            </flux:select>
        </div>
    </div>

    {{-- Resumo --}}
    <section class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
        @foreach ([
            ['Total pescado', $this->kg($r['total_g'])],
            ['Peixes', $r['qtd_peixes']],
            ['Média por peixe', $this->kg($r['media_g'])],
            ['Inscritos', $r['inscritos'].($r['desistentes'] ? " ({$r['desistentes']} desist.)" : '')],
            [$t->isEquipe() ? 'Equipes' : 'Raias', $t->isEquipe() ? $r['equipes'] : $t->qtd_raias],
            ['Etapas realizadas', $r['etapas_realizadas'].' de '.$t->qtd_tempos],
        ] as [$rotulo, $valor])
            <div class="flex flex-col gap-1 rounded-2xl border border-[#dde8ec] bg-white p-4">
                <span class="text-xs font-semibold uppercase tracking-wide text-[#5b6f7c]">{{ $rotulo }}</span>
                <span class="text-xl font-bold tabular-nums text-[#0f2a3d]">{{ $valor }}</span>
            </div>
        @endforeach
    </section>

    <div class="flex flex-col gap-1 text-sm text-[#5b6f7c]">
        <span>
            Iniciado em {{ $t->iniciado_em?->format('d/m/Y H:i') ?? '—' }}
            · Encerrado em {{ $t->encerrado_em?->format('d/m/Y H:i') ?? 'ainda em andamento' }}
            @if ($r['canceladas'])
                · {{ $r['canceladas'] }} pesagem(ns) cancelada(s)
            @endif
        </span>
        @if ($this->etapaFiltrada())
            <span class="font-semibold text-[#b45309]">Mostrando a situação no fim da Etapa {{ $this->etapaFiltrada() }}.</span>
        @endif
    </div>

    {{-- Atalhos --}}
    <nav class="flex flex-wrap gap-2" aria-label="Seções do relatório">
        @foreach ($secoes as $ancora => $nome)
            <a href="#{{ $ancora }}" class="rounded-full border border-[#dde8ec] bg-white px-3 py-1 text-sm font-medium text-[#006b78] hover:bg-[#e3f3f4]">{{ $nome }}</a>
        @endforeach
    </nav>

    {{-- Premiação --}}
    <section id="premiacao" class="flex scroll-mt-4 flex-col gap-3 rounded-2xl border border-[#dde8ec] bg-white p-6">
        <h2 class="text-[17px] font-bold">Premiação</h2>
        @if (count($d['premiacao']) === 0)
            <p class="text-sm text-[#5b6f7c]">Nenhum prêmio cadastrado neste torneio.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[640px] text-left text-[15px]">
                    <thead><tr class="border-b border-[#dde8ec] text-sm text-[#4a5f6e]">
                        <th class="{{ $th }}">Categoria</th><th class="{{ $th }}">Colocação</th><th class="{{ $th }}">Prêmio</th><th class="{{ $th }}">Vencedor</th><th class="{{ $th }}">Resultado</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($d['premiacao'] as $p)
                            <tr class="border-b border-[#eef3f5] last:border-0">
                                <td class="{{ $td }}">{{ $p['categoria'] }}</td>
                                <td class="{{ $td }}">{{ $p['colocacao'] }}º</td>
                                <td class="{{ $td }}">{{ $p['premio'] }}</td>
                                <td class="{{ $td }} font-semibold">{{ $p['vencedor'] ?? '—' }}</td>
                                <td class="{{ $td }} tabular-nums">{{ $p['detalhe'] ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- Ranking por peso e por quantidade --}}
    @foreach (['peso' => 'Ranking por peso', 'quantidade' => 'Ranking por quantidade'] as $chave => $titulo)
        <section id="{{ $chave }}" class="flex scroll-mt-4 flex-col gap-3 rounded-2xl border border-[#dde8ec] bg-white p-6">
            <h2 class="text-[17px] font-bold">{{ $titulo }}</h2>
            @if (count($d[$chave]) === 0)
                <p class="text-sm text-[#5b6f7c]">Ninguém no ranking.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[640px] text-left text-[15px]">
                        <thead><tr class="border-b border-[#dde8ec] text-sm text-[#4a5f6e]">
                            <th class="{{ $th }}">Pos.</th>
                            <th class="{{ $th }}">{{ $t->isEquipe() ? 'Equipe' : 'Pescador' }}</th>
                            @if ($t->isEquipe())
                                <th class="{{ $th }}">Integrantes</th>
                            @endif
                            <th class="{{ $th }} text-end">Peso total</th>
                            <th class="{{ $th }} text-end">Peixes</th>
                            <th class="{{ $th }} text-end">Maior peixe</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($d[$chave] as $l)
                                <tr class="border-b border-[#eef3f5] last:border-0">
                                    <td class="{{ $td }} font-semibold tabular-nums">{{ $l['posicao'] }}º</td>
                                    <td class="{{ $td }} font-semibold">{{ $l['nome'] }}</td>
                                    @if ($t->isEquipe())
                                        <td class="{{ $td }} text-sm text-[#4a5f6e]">
                                            {{ collect($l['integrantes'])->map(fn ($i) => $i['nome'].' ('.\App\Support\Peso::formatar($i['peso_g']).')')->implode(', ') }}
                                        </td>
                                    @endif
                                    <td class="{{ $td }} whitespace-nowrap text-end tabular-nums">{{ $this->kg($l['peso_g']) }}</td>
                                    <td class="{{ $td }} text-end tabular-nums">{{ $l['qtd'] }}</td>
                                    <td class="{{ $td }} whitespace-nowrap text-end tabular-nums">{{ $l['maior_g'] ? $this->kg($l['maior_g']) : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endforeach

    {{-- Maiores peixes --}}
    <section id="maior-peixe" class="flex scroll-mt-4 flex-col gap-3 rounded-2xl border border-[#dde8ec] bg-white p-6">
        <div class="flex flex-col gap-1">
            <h2 class="text-[17px] font-bold">Maiores peixes</h2>
            @if ($t->maior_peixe_exclui_podio)
                <p class="text-sm text-[#5b6f7c]">Regra: quem está entre os {{ $t->maior_peixe_exclui_podio }} primeiros do peso não leva prêmio de maior peixe.</p>
            @endif
        </div>
        @if (count($d['maior_peixe']) === 0)
            <p class="text-sm text-[#5b6f7c]">Nenhum peixe pesado.</p>
        @else
            @php
                $premiados = collect($d['premiados'])->keyBy('captura_id');
            @endphp
            <div class="overflow-x-auto">
                <table class="w-full min-w-[720px] text-left text-[15px]">
                    <thead><tr class="border-b border-[#dde8ec] text-sm text-[#4a5f6e]">
                        <th class="{{ $th }}">Pos.</th><th class="{{ $th }}">Pescador</th>
                        @if ($t->isEquipe())
                            <th class="{{ $th }}">Equipe</th>
                        @endif
                        <th class="{{ $th }}">Peixe</th><th class="{{ $th }}">Etapa</th><th class="{{ $th }} text-end">Peso</th><th class="{{ $th }}">Prêmio</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($d['maior_peixe'] as $p)
                            @php
                                $premio = $premiados->get((int) substr($p['chave'], 1));
                            @endphp
                            <tr class="border-b border-[#eef3f5] last:border-0">
                                <td class="{{ $td }} font-semibold tabular-nums">{{ $p['posicao'] }}º</td>
                                <td class="{{ $td }} font-semibold">{{ $p['pescador'] }}</td>
                                @if ($t->isEquipe())
                                    <td class="{{ $td }}">{{ $p['equipe'] ?? '—' }}</td>
                                @endif
                                <td class="{{ $td }}">{{ $p['peixe'] ?? '—' }}</td>
                                <td class="{{ $td }}">{{ $p['etapa'] }}</td>
                                <td class="{{ $td }} whitespace-nowrap text-end tabular-nums">{{ $this->kg($p['peso_g']) }}</td>
                                <td class="{{ $td }}">
                                    @if ($premio)
                                        <flux:badge size="sm" color="amber">{{ $premio['colocacao'] }}º prêmio</flux:badge>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- Por pescador --}}
    <section id="pescadores" class="flex scroll-mt-4 flex-col gap-3 rounded-2xl border border-[#dde8ec] bg-white p-6">
        <div class="flex flex-col gap-1">
            <h2 class="text-[17px] font-bold">Por pescador</h2>
            <p class="text-sm text-[#5b6f7c]">Resultado individual de cada inscrito. O peso de quem desistiu não conta.</p>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[720px] text-left text-[15px]">
                <thead><tr class="border-b border-[#dde8ec] text-sm text-[#4a5f6e]">
                    <th class="{{ $th }}">Pescador</th>
                    @if ($t->isEquipe())
                        <th class="{{ $th }}">Equipe</th>
                    @endif
                    <th class="{{ $th }}">Cidade</th><th class="{{ $th }}">Situação</th>
                    <th class="{{ $th }} text-end">Peso</th><th class="{{ $th }} text-end">Peixes</th><th class="{{ $th }} text-end">Maior peixe</th>
                </tr></thead>
                <tbody>
                    @foreach ($d['pescadores'] as $p)
                        <tr class="border-b border-[#eef3f5] last:border-0">
                            <td class="{{ $td }} font-semibold">{{ $p['nome'] }}</td>
                            @if ($t->isEquipe())
                                <td class="{{ $td }}">{{ $p['equipe'] ?? '—' }}</td>
                            @endif
                            <td class="{{ $td }}">{{ $p['cidade'] ?: '—' }}</td>
                            <td class="{{ $td }}">
                                <flux:badge size="sm" :color="$p['situacao'] === 'Ativo' ? 'green' : 'red'">{{ $p['situacao'] }}</flux:badge>
                            </td>
                            <td class="{{ $td }} whitespace-nowrap text-end tabular-nums">{{ $this->kg($p['peso_g']) }}</td>
                            <td class="{{ $td }} text-end tabular-nums">{{ $p['qtd'] }}</td>
                            <td class="{{ $td }} whitespace-nowrap text-end tabular-nums">{{ $p['maior_g'] ? $this->kg($p['maior_g']) : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    {{-- Etapas --}}
    <section id="etapas" class="flex scroll-mt-4 flex-col gap-3 rounded-2xl border border-[#dde8ec] bg-white p-6">
        <h2 class="text-[17px] font-bold">Etapas</h2>
        @if (count($d['etapas']) === 0)
            <p class="text-sm text-[#5b6f7c]">Nenhuma etapa iniciada.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[480px] text-left text-[15px]">
                    <thead><tr class="border-b border-[#dde8ec] text-sm text-[#4a5f6e]">
                        <th class="{{ $th }}">Etapa</th><th class="{{ $th }}">Início</th><th class="{{ $th }}">Término</th><th class="{{ $th }} text-end">Duração</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($d['etapas'] as $e)
                            <tr class="border-b border-[#eef3f5] last:border-0">
                                <td class="{{ $td }} font-semibold">Etapa {{ $e['numero'] }}</td>
                                <td class="{{ $td }} tabular-nums">{{ $e['iniciada_em']->format('H:i') }}</td>
                                <td class="{{ $td }} tabular-nums">{{ $e['termina_em']->format('H:i') }}</td>
                                <td class="{{ $td }} text-end tabular-nums">{{ $e['duracao_min'] }} min</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- Pesagens --}}
    <section id="pesagens" class="flex scroll-mt-4 flex-col gap-3 rounded-2xl border border-[#dde8ec] bg-white p-6">
        <div class="flex flex-col gap-1">
            <h2 class="text-[17px] font-bold">Pesagens</h2>
            <p class="text-sm text-[#5b6f7c]">Todos os peixes pesados, em ordem de horário, inclusive os cancelados.</p>
        </div>
        @if (count($d['pesagens']) === 0)
            <p class="text-sm text-[#5b6f7c]">Nenhuma pesagem.</p>
        @else
            <div class="max-h-[600px] overflow-auto">
                <table class="w-full min-w-[860px] text-left text-[15px]">
                    <thead class="sticky top-0 bg-white"><tr class="border-b border-[#dde8ec] text-sm text-[#4a5f6e]">
                        <th class="{{ $th }}">Hora</th><th class="{{ $th }}">Etapa</th><th class="{{ $th }}">Raia</th><th class="{{ $th }}">Pescador</th>
                        @if ($t->isEquipe())
                            <th class="{{ $th }}">Equipe</th>
                        @endif
                        <th class="{{ $th }}">Peixe</th><th class="{{ $th }} text-end">Peso</th><th class="{{ $th }}">Situação</th><th class="{{ $th }}">Registrado por</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($d['pesagens'] as $p)
                            <tr @class(['border-b border-[#eef3f5] last:border-0', 'text-[#9aa9b3] line-through' => $p['cancelada']])>
                                <td class="{{ $td }} tabular-nums">{{ $p['hora']->format('H:i') }}</td>
                                <td class="{{ $td }}">{{ $p['etapa'] }}</td>
                                <td class="{{ $td }}">{{ $p['raia'] ?? '—' }}</td>
                                <td class="{{ $td }} font-semibold">{{ $p['pescador'] }}</td>
                                @if ($t->isEquipe())
                                    <td class="{{ $td }}">{{ $p['equipe'] ?? '—' }}</td>
                                @endif
                                <td class="{{ $td }}">{{ $p['peixe'] ?? '—' }}</td>
                                <td class="{{ $td }} whitespace-nowrap text-end tabular-nums">{{ $this->kg($p['peso_g']) }}</td>
                                <td class="{{ $td }} no-underline">{{ $p['cancelada'] ? 'Cancelada'.($p['motivo'] ? ': '.$p['motivo'] : '') : 'Válida' }}</td>
                                <td class="{{ $td }}">{{ $p['registrado_por'] ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- Desistências --}}
    <section id="desistencias" class="flex scroll-mt-4 flex-col gap-3 rounded-2xl border border-[#dde8ec] bg-white p-6">
        <h2 class="text-[17px] font-bold">Desistências</h2>
        @if (count($d['ocorrencias']) === 0)
            <p class="text-sm text-[#5b6f7c]">Nenhuma desistência registrada.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[520px] text-left text-[15px]">
                    <thead><tr class="border-b border-[#dde8ec] text-sm text-[#4a5f6e]">
                        <th class="{{ $th }}">Quando</th><th class="{{ $th }}">Pescador</th><th class="{{ $th }}">O que aconteceu</th><th class="{{ $th }}">Marcado por</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($d['ocorrencias'] as $o)
                            <tr class="border-b border-[#eef3f5] last:border-0">
                                <td class="{{ $td }} tabular-nums">{{ $o['quando']->format('d/m H:i') }}</td>
                                <td class="{{ $td }} font-semibold">{{ $o['pescador'] }}</td>
                                <td class="{{ $td }}">{{ $o['acao'] }}</td>
                                <td class="{{ $td }}">{{ $o['por'] ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>
