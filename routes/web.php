<?php

use Illuminate\Support\Facades\Route;

// A raiz do site manda direto para o login
Route::redirect('/', '/login')->name('home');

Route::middleware('auth')->group(function () {

    // Depois do login todo mundo cai aqui: o pescador vai para o ranking dele
    Route::get('dashboard', function () {
        return auth()->user()->isPescador()
            ? redirect()->route('meu-ranking')
            : view('dashboard');
    })->name('dashboard');

    // ---- Pescador: só o ranking pelo celular ----
    Route::livewire('meu-ranking', 'pages::meu-ranking')
        ->middleware('perfil:pescador')
        ->name('meu-ranking');

    // ---- Administrador e Operador ----
    Route::middleware('perfil:admin,operador')->group(function () {
        Route::livewire('pesagem', 'pages::pesagem.index')->name('pesagem.index');
        Route::view('tela-tv', 'em-construcao', ['titulo' => 'Tela da TV'])->name('tv.index');
    });

    // ---- Somente Administrador ----
    Route::middleware('perfil:admin')->group(function () {
        // Cadastros
        Route::livewire('pescadores', 'pages::pescadores.index')->name('pescadores.index');
        Route::livewire('peixes', 'pages::peixes.index')->name('peixes.index');
        Route::livewire('usuarios', 'pages::usuarios.index')->name('usuarios.index');

        // Torneio
        Route::livewire('torneios', 'pages::torneios.index')->name('torneios.index');
        Route::livewire('torneios/novo', 'pages::torneios.configurar')->name('torneios.novo');
        Route::livewire('torneios/{torneio}/configurar/{etapa?}', 'pages::torneios.configurar')->name('torneios.configurar');

        // Relatórios
        Route::view('relatorios/ranking', 'em-construcao', ['titulo' => 'Ranking'])->name('relatorios.ranking');
        Route::view('relatorios/capturas', 'em-construcao', ['titulo' => 'Capturas por período'])->name('relatorios.capturas');
        Route::view('relatorios/campeonatos', 'em-construcao', ['titulo' => 'Campeonatos'])->name('relatorios.campeonatos');
    });
});

require __DIR__.'/settings.php';
