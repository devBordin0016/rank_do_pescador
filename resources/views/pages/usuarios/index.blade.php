<?php

use App\Enums\Perfil;
use App\Models\User;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Usuários')] class extends Component {
    use WithPagination;

    // ---- Filtros (ficam na URL, então F5 mantém a busca) ----
    #[Url(as: 'busca')]
    public string $busca = '';

    #[Url(as: 'perfil')]
    public string $filtroPerfil = '';

    #[Url(as: 'situacao')]
    public string $filtroSituacao = '';

    // ---- Formulário (modal de novo / editar) ----
    public ?int $editandoId = null;
    public string $name = '';
    public string $email = '';
    public string $perfil = 'operador';
    public bool $ativo = true;
    public string $senha = '';
    public string $senha_confirmation = '';

    public function mount(): void
    {
        $this->autorizar();
    }

    /**
     * Só administrador ativo mexe em usuários.
     * Conferido em toda ação, não só ao abrir a tela.
     */
    private function autorizar(): void
    {
        abort_unless(auth()->user()?->ativo && auth()->user()->isAdmin(), 403);
    }

    // Volta para a página 1 sempre que um filtro muda
    public function updatedBusca(): void { $this->resetPage(); }
    public function updatedFiltroPerfil(): void { $this->resetPage(); }
    public function updatedFiltroSituacao(): void { $this->resetPage(); }

    #[Computed]
    public function usuarios()
    {
        return User::query()
            ->equipe() // pescadores ficam na tela Pescadores
            ->when($this->busca !== '', function ($q) {
                $q->where(function ($q) {
                    $q->where('name', 'like', "%{$this->busca}%")
                      ->orWhere('email', 'like', "%{$this->busca}%");
                });
            })
            ->when(array_key_exists($this->filtroPerfil, Perfil::opcoes()), fn ($q) => $q->where('perfil', $this->filtroPerfil))
            ->when($this->filtroSituacao === 'ativos', fn ($q) => $q->where('ativo', true))
            ->when($this->filtroSituacao === 'inativos', fn ($q) => $q->where('ativo', false))
            ->orderByDesc('ativo')
            ->orderBy('name')
            ->paginate(15);
    }

    public function novo(): void
    {
        $this->autorizar();
        $this->resetForm();
        Flux::modal('usuario-form')->show();
    }

    public function editar(int $id): void
    {
        $this->autorizar();
        $this->resetForm();

        $user = User::equipe()->findOrFail($id);

        $this->editandoId = $user->id;
        $this->name = $user->name;
        $this->email = $user->email;
        $this->perfil = $user->perfil->value;
        $this->ativo = $user->ativo;

        Flux::modal('usuario-form')->show();
    }

    public function salvar(): void
    {
        $this->autorizar();

        $this->email = mb_strtolower(trim($this->email));

        $dados = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->editandoId)],
            'perfil' => ['required', Rule::in(array_keys(Perfil::opcoes()))],
            'ativo' => ['boolean'],
            'senha' => [$this->editandoId ? 'nullable' : 'required', 'string', 'min:8', 'confirmed'],
        ], [
            'name.required' => 'Informe o nome.',
            'email.required' => 'Informe o e-mail.',
            'email.email' => 'E-mail inválido.',
            'email.unique' => 'Já existe um usuário com esse e-mail.',
            'senha.required' => 'Informe uma senha.',
            'senha.min' => 'A senha precisa ter pelo menos 8 caracteres.',
            'senha.confirmed' => 'As senhas não conferem.',
        ]);

        $eu = auth()->user();

        // Regras de segurança ao editar o próprio usuário
        if ($this->editandoId === $eu->id) {
            if (! $this->ativo) {
                $this->addError('ativo', 'Você não pode inativar o próprio usuário.');
                return;
            }
            if ($this->perfil !== Perfil::Admin->value) {
                $this->addError('perfil', 'Você não pode tirar o próprio acesso de administrador.');
                return;
            }
        }

        // O sistema nunca pode ficar sem nenhum administrador ativo
        if ($this->editandoId && $this->deixariaSemAdmin($this->editandoId, $this->perfil, $this->ativo)) {
            $this->addError('perfil', 'Precisa existir pelo menos um administrador ativo.');
            return;
        }

        $campos = [
            'name' => $dados['name'],
            'email' => $dados['email'],
            'perfil' => $dados['perfil'],
            'ativo' => $this->ativo,
        ];

        if (filled($this->senha)) {
            $campos['password'] = $this->senha; // o Model já criptografa
        }

        if ($this->editandoId) {
            User::equipe()->findOrFail($this->editandoId)->update($campos);
            Flux::toast(variant: 'success', text: 'Usuário atualizado.');
        } else {
            User::create($campos);
            Flux::toast(variant: 'success', text: 'Usuário criado.');
        }

        Flux::modal('usuario-form')->close();
        $this->resetForm();
    }

    /**
     * Botão rápido da lista: ativa ou inativa sem abrir o formulário.
     */
    public function alternarAtivo(int $id): void
    {
        $this->autorizar();

        $user = User::equipe()->findOrFail($id);

        if ($user->id === auth()->id()) {
            Flux::toast(variant: 'danger', text: 'Você não pode inativar o próprio usuário.');
            return;
        }

        if ($user->ativo && $this->deixariaSemAdmin($user->id, $user->perfil->value, false)) {
            Flux::toast(variant: 'danger', text: 'Precisa existir pelo menos um administrador ativo.');
            return;
        }

        $user->update(['ativo' => ! $user->ativo]);

        Flux::toast(
            variant: 'success',
            text: $user->ativo ? "{$user->name} foi ativado." : "{$user->name} foi inativado.",
        );
    }

    private function deixariaSemAdmin(int $id, string $novoPerfil, bool $novoAtivo): bool
    {
        if ($novoPerfil === Perfil::Admin->value && $novoAtivo) {
            return false;
        }

        return ! User::where('id', '!=', $id)
            ->where('perfil', Perfil::Admin->value)
            ->where('ativo', true)
            ->exists();
    }

    private function resetForm(): void
    {
        $this->reset(['editandoId', 'name', 'email', 'perfil', 'ativo', 'senha', 'senha_confirmation']);
        $this->resetValidation();
    }
}; ?>

