<?php

use App\Enums\StatusTorneio;
use App\Models\Torneio;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Torneios')] class extends Component {
    use WithPagination;

    #[Url(as: 'status')]
    public string $filtroStatus = '';

    public function mount(): void
    {
        $this->autorizar();
    }

    private function autorizar(): void
    {
        abort_unless(auth()->user()?->ativo && auth()->user()->isAdmin(), 403);
    }

    public function updatedFiltroStatus(): void { $this->resetPage(); }

    #[Computed]
    public function torneios()
    {
        return Torneio::query()
            ->withCount('inscricoes')
            ->when($this->filtroStatus !== '', fn ($q) => $q->where('status', $this->filtroStatus))
            ->orderByRaw("case status when 'em_andamento' then 0 when 'rascunho' then 1 else 2 end")
            ->orderByDesc('data')
            ->paginate(15);
    }

    public function encerrar(int $id): void
    {
        $this->autorizar();

        $torneio = Torneio::findOrFail($id);

        if ($torneio->status !== StatusTorneio::EmAndamento) {
            Flux::toast(variant: 'danger', text: 'Só torneios em andamento podem ser encerrados.');
            return;
        }

        $torneio->update([
            'status' => StatusTorneio::Encerrado,
            'encerrado_em' => now(),
        ]);

        Flux::toast(variant: 'success', text: "Torneio \"{$torneio->nome}\" encerrado.");
    }

    /** Tira do ar o link público do ranking (depois da premiação) */
    public function desativarLink(int $id): void
    {
        $this->autorizar();

        $torneio = Torneio::findOrFail($id);
        $torneio->desativarLinkPublico();

        Flux::toast(variant: 'success', text: "Link público de \"{$torneio->nome}\" desativado. Quem abrir o link verá que ele foi encerrado.");
    }

    /** Link novo (torneio iniciado antes de existir o link, ou link desativado por engano) */
    public function gerarLink(int $id): void
    {
        $this->autorizar();

        $torneio = Torneio::findOrFail($id);

        if ($torneio->isRascunho()) {
            Flux::toast(variant: 'danger', text: 'O link público nasce quando o torneio é iniciado.');
            return;
        }

        $torneio->update(['link_publico_token' => Torneio::novoCodigoLinkPublico()]);

        Flux::toast(variant: 'success', text: "Link público de \"{$torneio->nome}\" gerado. Use \"Copiar link\" para mandar.");
    }

    /** Aberto pelo próprio notebook: o link copiado não funcionaria no celular de ninguém */
    public function acessandoPeloNotebook(): bool
    {
        return in_array(request()->getHost(), ['localhost', '127.0.0.1', '::1'], true);
    }

    public function excluir(int $id): void
    {
        $this->autorizar();

        $torneio = Torneio::findOrFail($id);

        if (! $torneio->isRascunho()) {
            Flux::toast(variant: 'danger', text: 'Só é possível excluir torneios em rascunho.');
            return;
        }

        $nome = $torneio->nome;
        $torneio->delete(); // apaga junto inscrições, equipes, raias e prêmios

        Flux::toast(variant: 'success', text: "Rascunho \"{$nome}\" excluído.");
    }
}; ?>

