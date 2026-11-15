<x-layouts::app.sidebar :title="$title ?? null">
    <flux:main class="p-0!">
        {{-- Barra do topo com o nome da tela (no computador) --}}
        <div class="hidden h-16 items-center border-b border-[#dde8ec] bg-white px-8 lg:flex">
            <span class="text-[15px] text-[#23394a]">{{ $title ?? '' }}</span>
        </div>

        <div class="mx-auto w-full max-w-[1240px] px-4 py-6 sm:px-8 sm:py-8">
            {{ $slot }}
        </div>
    </flux:main>
</x-layouts::app.sidebar>
