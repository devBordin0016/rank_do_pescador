<x-layouts::auth title="Entrar">
    <div class="flex flex-col items-center gap-1.5 text-center">
        <p class="text-[13px] font-semibold uppercase tracking-[0.12em] text-[#006b78]">Torneio de Pesca</p>
        <h1 class="text-[28px] font-bold leading-tight text-[#003457]">Entrar na sua conta</h1>
        <p class="text-[15px] text-[#4a5f6e]">Digite seu e-mail ou celular e a senha para entrar</p>
    </div>

    <!-- Mensagens de status (ex.: senha redefinida) -->
    <x-auth-session-status class="text-center" :status="session('status')" />

    <form
        method="POST"
        action="{{ route('login.store') }}"
        class="flex w-full flex-col gap-5 rounded-2xl border border-[#dde8ec] bg-white p-8 shadow-sm"
    >
        @csrf

        <!-- E-mail ou celular (o campo continua se chamando "email" para o Laravel) -->
        <flux:input
            name="email"
            label="E-mail ou celular"
            :value="old('email')"
            type="text"
            required
            autofocus
            autocomplete="username"
            autocapitalize="none"
            placeholder="seu@email.com ou (11) 90000-0000"
        />

        <!-- Senha -->
        <div class="relative">
            <flux:input
                name="password"
                label="Senha"
                type="password"
                required
                autocomplete="current-password"
                placeholder="••••••••"
                viewable
            />

            @if (Route::has('password.request'))
                <flux:link class="absolute top-0 end-0 text-sm" :href="route('password.request')" wire:navigate>
                    Esqueceu a senha?
                </flux:link>
            @endif
        </div>

        <!-- Lembrar-me -->
        <flux:checkbox name="remember" label="Lembrar-me" :checked="old('remember')" />

        <flux:button variant="primary" type="submit" class="w-full" data-test="login-button">
            Entrar
        </flux:button>
    </form>

    <p class="text-center text-[13px] text-[#5b6f7c]">
        Acesso restrito. Peça seu usuário ao administrador do torneio.
    </p>
</x-layouts::auth>
