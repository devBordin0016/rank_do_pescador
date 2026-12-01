<?php

use App\Concerns\PasswordValidationRules;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Senha')] class extends Component {
    use PasswordValidationRules;

    public string $current_password = '';
    public string $password = '';
    public string $password_confirmation = '';

    /**
     * Troca a senha do próprio usuário (pede a senha atual).
     */
    public function updatePassword(): void
    {
        try {
            $validated = $this->validate([
                'current_password' => $this->currentPasswordRules(),
                'password' => $this->passwordRules(),
            ], [
                'current_password.required' => 'Informe a sua senha atual.',
                'current_password.current_password' => 'A senha atual está incorreta.',
                'password.required' => 'Informe a nova senha.',
                'password.min' => 'A nova senha precisa ter pelo menos 8 caracteres.',
                'password.confirmed' => 'A confirmação não confere com a nova senha.',
            ]);
        } catch (ValidationException $e) {
            $this->reset('current_password', 'password', 'password_confirmation');

            throw $e;
        }

        Auth::user()->update([
            'password' => $validated['password'],
        ]);

        $this->reset('current_password', 'password', 'password_confirmation');

        Flux::toast(variant: 'success', text: 'Senha alterada.');
    }
}; ?>

<section class="flex flex-col gap-7">
    @include('partials.settings-heading')

    <x-pages::settings.layout heading="Senha" subheading="Troque a senha que você usa para entrar no sistema">
        <form method="POST" wire:submit="updatePassword" class="flex flex-col gap-5">
            <flux:input
                wire:model="current_password"
                label="Senha atual"
                type="password"
                required
                autocomplete="current-password"
                viewable
            />
            <flux:input
                wire:model="password"
                label="Nova senha"
                description="Mínimo de 8 caracteres."
                type="password"
                required
                autocomplete="new-password"
                viewable
            />
            <flux:input
                wire:model="password_confirmation"
                label="Confirmar nova senha"
                type="password"
                required
                autocomplete="new-password"
                viewable
            />

            <div class="flex justify-end">
                <flux:button variant="primary" type="submit" data-test="update-password-button">
                    Salvar nova senha
                </flux:button>
            </div>
        </form>
    </x-pages::settings.layout>
</section>
