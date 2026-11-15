{{--
    Foto redonda do pescador, ou as iniciais quando não houver foto.
    Uso: <x-pescador-avatar :url="$p->foto_url" :nome="$p->user->name" :inativo="! $p->user->ativo" size="48" />
--}}
@props([
    'url' => null,
    'nome' => '',
    'size' => 48,
    'inativo' => false,
    'tracejado' => false,
])

@php
    $px = (int) $size;
    $partes = preg_split('/\s+/', trim((string) $nome)) ?: [];
    $iniciais = mb_strtoupper(
        mb_substr($partes[0] ?? '', 0, 1).(count($partes) > 1 ? mb_substr(end($partes), 0, 1) : '')
    );
    $fonte = max(12, (int) round($px * 0.32));
@endphp

@if ($url)
    <img
        src="{{ $url }}"
        alt="Foto de {{ $nome }}"
        style="width: {{ $px }}px; height: {{ $px }}px"
        {{ $attributes->class([
            'block shrink-0 rounded-full object-cover border border-[#dde8ec]',
            'grayscale opacity-70' => $inativo,
        ]) }}
    />
@else
    <span
        aria-hidden="true"
        style="width: {{ $px }}px; height: {{ $px }}px; font-size: {{ $fonte }}px"
        {{ $attributes->class([
            'flex shrink-0 items-center justify-center rounded-full font-bold',
            'border-2 border-dashed border-[#9fcfd5]' => $tracejado,
            'bg-[#e3f3f4] text-[#006b78]' => ! $inativo,
            'bg-[#eef1f3] text-[#5b6f7c]' => $inativo,
        ]) }}
    >{{ $iniciais ?: '?' }}</span>
@endif
