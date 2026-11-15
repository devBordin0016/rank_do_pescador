<?php

use App\Enums\Perfil;
use App\Models\Pescador;
use App\Models\User;
use App\Support\FotoQuadrada;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new #[Title('Pescadores')] class extends Component {
    use WithFileUploads, WithPagination;

    // ---- Filtros ----
    #[Url(as: 'busca')]
    public string $busca = '';

    #[Url(as: 'situacao')]
    public string $filtroSituacao = '';

    // ---- Formulário (modal) ----
    public ?int $editandoId = null;   // id do pescador
    public string $nome = '';
    public string $apelido = '';
    public string $data_nascimento = ''; // Y-m-d (campo de data do navegador)
    public string $cidade = '';
    public string $uf = 'SP';
    public string $celular = '';
    public string $email = '';
    public string $senha = '';
    public string $senha_confirmation = '';
    public bool $ativo = true;
    public $foto = null;
    public ?string $fotoAtualUrl = null;
    public bool $removerFoto = false;

    public function mount(): void
    {
        $this->autorizar();
    }

    private function autorizar(): void
    {
        abort_unless(auth()->user()?->ativo && auth()->user()->isAdmin(), 403);
    }

    public function updatedBusca(): void { $this->resetPage(); }
    public function updatedFiltroSituacao(): void { $this->resetPage(); }

    public function updatedFoto(): void
    {
        $this->validateOnly('foto', $this->regras(), $this->mensagens());
        $this->removerFoto = false;
    }

    #[Computed]
    public function pescadores()
    {
        $busca = trim($this->busca);
        $numeros = Pescador::limparCelular($busca);

        return Pescador::query()
            ->select('pescadores.*')
            ->join('users', 'users.id', '=', 'pescadores.user_id')
            ->with('user')
            ->when($busca !== '', function ($q) use ($busca, $numeros) {
                $q->where(function ($q) use ($busca, $numeros) {
                    $q->where('users.name', 'like', "%{$busca}%")
                      ->orWhere('pescadores.apelido', 'like', "%{$busca}%")
                      ->orWhere('pescadores.cidade', 'like', "%{$busca}%");

                    if (strlen($numeros) >= 3) {
                        $q->orWhere('pescadores.celular', 'like', "%{$numeros}%");
                    }
                });
            })
            ->when($this->filtroSituacao === 'ativos', fn ($q) => $q->where('users.ativo', true))
            ->when($this->filtroSituacao === 'inativos', fn ($q) => $q->where('users.ativo', false))
            ->orderByDesc('users.ativo')
            ->orderBy('users.name')
            ->paginate(15);
    }

    public function novo(): void
    {
        $this->autorizar();
        $this->resetForm();
        Flux::modal('pescador-form')->show();
    }

    public function editar(int $id): void
    {
        $this->autorizar();
        $this->resetForm();

        $p = Pescador::with('user')->findOrFail($id);

        $this->editandoId = $p->id;
        $this->nome = $p->user->name;
        $this->apelido = (string) $p->apelido;
        $this->data_nascimento = $p->data_nascimento?->format('Y-m-d') ?? '';
        $this->cidade = (string) $p->cidade;
        $this->uf = $p->uf ?: 'SP';
        $this->celular = $p->celular_formatado;
        $this->email = (string) $p->user->email;
        $this->ativo = $p->user->ativo;
        $this->fotoAtualUrl = $p->foto_url;

        Flux::modal('pescador-form')->show();
    }

    public function tirarFoto(): void
    {
        $this->foto = null;
        $this->removerFoto = true;
        $this->resetValidation('foto');
    }

    private function userIdEditando(): ?int
    {
        return $this->editandoId ? Pescador::whereKey($this->editandoId)->value('user_id') : null;
    }

    private function regras(): array
    {
        return [
            'nome' => ['required', 'string', 'max:255'],
            'apelido' => ['nullable', 'string', 'max:40'],
            'data_nascimento' => ['required', 'date', 'before:today', 'after:1900-01-01'],
            'cidade' => ['nullable', 'string', 'max:80'],
            'uf' => ['nullable', Rule::in(Pescador::UFS)],
            'celular' => ['required', 'digits_between:10,11', Rule::unique('pescadores', 'celular')->ignore($this->editandoId)],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->userIdEditando())],
            'senha' => [$this->editandoId ? 'nullable' : 'required', 'string', 'min:6', 'confirmed'],
            'ativo' => ['boolean'],
            'foto' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    private function mensagens(): array
    {
        return [
            'nome.required' => 'Informe o nome completo.',
            'data_nascimento.required' => 'Informe a data de nascimento.',
            'data_nascimento.date' => 'Data inválida.',
            'data_nascimento.before' => 'A data de nascimento precisa ser antes de hoje.',
            'data_nascimento.after' => 'Data de nascimento inválida.',
            'uf.in' => 'Escolha uma UF válida.',
            'celular.required' => 'Informe o celular. Ele é o login do pescador.',
            'celular.digits_between' => 'Celular inválido. Use DDD + número, ex.: (11) 98765-4321.',
            'celular.unique' => 'Já existe um pescador com esse celular.',
            'email.email' => 'E-mail inválido.',
            'email.unique' => 'Esse e-mail já é usado por outro usuário.',
            'senha.required' => 'Defina uma senha para o pescador.',
            'senha.min' => 'A senha precisa ter pelo menos 6 caracteres.',
            'senha.confirmed' => 'As senhas não conferem.',
            'foto.image' => 'O arquivo precisa ser uma imagem.',
            'foto.mimes' => 'Use uma imagem JPG, PNG ou WEBP.',
            'foto.max' => 'A imagem pode ter no máximo 5 MB.',
            'foto.uploaded' => 'Não foi possível enviar a imagem. Tente uma menor que 5 MB.',
        ];
    }

    public function salvar(): void
    {
        $this->autorizar();

        // Limpa os campos antes de validar
        $this->nome = trim(preg_replace('/\s+/', ' ', $this->nome));
        $this->apelido = trim(preg_replace('/\s+/', ' ', $this->apelido));
        $this->cidade = trim(preg_replace('/\s+/', ' ', $this->cidade));
        $this->email = mb_strtolower(trim($this->email));
        $celularDigitado = $this->celular;
        $this->celular = Pescador::limparCelular($this->celular);

        try {
            $this->validate($this->regras(), $this->mensagens());
        } finally {
            // Volta a mostrar com máscara no campo
            $this->celular = Pescador::formatarCelular($this->celular) ?: $celularDigitado;
        }

        $celular = Pescador::limparCelular($this->celular);
        $pescador = $this->editandoId ? Pescador::with('user')->findOrFail($this->editandoId) : new Pescador();
        $fotoAntiga = $pescador->foto;
        $fotoNova = null;

        if ($this->foto) {
            try {
                $fotoNova = FotoQuadrada::salvar($this->foto, 'pescadores');
            } catch (\Throwable $e) {
                report($e);
                $this->addError('foto', 'Não foi possível processar essa imagem. Tente outra.');
                return;
            }
        }

        DB::transaction(function () use ($pescador, $celular, $fotoNova) {
            // 1) Login do pescador (tabela users)
            $user = $pescador->user ?? new User();
            $user->name = $this->nome;
            $user->email = $this->email ?: null;
            $user->perfil = Perfil::Pescador;
            $user->ativo = $this->ativo;
            if (filled($this->senha)) {
                $user->password = $this->senha; // o Model criptografa
            }
            $user->save();

            // 2) Dados do pescador (tabela pescadores)
            $pescador->user_id = $user->id;
            $pescador->apelido = $this->apelido ?: null;
            $pescador->data_nascimento = $this->data_nascimento;
            $pescador->celular = $celular;
            $pescador->cidade = $this->cidade ?: null;
            $pescador->uf = $this->uf ?: null;

            if ($fotoNova) {
                $pescador->foto = $fotoNova;
            } elseif ($this->removerFoto) {
                $pescador->foto = null;
            }

            $pescador->save();
        });

        if ($fotoAntiga && $fotoAntiga !== $pescador->foto) {
            FotoQuadrada::apagar($fotoAntiga);
        }

        Flux::toast(variant: 'success', text: $this->editandoId ? 'Pescador atualizado.' : 'Pescador cadastrado.');
        Flux::modal('pescador-form')->close();
        $this->resetForm();
    }

    public function alternarAtivo(int $id): void
    {
        $this->autorizar();

        $p = Pescador::with('user')->findOrFail($id);
        $p->user->update(['ativo' => ! $p->user->ativo]);

        Flux::toast(
            variant: 'success',
            text: $p->user->ativo ? "{$p->user->name} foi ativado." : "{$p->user->name} foi inativado.",
        );
    }

    private function resetForm(): void
    {
        $this->reset([
            'editandoId', 'nome', 'apelido', 'data_nascimento', 'cidade', 'uf', 'celular',
            'email', 'senha', 'senha_confirmation', 'ativo', 'foto', 'fotoAtualUrl', 'removerFoto',
        ]);
        $this->resetValidation();
    }
}; ?>

