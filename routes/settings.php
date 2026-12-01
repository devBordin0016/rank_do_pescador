<?php

use Illuminate\Support\Facades\Route;

// "Minha conta": cada usuário (administrador ou operador) altera o próprio nome, e-mail e senha
Route::middleware(['auth', 'perfil:admin,operador'])->group(function () {
    Route::redirect('settings', 'settings/profile');

    Route::livewire('settings/profile', 'pages::settings.profile')->name('profile.edit');
    Route::livewire('settings/security', 'pages::settings.security')->name('security.edit');
});
