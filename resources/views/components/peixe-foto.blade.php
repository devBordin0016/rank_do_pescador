{{--
    Foto quadrada da espécie, ou o quadro "Sem foto" quando não houver.
    Uso: <x-peixe-foto :url="$peixe->foto_url" :nome="$peixe->nome" :inativo="! $peixe->ativo" size="64" />
--}}
@props([
    'url' => null,
    'nome' => '',
    'size' => 64,
    'inativo' => false,
])

@php
    $px = (int) $size;
    $grande = $px >= 120;
@endphp

@if ($url)
    <img
        src="{{ $url }}"
        alt="Foto da espécie {{ $nome }}"
        style="width: {{ $px }}px; height: {{ $px }}px"
        {{ $attributes->class([
            'block shrink-0 object-cover border border-[#dde8ec]',
            'rounded-2xl' => $grande,
            'rounded-xl' => ! $grande,
            'grayscale opacity-70' => $inativo,
        ]) }}
    />
@else
    <span
        role="img"
        aria-label="{{ $nome }} sem foto"
        style="width: {{ $px }}px; height: {{ $px }}px"
        {{ $attributes->class([
            'flex shrink-0 flex-col items-center justify-center gap-0.5 border border-dashed',
            'rounded-2xl' => $grande,
            'rounded-xl' => ! $grande,
            'bg-[#e3f3f4] border-[#9fcfd5] text-[#008291]' => ! $inativo,
            'bg-[#eef1f3] border-[#c2d0d7] text-[#8aa3b0]' => $inativo,
        ]) }}
    >
        <svg aria-hidden="true" class="{{ $grande ? 'size-14' : 'size-[30px]' }}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
            <path d="M2 12c3-5 9-6.5 13.5-3L21 6v12l-5.5-3C11 18.5 5 17 2 12z"></path>
            <circle cx="7.5" cy="11" r="0.9" fill="currentColor"></circle>
        </svg>
        <span class="{{ $grande ? 'text-xs' : 'text-[10px]' }} font-semibold uppercase tracking-wide {{ $inativo ? 'text-[#5b6f7c]' : 'text-[#006b78]' }}">
            Sem foto
        </span>
    </span>
@endif
