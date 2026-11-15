{{-- Página genérica para as telas que ainda não foram feitas --}}
<x-layouts::app :title="$titulo">
    <div class="flex flex-col gap-6">
        <div class="flex flex-col gap-1">
            <h1 class="text-[30px] font-bold leading-tight text-[#003457]">{{ $titulo }}</h1>
            <p class="text-[15px] text-[#4a5f6e]">Esta tela ainda está em construção.</p>
        </div>

        <div class="flex min-h-[280px] flex-col items-center justify-center gap-3 rounded-2xl border border-dashed border-[#c9d8de] bg-white p-8 text-center">
            <flux:icon.wrench-screwdriver class="size-10 text-[#8aa3b0]" />
            <p class="text-base font-semibold text-[#23394a]">Em breve</p>
            <p class="max-w-md text-sm text-[#5b6f7c]">
                A tela de {{ mb_strtolower($titulo) }} será liberada nas próximas etapas do sistema.
            </p>
        </div>
    </div>
</x-layouts::app>
