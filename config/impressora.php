<?php

/*
|--------------------------------------------------------------------------
| Impressora térmica dos comprovantes de pesagem
|--------------------------------------------------------------------------
|
| Impressora USB ligada no notebook, instalada no Windows com o driver
| "Generic / Text Only" e compartilhada (ex.: \\localhost\POS80).
| Ligar/desligar a impressão e o endereço do QR code ficam na tela de Pesagem
| (tabela configuracoes), não aqui.
|
*/

return [

    // Computador e nome do compartilhamento da impressora no Windows
    'host' => env('IMPRESSORA_HOST', 'localhost'),
    'compartilhamento' => env('IMPRESSORA_COMPARTILHAMENTO', 'POS80'),

    // Tem guilhotina (corte automático)? Se não, sai uma linha "corte aqui" entre as vias
    'guilhotina' => (bool) env('IMPRESSORA_GUILHOTINA', true),

    // Troca acentos por letras simples, se a impressora imprimir caracteres estranhos
    'sem_acentos' => (bool) env('IMPRESSORA_SEM_ACENTOS', false),

    // Letras por linha (80 mm = 48; 58 mm = 32)
    'colunas' => (int) env('IMPRESSORA_COLUNAS', 48),

];
