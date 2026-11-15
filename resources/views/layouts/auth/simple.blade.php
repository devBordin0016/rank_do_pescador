<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-[#f4f8f9] text-[#0f2a3d] antialiased">
        <div class="flex min-h-svh flex-col items-center justify-center px-4 py-12">
            <main class="flex w-full max-w-[440px] flex-col items-center gap-7">
                <img
                    src="{{ asset('images/logo-arnaldao.png') }}"
                    alt="Pesqueiro do Arnaldão"
                    class="size-[132px] rounded-full shadow-[0_0_0_4px_#ffffff,0_8px_24px_rgba(0,52,87,0.18)]"
                />

                {{ $slot }}
            </main>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