<div class="flex flex-col gap-7">
    {{-- Título + botão --}}
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div class="flex flex-col gap-1">
            <h1 class="text-[30px] font-bold leading-tight text-[#003457]">Pescadores</h1>
            <p class="text-[15px] text-[#4a5f6e]">Quem pode ser inscrito nos torneios e acompanhar o ranking pelo celular</p>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="novo">Novo pescador</flux:button>
    </div>

    {{-- Filtros --}}
    <section class="grid gap-4 rounded-2xl border border-[#dde8ec] bg-white p-5 sm:grid-cols-[3fr_1fr]">
        <flux:input wire:model.live.debounce.300ms="busca" label="Buscar" placeholder="Nome, apelido, celular ou cidade" icon="magnifying-glass" />

        <flux:select wire:model.live="filtroSituacao" label="Situação">
            <option value="">Todos</option>
            <option value="ativos">Ativos</option>
            <option value="inativos">Inativos</option>
        </flux:select>
    </section>

    {{-- Lista --}}
    <section class="flex flex-col gap-4 rounded-2xl border border-[#dde8ec] bg-white p-6">
        <div class="flex flex-col gap-1">
            <h2 class="text-[17px] font-bold">Pescadores cadastrados</h2>
            <p class="text-sm text-[#5b6f7c]">
                @if ($this->pescadores->total() > 0)
                    Mostrando {{ $this->pescadores->firstItem() }} a {{ $this->pescadores->lastItem() }} de {{ $this->pescadores->total() }} pescadores
                @elseif ($busca !== '' || $filtroSituacao !== '')
                    Nenhum pescador encontrado com esses filtros
                @else
                    Nenhum pescador cadastrado ainda. Clique em "Novo pescador" para começar.
                @endif
            </p>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full min-w-[860px] text-left text-[15px]">
                <thead>
                    <tr class="border-b border-[#dde8ec] text-sm text-[#4a5f6e]">
                        <th class="py-3 pe-4 font-semibold">Pescador</th>
                        <th class="py-3 pe-4 font-semibold">Celular</th>
                        <th class="py-3 pe-4 font-semibold">Cidade</th>
                        <th class="py-3 pe-4 font-semibold">Idade</th>
                        <th class="py-3 pe-4 font-semibold">Situação</th>
                        <th class="py-3 text-end font-semibold">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($this->pescadores as $p)
                        @php $ativo = $p->user->ativo; @endphp
                        <tr wire:key="pescador-{{ $p->id }}" class="border-b border-[#eef3f5] last:border-0 {{ $ativo ? '' : 'text-[#5b6f7c]' }}">
                            <td class="py-2.5 pe-4">
                                <span class="flex items-center gap-3">
                                    <x-pescador-avatar :url="$p->foto_url" :nome="$p->user->name" :inativo="! $ativo" size="48" />
                                    <span class="flex flex-col leading-tight">
                                        <span class="font-semibold {{ $ativo ? 'text-[#0f2a3d]' : '' }}">{{ $p->user->name }}</span>
                                        @if ($p->apelido)
                                            <span class="text-[13px] font-semibold {{ $ativo ? 'text-[#006b78]' : 'text-[#8aa3b0]' }}">“{{ $p->apelido }}”</span>
                                        @else
                                            <span class="text-[13px] text-[#8aa3b0]">Sem apelido</span>
                                        @endif
                                    </span>
                                </span>
                            </td>
                            <td class="whitespace-nowrap py-2.5 pe-4">{{ $p->celular_formatado }}</td>
                            <td class="py-2.5 pe-4">
                                {{ $p->cidade ? $p->cidade.($p->uf ? ' – '.$p->uf : '') : '—' }}
                            </td>
                            <td class="whitespace-nowrap py-2.5 pe-4">
                                {{ $p->idade !== null ? $p->idade.' anos' : '—' }}
                            </td>
                            <td class="py-2.5 pe-4">
                                @if ($ativo)
                                    <flux:badge size="sm" color="green" icon="check-circle">Ativo</flux:badge>
                                @else
                                    <flux:badge size="sm" color="zinc" icon="no-symbol">Inativo</flux:badge>
                                @endif
                            </td>
                            <td class="py-2.5">
                                <span class="flex justify-end gap-1">
                                    <flux:button size="sm" variant="ghost" icon="pencil-square"
                                        wire:click="editar({{ $p->id }})"
                                        aria-label="Editar {{ $p->user->name }}" />

                                    @if ($ativo)
                                        <flux:button size="sm" variant="ghost" icon="no-symbol" class="text-red-600!"
                                            wire:click="alternarAtivo({{ $p->id }})"
                                            wire:confirm="Inativar {{ $p->user->name }}? Ele não vai mais conseguir entrar nem ser inscrito em torneios."
                                            aria-label="Inativar {{ $p->user->name }}" />
                                    @else
                                        <flux:button size="sm" variant="ghost" icon="arrow-path" class="text-[#006b78]!"
                                            wire:click="alternarAtivo({{ $p->id }})"
                                            aria-label="Ativar {{ $p->user->name }}" />
                                    @endif
                                </span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{ $this->pescadores->links() }}
    </section>

    {{-- Modal: novo / editar --}}
    <flux:modal name="pescador-form" class="w-full max-w-2xl">
        <form wire:submit="salvar" class="flex flex-col gap-5">
            <div class="flex flex-col gap-1">
                <h2 class="text-xl font-bold text-[#003457]">{{ $editandoId ? 'Editar pescador' : 'Novo pescador' }}</h2>
                <p class="text-sm text-[#5b6f7c]">Dados do pescador e acesso ao ranking pelo celular</p>
            </div>

            {{-- Foto --}}
            @php
                $previa = null;
                if ($foto && ! $errors->has('foto')) {
                    try { $previa = $foto->temporaryUrl(); } catch (\Throwable $e) { $previa = null; }
                } elseif (! $removerFoto) {
                    $previa = $fotoAtualUrl;
                }
            @endphp

            <div class="flex flex-col gap-2">
                <div class="flex flex-wrap items-center gap-4">
                    <div class="relative">
                        <x-pescador-avatar :url="$previa" :nome="$nome" size="112" :tracejado="! $previa" />

                        <div wire:loading.flex wire:target="foto"
                             class="absolute inset-0 items-center justify-center rounded-full bg-white/80">
                            <flux:icon.arrow-path class="size-7 animate-spin text-[#008291]" />
                        </div>
                    </div>

                    <div class="flex min-w-[220px] flex-1 flex-col gap-2">
                        <span class="text-sm font-medium text-[#0f2a3d]">
                            Foto do pescador <span class="font-normal text-[#5b6f7c]">(opcional)</span>
                        </span>

                        <label class="flex min-h-14 cursor-pointer items-center gap-3 rounded-xl border-2 border-dashed border-[#9fcfd5] bg-[#f2fafb] px-3.5 py-2.5 text-[#006b78] hover:bg-[#e3f3f4]">
                            <flux:icon.arrow-up-tray class="size-5 shrink-0" />
                            <span class="flex flex-col">
                                <span class="text-sm font-semibold">{{ $previa ? 'Trocar foto' : 'Escolher foto' }}</span>
                                <span class="text-xs text-[#4a5f6e]">JPG, PNG ou WEBP · até 5 MB · ajuste automático</span>
                            </span>
                            <input type="file" wire:model="foto" accept="image/jpeg,image/png,image/webp" class="sr-only">
                        </label>

                        @if ($previa)
                            <button type="button" wire:click="tirarFoto"
                                class="min-h-10 self-start rounded-lg px-3 text-sm font-semibold text-[#b4441f] hover:bg-red-50">
                                Remover foto
                            </button>
                        @else
                            <span class="text-[13px] text-[#5b6f7c]">Sem foto, o ranking mostra as iniciais.</span>
                        @endif
                    </div>
                </div>
                <flux:error name="foto" />
            </div>

            {{-- Dados pessoais --}}
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model.live.debounce.400ms="nome" label="Nome completo" placeholder="Ex.: José Carlos da Silva" />
                <flux:input wire:model="apelido" label="Apelido (aparece no ranking)" placeholder="Ex.: Zé do Tambaqui" />
                <flux:input wire:model="data_nascimento" type="date" label="Data de nascimento" max="{{ now()->subDay()->format('Y-m-d') }}" />

                <div class="grid grid-cols-[minmax(0,1fr)_96px] gap-3">
                    <flux:input wire:model="cidade" label="Cidade" placeholder="Ex.: Atibaia" />
                    <flux:select wire:model="uf" label="UF">
                        @foreach (\App\Models\Pescador::UFS as $sigla)
                            <option value="{{ $sigla }}">{{ $sigla }}</option>
                        @endforeach
                    </flux:select>
                </div>
            </div>

            {{-- Acesso pelo celular --}}
            <fieldset class="flex flex-col gap-4 rounded-2xl border border-[#dde8ec] bg-[#f8fbfc] p-4 sm:p-5">
                <legend class="px-1.5 text-sm font-bold text-[#003457]">Acesso ao ranking pelo celular</legend>

                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="celular" type="tel" mask="(99) 99999-9999" label="Celular (WhatsApp)" placeholder="(11) 90000-0000" />
                    <flux:input wire:model="email" type="email" label="E-mail (opcional)" placeholder="pescador@email.com" />
                    <flux:input wire:model="senha" type="password" label="Senha" placeholder="Mínimo 6 caracteres" viewable />
                    <flux:input wire:model="senha_confirmation" type="password" label="Confirmar senha" placeholder="Repita a senha" viewable />
                </div>

                <p class="flex items-start gap-2 text-[13px] text-[#4a5f6e]">
                    <flux:icon.information-circle class="mt-px size-4 shrink-0 text-[#008291]" />
                    O pescador entra com o celular (ou e-mail) e a senha, e vê só o ranking do torneio em que estiver inscrito.
                    @if ($editandoId) Deixe a senha em branco para manter a atual. @endif
                </p>
            </fieldset>

            <flux:switch wire:model="ativo" label="Pescador ativo" description="Inativo não entra no sistema e não pode ser inscrito em torneios" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancelar</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="foto,salvar">
                    Salvar pescador
                </flux:button>
            </div>
        </form>
    </flux:modal>
</div>
