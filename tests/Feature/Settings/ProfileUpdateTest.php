<?php

use App\Models\User;
use Livewire\Livewire;

test('profile page is displayed', function () {
    $this->actingAs($user = User::factory()->create());

    $this->get(route('profile.edit'))->assertOk();
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.profile')
        ->set('name', 'Test User')
        ->set('email', 'test@example.com')
        ->call('updateProfileInformation');

    $response->assertHasNoErrors();

    $user->refresh();

    expect($user->name)->toEqual('Test User');
    expect($user->email)->toEqual('test@example.com');
    expect($user->email_verified_at)->toBeNull();
});

test('email verification status is unchanged when email address is unchanged', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.profile')
        ->set('name', 'Test User')
        ->set('email', $user->email)
        ->call('updateProfileInformation');

    $response->assertHasNoErrors();

    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

test('profile page shows the access profile and no option to delete the account', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->get(route('profile.edit'))
        ->assertOk()
        ->assertSee('Administrador')
        ->assertDontSee('Excluir conta')
        ->assertDontSee('Delete account');
});

test('appearance settings page no longer exists', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/settings/appearance')->assertNotFound();
});

test('email already used by another user is rejected with a message in portuguese', function () {
    User::factory()->create(['email' => 'outro@pesqueiro.com']);
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::settings.profile')
        ->set('email', 'outro@pesqueiro.com')
        ->call('updateProfileInformation')
        ->assertHasErrors(['email' => 'Esse e-mail já é usado por outro usuário.']);
});
