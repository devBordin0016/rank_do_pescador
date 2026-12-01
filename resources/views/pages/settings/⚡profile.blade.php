<?php

use App\Concerns\ProfileValidationRules;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Meu perfil')] class extends Component {
    use ProfileValidationRules;

    public string $name = '';
    public string $email = '';

    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = (string) Auth::user()->email;
    }

    /**
     * Atualiza o nome e o e-mail do próprio usuário.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        $this->name = trim(preg_replace('/\s+/', ' ', $this->name));
        $this->email = mb_strtolower(trim($this->email));

        $validated = $this->validate($this->profileRules($user->id), [
            'name.required' => 'Informe o seu nome.',
            'name.max' => 'O nome pode ter no máximo 255 caracteres.',
            'email.required' => 'Informe o seu e-mail. Ele é o seu login.',
            'email.email' => 'E-mail inválido.',
            'email.unique' => 'Esse e-mail já é usado por outro usuário.',
        ]);

        $user->fill($validated);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        Flux::toast(variant: 'success', text: 'Perfil atualizado.');
    }
}; ?>

<section class="flex flex-col gap-7">
    @include('partials.settings-heading')

    <x-pages::settings.layout heading="Meu perfil" subheading="Seu nome e o e-mail que você usa para entrar no sistema">
        <form wire:submit="updateProfileInformation" class="flex flex-col gap-5">
            <div class="flex items-center gap-2 text-sm text-[#4a5f6e]">
                Perfil de acesso:
                <flux:badge size="sm" :color="auth()->user()->isAdmin() ? 'blue' : 'zinc'">{{ auth()->user()->perfil->label() }}</flux:badge>
            </div>

            <flux:input wire:model="name" label="Nome" type="text" required autofocus autocomplete="name" />

            <flux:input wire:model="email" label="E-mail" type="email" required autocomplete="email"
                description="Se trocar o e-mail, use o novo no próximo login." />

            <div class="flex justify-end">
                <flux:button variant="primary" type="submit" data-test="update-profile-button">
                    Salvar
                </flux:button>
            </div>
        </form>
    </x-pages::settings.layout>
</section>
