<?php

use App\Models\Peixe;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

it('deletes the new photo and shows the species message when someone saved the same species at the same moment', function () {
    Storage::fake('public');
    actingAs(User::factory()->admin()->create());
    Peixe::creating(function () {
        // Outra pessoa gravou a mesma espécie entre a validação e a gravação
        DB::table('peixes')->insert(['nome' => 'Tambaqui', 'ativo' => true]);
    });

    Livewire::test('pages::peixes.index')
        ->set('nome', 'Tambaqui')
        ->set('foto', UploadedFile::fake()->image('peixe.png', 600, 600))
        ->call('salvar')
        ->assertHasErrors(['nome' => 'Essa espécie já está cadastrada.']);

    expect(Storage::disk('public')->files('peixes'))->toBeEmpty();
});

it('deletes the new photo and keeps the screen working when the database fails while saving', function () {
    Storage::fake('public');
    actingAs(User::factory()->admin()->create());
    Peixe::creating(function () {
        throw new QueryException('sqlite', 'insert into peixes', [], new RuntimeException('banco fora do ar'));
    });

    Livewire::test('pages::peixes.index')
        ->set('nome', 'Pacu')
        ->set('foto', UploadedFile::fake()->image('peixe.png', 600, 600))
        ->call('salvar')
        ->assertHasNoErrors();

    expect(Storage::disk('public')->files('peixes'))->toBeEmpty()
        ->and(Peixe::count())->toBe(0);
});
