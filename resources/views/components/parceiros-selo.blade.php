{{--
    Selo pequeno dos parceiros comerciais (config/parceiros.php): uma logo por vez,
    trocando sozinha, num cartão branco. Fica num canto da tela, sem ocupar espaço.
    Uso: <x-parceiros-selo /> (celular) ou <x-parceiros-selo tv /> (Tela da TV)
--}}
@props(['tv' => false])

@php
    $parceiros = config('parceiros', []);
@endphp

@if (count($parceiros) > 0)
    <div {{ $attributes->class(['rk-selo-parceiros', 'rk-selo-parceiros-tv' => $tv]) }} wire:ignore
        x-data="{
            i: 0,
            total: {{ count($parceiros) }},
            init() { this.troca = setInterval(() => { this.i = (this.i + 1) % this.total }, {{ $tv ? 6000 : 4000 }}) },
            destroy() { clearInterval(this.troca) },
        }">
        <span class="rk-selo-parceiros-rotulo">Parceiros</span>
        <div class="rk-selo-parceiros-logo">
            @foreach ($parceiros as $n => $parceiro)
                <img src="{{ asset($parceiro['logo']) }}" alt="{{ $parceiro['nome'] }}"
                    @if ($n > 0) style="opacity: 0" @endif
                    x-bind:style="{ opacity: i === {{ $n }} ? 1 : 0 }" />
            @endforeach
        </div>
    </div>
@endif
