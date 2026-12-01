{{-- Layout simples, sem menu lateral: tela pública do ranking ao vivo (e depois a TV) --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="bg-[#04182a]">
    <head>
        @include('partials.head')
        <meta name="theme-color" content="#04182a" />
        <link rel="preconnect" href="https://fonts.googleapis.com" />
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
        <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@500;600;700&display=swap" />
    </head>
    <body class="ranking-fundo min-h-screen text-[#eaf3f6] antialiased">
        {{ $slot }}

        @fluxScripts
    </body>
</html>