<div class="flex flex-col gap-7">
    {{-- Título + botão --}}
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div class="flex flex-col gap-1">
            <h1 class="text-[30px] font-bold leading-tight text-[#003457]">Usuários</h1>
            <p class="text-[15px] text-[#4a5f6e]">Gerencie quem acessa o sistema e o que cada um pode fazer</p>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="novo">Novo usuário</flux:button>
    </div>

    {{-- Filtros --}}
    <section class="grid gap-4 rounded-2xl border border-[#dde8ec] bg-white p-5 sm:grid-cols-[2fr_1fr_1fr]">
        <flux:input wire:model.live.debounce.300ms="busca" label="Buscar" placeholder="Nome ou e-mail" icon="magnifying-glass" />

        <flux:select wire:model.live="filtroPerfil" label="Perfil">
            <option value="">Todos</option>
            @foreach (\App\Enums\Perfil::opcoes() as $valor => $nome)
                <option value="{{ $valor }}">{{ $nome }}</option>
            @endforeach
        </flux:select>

        <flux:select wire:model.live="filtroSituacao" label="Situação">
            <option value="">Todos</option>
            <option value="ativos">Ativos</option>
            <option value="inativos">Inativos</option>
        </flux:select>
    </section>

    {{-- Lista --}}
    <section class="flex flex-col gap-4 rounded-2xl border border-[#dde8ec] bg-white p-6">
        <div class="flex flex-col gap-1">
            <h2 class="text-[17px] font-bold">Usuários cadastrados</h2>
            <p class="text-sm text-[#5b6f7c]">
                @if ($this->usuarios->total() > 0)
                    Mostrando {{ $this->usuarios->firstItem() }} a {{ $this->usuarios->lastItem() }} de {{ $this->usuarios->total() }} usuários
                @else
                    Nenhum usuário encontrado com esses filtros
                @endif
            </p>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full min-w-[720px] text-left text-[15px]">
                <thead>
                    <tr class="border-b border-[#dde8ec] text-sm text-[#4a5f6e]">
                        <th class="py-3 pe-4 font-semibold">Nome</th>
                        <th class="py-3 pe-4 font-semibold">E-mail</th>
                        <th class="py-3 pe-4 font-semibold">Perfil</th>
                        <th class="py-3 pe-4 font-semibold">Situação</th>
                        <th class="py-3 text-end font-semibold">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($this->usuarios as $u)
                        <tr wire:key="usuario-{{ $u->id }}" class="border-b border-[#eef3f5] last:border-0 {{ $u->ativo ? '' : 'opacity-60' }}">
                            <td class="py-3 pe-4">
                                <span class="flex items-center gap-3">
                                    <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-[#e0f2f4] text-sm font-bold text-[#006b78]">
                                        {{ $u->initials() }}
                                    </span>
                                    <span class="flex flex-col">
                                        <span class="font-semibold text-[#0f2a3d]">{{ $u->name }}</span>
                                        @if ($u->id === auth()->id())
                                            <span class="text-xs text-[#5b6f7c]">Você</span>
                                        @endif
                                    </span>
                                </span>
                            </td>
                            <td class="py-3 pe-4 text-[#23394a]">{{ $u->email }}</td>
                            <td class="py-3 pe-4">
                                <flux:badge size="sm" :color="$u->isAdmin() ? 'cyan' : 'zinc'">{{ $u->perfil->label() }}</flux:badge>
                            </td>
                            <td class="py-3 pe-4">
                                @if ($u->ativo)
                                    <flux:badge size="sm" color="green" icon="check-circle">Ativo</flux:badge>
                                @else
                                    <flux:badge size="sm" color="zinc" icon="no-symbol">Inativo</flux:badge>
                                @endif
                            </td>
                            <td class="py-3">
                                <span class="flex justify-end gap-1">
                                    <flux:button size="sm" variant="ghost" icon="pencil-square"
                                        wire:click="editar({{ $u->id }})"
                                        aria-label="Editar {{ $u->name }}" />

                                    @if ($u->id === auth()->id())
                                        <flux:button size="sm" variant="ghost" icon="no-symbol" disabled
                                            aria-label="Você não pode inativar o próprio usuário" />
                                    @elseif ($u->ativo)
                                        <flux:button size="sm" variant="ghost" icon="no-symbol" class="text-red-600!"
                                            wire:click="alternarAtivo({{ $u->id }})"
                                            wire:confirm="Inativar {{ $u->name }}? Ele não vai mais conseguir entrar no sistema."
                                            aria-label="Inativar {{ $u->name }}" />
                                    @else
                                        <flux:button size="sm" variant="ghost" icon="arrow-path" class="text-[#006b78]!"
                                            wire:click="alternarAtivo({{ $u->id }})"
                                            aria-label="Ativar {{ $u->name }}" />
                                    @endif
                                </span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{ $this->usuarios->links() }}
    </section>

    {{-- Modal: novo / editar --}}
    <flux:modal name="usuario-form" class="w-full max-w-lg">
        <form wire:submit="salvar" class="flex flex-col gap-5">
            <div class="flex flex-col gap-1">
                <h2 class="text-xl font-bold text-[#003457]">{{ $editandoId ? 'Editar usuário' : 'Novo usuário' }}</h2>
                <p class="text-sm text-[#5b6f7c]">Preencha os dados de acesso</p>
            </div>

            <flux:input wire:model="name" label="Nome completo" placeholder="Ex.: João da Silva" />

            <flux:input wire:model="email" type="email" label="E-mail" placeholder="usuario@email.com" />

            {{-- Perfil em cartões --}}
            <fieldset class="flex flex-col gap-2">
                <legend class="mb-2 text-sm font-medium text-[#0f2a3d]">Perfil de acesso</legend>

                <label class="flex cursor-pointer items-start gap-3 rounded-xl border p-4 {{ $perfil === 'admin' ? 'border-[#008291] bg-[#f0f9fa]' : 'border-[#dde8ec]' }}">
                    <input type="radio" wire:model.live="perfil" value="admin" class="mt-1 size-4 accent-[#008291]">
                    <span class="flex flex-col">
                        <span class="font-semibold">Administrador</span>
                        <span class="text-sm text-[#5b6f7c]">Acesso a tudo: cadastros, torneios, usuários e relatórios</span>
                    </span>
                </label>

                <label class="flex cursor-pointer items-start gap-3 rounded-xl border p-4 {{ $perfil === 'operador' ? 'border-[#008291] bg-[#f0f9fa]' : 'border-[#dde8ec]' }}">
                    <input type="radio" wire:model.live="perfil" value="operador" class="mt-1 size-4 accent-[#008291]">
                    <span class="flex flex-col">
                        <span class="font-semibold">Operador</span>
                        <span class="text-sm text-[#5b6f7c]">Registra a pesagem dos peixes e vê a tela da TV</span>
                    </span>
                </label>

                <flux:error name="perfil" />
            </fieldset>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="senha" type="password" label="Senha" placeholder="Mínimo 8 caracteres" viewable />
                <flux:input wire:model="senha_confirmation" type="password" label="Confirmar senha" placeholder="Repita a senha" viewable />
            </div>

            @if ($editandoId)
                <p class="-mt-2 text-sm text-[#5b6f7c]">Deixe a senha em branco para manter a atual.</p>
            @endif

            <div class="flex flex-col gap-1">
                <flux:switch wire:model="ativo" label="Usuário ativo" description="Inativo não consegue entrar nem usar o sistema" />
                <flux:error name="ativo" />
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancelar</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Salvar usuário</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
