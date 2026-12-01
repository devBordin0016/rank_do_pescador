<?php

use App\Models\Pescador;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

it('saves a new fisher with the square photo', function () {
    Storage::fake('public');
    actingAs(User::factory()->admin()->create());

    Livewire::test('pages::pescadores.index')
        ->set('nome', 'José Carlos')
        ->set('data_nascimento', '1980-05-10')
        ->set('celular', '(11) 98765-4321')
        ->set('foto', UploadedFile::fake()->image('foto.jpg', 800, 600))
        ->call('salvar')
        ->assertHasNoErrors();

    expect(Storage::disk('public')->files('pescadores'))->toHaveCount(1)
        ->and(Pescador::sole()->foto)->toBe(Storage::disk('public')->files('pescadores')[0]);
});

it('deletes the new photo and shows the phone message when someone saved the same phone at the same moment', function () {
    Storage::fake('public');
    actingAs(User::factory()->admin()->create());
    Pescador::creating(function () {
        // Outra pessoa gravou o mesmo celular entre a validação e a gravação
        DB::table('pescadores')->insert(['nome' => 'Outro', 'celular' => '11987654321', 'ativo' => true]);
    });

    Livewire::test('pages::pescadores.index')
        ->set('nome', 'José Carlos')
        ->set('data_nascimento', '1980-05-10')
        ->set('celular', '(11) 98765-4321')
        ->set('foto', UploadedFile::fake()->image('foto.jpg', 800, 600))
        ->call('salvar')
        ->assertHasErrors(['celular' => 'Já existe um pescador com esse celular.']);

    expect(Storage::disk('public')->files('pescadores'))->toBeEmpty()
        ->and(Pescador::pluck('nome')->all())->toBe(['Outro']);
});