<div class="flex flex-col gap-7">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div class="flex flex-col gap-1">
            <h1 class="text-[30px] font-bold leading-tight text-[#003457]">Torneios</h1>
            <p class="text-[15px] text-[#4a5f6e]">Crie, configure e acompanhe os torneios do pesqueiro</p>
        </div>

        <flux:button variant="primary" icon="plus" :href="route('torneios.novo')" wire:navigate>Novo torneio</flux:button>
    </div>

    @if (session('torneio_aviso'))
        <p class="flex items-start gap-2 rounded-xl border border-[#f3d9a4] bg-[#fff7e6] px-4 py-3 text-sm text-[#7a4b00]">
            <flux:icon.exclamation-triangle class="size-5 shrink-0" />
            {{ session('torneio_aviso') }}
        </p>
    @endif

    @if (session('torneio_encerrado'))
        <p class="flex items-start gap-2 rounded-xl border border-[#f3d9a4] bg-[#fff7e6] px-4 py-3 text-sm text-[#7a4b00]">
            <flux:icon.flag class="size-5 shrink-0" />
            Torneio "{{ session('torneio_encerrado') }}" encerrado. A pesagem foi fechada e o resultado ficou final.
        </p>
    @endif

    @if (session('torneio_iniciado'))
        <p class="flex items-start gap-2 rounded-xl border border-[#b7e0c5] bg-[#effaf3] px-4 py-3 text-sm text-[#14532d]">
            <flux:icon.check-circle class="size-5 shrink-0" />
            Torneio "{{ session('torneio_iniciado') }}" iniciado! Quando a pesca começar, clique em "Iniciar Etapa 1" na tela de Pesagem. O link público do ranking já está pronto: use "Copiar link" para mandar ao pessoal.
        </p>
    @endif

    @if ($this->acessandoPeloNotebook() && $this->torneios->contains(fn ($t) => $t->temLinkPublico()))
        <p class="flex items-start gap-2 rounded-xl border border-[#cfe6ea] bg-[#eef8f9] px-4 py-3 text-sm text-[#0f4c57]">
            <flux:icon.information-circle class="size-5 shrink-0" />
            Você está usando o sistema pelo endereço do notebook (localhost). O link público copiado aqui só abre neste computador. Para mandar no WhatsApp, entre no sistema pelo endereço do túnel (https://...trycloudflare.com) e copie o link de lá.
        </p>
    @endif

    <section class="grid gap-4 rounded-2xl border border-[#dde8ec] bg-white p-5 sm:grid-cols-[1fr_3fr]">
        <flux:select wire:model.live="filtroStatus" label="Situação">
            <option value="">Todos</option>
            @foreach (\App\Enums\StatusTorneio::cases() as $s)
                <option value="{{ $s->value }}">{{ $s->label() }}</option>
            @endforeach
        </flux:select>
    </section>

    <section class="flex flex-col gap-4 rounded-2xl border border-[#dde8ec] bg-white p-6">
        <div class="flex flex-col gap-1">
            <h2 class="text-[17px] font-bold">Torneios cadastrados</h2>
            <p class="text-sm text-[#5b6f7c]">
                @if ($this->torneios->total() > 0)
                    Mostrando {{ $this->torneios->firstItem() }} a {{ $this->torneios->lastItem() }} de {{ $this->torneios->total() }} torneios
                @else
                    Nenhum torneio ainda. Clique em "Novo torneio" para começar.
                @endif
            </p>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full min-w-[820px] text-left text-[15px]">
                <thead>
                    <tr class="border-b border-[#dde8ec] text-sm text-[#4a5f6e]">
                        <th class="py-3 pe-4 font-semibold">Torneio</th>
                        <th class="py-3 pe-4 font-semibold">Data</th>
                        <th class="py-3 pe-4 font-semibold">Modalidade</th>
                        <th class="py-3 pe-4 font-semibold">Pescadores</th>
                        <th class="py-3 pe-4 font-semibold">Situação</th>
                        <th class="py-3 text-end font-semibold">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($this->torneios as $t)
                        <tr wire:key="torneio-{{ $t->id }}" class="border-b border-[#eef3f5] last:border-0">
                            <td class="py-3 pe-4 font-semibold text-[#0f2a3d]">{{ $t->nome }}</td>
                            <td class="whitespace-nowrap py-3 pe-4">{{ $t->data->format('d/m/Y') }}</td>
                            <td class="py-3 pe-4">{{ $t->nomeModalidade() }}</td>
                            <td class="py-3 pe-4">{{ $t->inscricoes_count }} / {{ $t->vagas() }} · {{ $t->qtd_raias }} raias</td>
                            <td class="py-3 pe-4">
                                <flux:badge size="sm" :color="$t->status->cor()">{{ $t->status->label() }}</flux:badge>
                            </td>
                            <td class="py-3">
                                <span class="flex flex-wrap justify-end gap-1">
                                    @if ($t->temLinkPublico())
                                        <span x-data="{ link: @js(route('ao-vivo', $t->link_publico_token)) }" class="contents">
                                            <flux:button size="sm" variant="ghost" icon="clipboard-document"
                                                x-on:click="navigator.clipboard.writeText(link).then(() => $flux.toast({ variant: 'success', text: 'Link público copiado. Agora é só colar no WhatsApp.' })).catch(() => $flux.toast({ variant: 'danger', text: 'Não deu para copiar. Use o botão Abrir e copie o endereço da página.' }))">
                                                Copiar link
                                            </flux:button>
                                            <flux:button size="sm" variant="ghost" icon="arrow-top-right-on-square"
                                                :href="route('ao-vivo', $t->link_publico_token)" target="_blank">
                                                Abrir
                                            </flux:button>
                                        </span>
                                        <flux:button size="sm" variant="ghost" icon="link-slash" class="text-red-600!"
                                            wire:click="desativarLink({{ $t->id }})"
                                            wire:confirm="Desativar o link público de {{ $t->nome }}? Quem abrir o link não verá mais o ranking. Os dados continuam salvos no sistema.">
                                            Desativar link
                                        </flux:button>
                                    @endif

                                    @if ($t->isRascunho())
                                        <flux:button size="sm" variant="ghost" icon="pencil-square"
                                            :href="route('torneios.configurar', [$t, 'dados'])" wire:navigate>
                                            Continuar
                                        </flux:button>
                                        <flux:button size="sm" variant="ghost" icon="trash" class="text-red-600!"
                                            wire:click="excluir({{ $t->id }})"
                                            wire:confirm="Excluir o rascunho {{ $t->nome }}? Inscrições, equipes e raias dele também serão apagadas."
                                            aria-label="Excluir {{ $t->nome }}" />
                                    @elseif ($t->status === \App\Enums\StatusTorneio::EmAndamento)
                                        <flux:button size="sm" variant="ghost" icon="stop-circle" class="text-red-600!"
                                            wire:click="encerrar({{ $t->id }})"
                                            wire:confirm="Encerrar o torneio {{ $t->nome }}? A pesagem para e o resultado fica final.">
                                            Encerrar
                                        </flux:button>
                                    @endif

                                    @if (! $t->isRascunho() && ! $t->temLinkPublico())
                                        <flux:button size="sm" variant="ghost" icon="link"
                                            wire:click="gerarLink({{ $t->id }})"
                                            wire:confirm="Gerar um link público novo para {{ $t->nome }}? Links antigos continuam desativados.">
                                            Gerar link
                                        </flux:button>
                                    @endif
                                </span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{ $this->torneios->links() }}
    </section>
</div>
