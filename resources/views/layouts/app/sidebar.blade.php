<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-[#f4f8f9] text-[#0f2a3d] antialiased">
        @php($usuario = auth()->user())

        <flux:sidebar sticky collapsible class="border-e border-[#dde8ec] bg-white">
            <flux:sidebar.header>
                <flux:sidebar.brand :href="route('dashboard')" name="Pesqueiro do Arnaldão" wire:navigate>
                    <x-slot name="logo">
                        <img src="{{ asset('images/logo-arnaldao.png') }}" alt="" class="size-8 rounded-full" />
                    </x-slot>
                </flux:sidebar.brand>
                <flux:sidebar.collapse />
            </flux:sidebar.header>

            <flux:sidebar.nav>
                {{-- Visão geral: todos os perfis --}}
                <flux:sidebar.group heading="Visão geral" class="grid">
                    <flux:sidebar.item icon="layout-grid" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                        Painel
                    </flux:sidebar.item>
                </flux:sidebar.group>

                {{-- Cadastros: somente administrador --}}
                @if ($usuario->isAdmin())
                    <flux:sidebar.group heading="Cadastros" class="grid">
                        <flux:sidebar.item icon="user" :href="route('pescadores.index')" :current="request()->routeIs('pescadores.*')" wire:navigate>
                            Pescadores
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="fish" :href="route('peixes.index')" :current="request()->routeIs('peixes.*')" wire:navigate>
                            Peixes
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="shield-check" :href="route('usuarios.index')" :current="request()->routeIs('usuarios.*')" wire:navigate>
                            Usuários
                        </flux:sidebar.item>
                    </flux:sidebar.group>
                @endif

                {{-- Torneio: Torneios só admin; Pesagem e TV para todos --}}
                <flux:sidebar.group heading="Torneio" class="grid">
                    @if ($usuario->isAdmin())
                        <flux:sidebar.item icon="trophy" :href="route('torneios.index')" :current="request()->routeIs('torneios.*')" wire:navigate>
                            Torneios
                        </flux:sidebar.item>
                    @endif
                    <flux:sidebar.item icon="scale" :href="route('pesagem.index')" :current="request()->routeIs('pesagem.*')" wire:navigate>
                        Pesagem
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="tv" :href="route('tv.index')" :current="request()->routeIs('tv.*')" wire:navigate>
                        Tela da TV
                    </flux:sidebar.item>
                </flux:sidebar.group>

                {{-- Relatórios: somente administrador --}}
                @if ($usuario->isAdmin())
                    <flux:sidebar.group heading="Relatórios" class="grid">
                        <flux:sidebar.item icon="chart-bar" :href="route('relatorios.ranking')" :current="request()->routeIs('relatorios.ranking')" wire:navigate>
                            Ranking
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="calendar-days" :href="route('relatorios.capturas')" :current="request()->routeIs('relatorios.capturas')" wire:navigate>
                            Capturas por período
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="archive-box" :href="route('relatorios.campeonatos')" :current="request()->routeIs('relatorios.campeonatos')" wire:navigate>
                            Campeonatos
                        </flux:sidebar.item>
                    </flux:sidebar.group>
                @endif
            </flux:sidebar.nav>

            <flux:spacer />

            <x-desktop-user-menu class="hidden lg:block" />
        </flux:sidebar>

        {{-- Topo no celular: botão do menu + usuário --}}
        <flux:header class="border-b border-[#dde8ec] bg-white lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <flux:spacer />

            <flux:dropdown position="top" align="end">
                <flux:profile :initials="$usuario->initials()" icon-trailing="chevron-down" />

                <flux:menu>
                    <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                        <flux:avatar :name="$usuario->name" :initials="$usuario->initials()" />
                        <div class="grid flex-1 text-start text-sm leading-tight">
                            <flux:heading class="truncate">{{ $usuario->name }}</flux:heading>
                            <flux:text class="truncate">{{ $usuario->perfil->label() }}</flux:text>
                        </div>
                    </div>

                    <flux:menu.separator />

                    <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                        Meu perfil
                    </flux:menu.item>

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item as="button" type="submit" icon="arrow-right-start-on-rectangle" class="w-full cursor-pointer" data-test="logout-button">
                            Sair
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </flux:header>

        {{ $slot }}

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
