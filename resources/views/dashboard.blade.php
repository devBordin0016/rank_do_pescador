<x-layouts::app title="Painel">
    <div class="flex flex-col gap-7">
        {{-- Título + ação principal --}}
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h1 class="text-[30px] font-bold leading-tight text-[#003457]">Painel</h1>
                <p class="text-[15px] text-[#4a5f6e]">Visão geral do Pesqueiro do Arnaldão</p>
            </div>

            @if (auth()->user()->isAdmin())
                <flux:button variant="primary" icon="plus" :href="route('torneios.index')" wire:navigate>
                    Novo torneio
                </flux:button>
            @endif
        </div>

        {{-- Cards (valores fixos até existirem as tabelas de torneio/pesagem) --}}
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <div class="flex flex-col gap-3.5 rounded-2xl border border-[#dde8ec] bg-white p-5">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[15px] font-semibold">Torneio em andamento</span>
                    <flux:icon.trophy class="size-5 text-[#006b78]" />
                </div>
                <span class="text-[26px] font-bold text-[#003457]">Nenhum</span>
                <span class="text-[13px] text-[#5b6f7c]">Crie um torneio para começar</span>
            </div>

            <div class="flex flex-col gap-3.5 rounded-2xl border border-[#dde8ec] bg-white p-5">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[15px] font-semibold">Pescadores</span>
                    <flux:icon.user class="size-5 text-[#006b78]" />
                </div>
                <span class="text-[26px] font-bold text-[#003457]">0</span>
                <span class="text-[13px] text-[#5b6f7c]">Cadastrados no sistema</span>
            </div>

            <div class="flex flex-col gap-3.5 rounded-2xl border border-[#dde8ec] bg-white p-5">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[15px] font-semibold">Peixes pesados</span>
                    <flux:icon.fish class="size-5 text-[#006b78]" />
                </div>
                <span class="text-[26px] font-bold text-[#003457]">0</span>
                <span class="text-[13px] text-[#5b6f7c]">No torneio atual</span>
            </div>

            <div class="flex flex-col gap-3.5 rounded-2xl border border-[#dde8ec] bg-white p-5">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[15px] font-semibold">Peso total</span>
                    <flux:icon.scale class="size-5 text-[#006b78]" />
                </div>
                <span class="text-[26px] font-bold text-[#003457]">0,000 kg</span>
                <span class="text-[13px] text-[#5b6f7c]">No torneio atual</span>
            </div>
        </div>

        {{-- Quadros --}}
        <div class="grid gap-4 lg:grid-cols-2">
            <section class="flex flex-col gap-4 rounded-2xl border border-[#dde8ec] bg-white p-6">
                <div class="flex flex-col gap-1">
                    <h2 class="text-[17px] font-bold">Top 3 do torneio</h2>
                    <p class="text-sm text-[#5b6f7c]">Classificação por peso total</p>
                </div>
                <div class="flex min-h-[180px] flex-col items-center justify-center gap-2.5 rounded-xl border border-dashed border-[#c9d8de] p-6 text-center">
                    <flux:icon.trophy class="size-8 text-[#8aa3b0]" />
                    <span class="text-[15px] font-semibold text-[#23394a]">Nenhum torneio em andamento</span>
                    <span class="text-sm text-[#5b6f7c]">O ranking aparece aqui assim que a primeira pesagem for registrada.</span>
                </div>
            </section>

            <section class="flex flex-col gap-4 rounded-2xl border border-[#dde8ec] bg-white p-6">
                <div class="flex flex-col gap-1">
                    <h2 class="text-[17px] font-bold">Últimas pesagens</h2>
                    <p class="text-sm text-[#5b6f7c]">Registros mais recentes</p>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full border-collapse text-sm">
                        <thead>
                            <tr class="border-b border-[#dde8ec] text-[#23394a]">
                                <th class="px-2 py-2.5 text-left font-semibold">Pescador</th>
                                <th class="px-2 py-2.5 text-left font-semibold">Raia</th>
                                <th class="px-2 py-2.5 text-right font-semibold">Peso</th>
                                <th class="px-2 py-2.5 text-right font-semibold">Hora</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td colspan="4" class="px-2 py-10 text-center text-[#5b6f7c]">Nenhuma pesagem registrada</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</x-layouts::app>
