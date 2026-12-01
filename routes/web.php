<?php

use Illuminate\Support\Facades\Route;

// A raiz do site manda direto para o login
Route::redirect('/', '/login')->name('home');

// Ranking ao vivo para o público (sem login), pelo link gerado ao iniciar o torneio
Route::livewire('ao-vivo/{codigo}', 'pages::ao-vivo.index')->name('ao-vivo');

Route::middleware('auth')->group(function () {

    // Depois do login todo mundo cai aqui (pescador não tem login)
    Route::view('dashboard', 'dashboard')->name('dashboard');

    // ---- Administrador e Operador ----
    Route::middleware('perfil:admin,operador')->group(function () {
        Route::livewire('pesagem', 'pages::pesagem.index')->name('pesagem.index');
        Route::livewire('tela-tv', 'pages::tv.index')->name('tv.index');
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
        Route::livewire('relatorios/campeonatos', 'pages::relatorios.campeonatos')->name('relatorios.campeonatos');
        Route::livewire('relatorios/campeonatos/{torneio}', 'pages::relatorios.campeonato')->name('relatorios.campeonato');
    });
});

require __DIR__.'/settings.php';
