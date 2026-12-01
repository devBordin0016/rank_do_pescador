{{-- Menu lateral de "Minha conta" + cartão com o conteúdo da aba --}}
<div class="flex items-start gap-6 max-md:flex-col">
    <nav aria-label="Minha conta" class="flex w-full flex-col gap-1 rounded-2xl border border-[#dde8ec] bg-white p-3 md:w-[220px]">
        <flux:navlist>
            <flux:navlist.item :href="route('profile.edit')" icon="user" :current="request()->routeIs('profile.edit')" wire:navigate>Meu perfil</flux:navlist.item>
            <flux:navlist.item :href="route('security.edit')" icon="key" :current="request()->routeIs('security.edit')" wire:navigate>Senha</flux:navlist.item>
        </flux:navlist>
    </nav>

    <section class="flex w-full max-w-2xl flex-1 flex-col gap-5 rounded-2xl border border-[#dde8ec] bg-white p-6">
        <div class="flex flex-col gap-1">
            <h2 class="text-lg font-bold text-[#0f2a3d]">{{ $heading ?? '' }}</h2>
            <p class="text-sm text-[#5b6f7c]">{{ $subheading ?? '' }}</p>
        </div>

        {{ $slot }}
    </section>
</div>
