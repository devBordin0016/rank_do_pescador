<?php

use App\Models\Peixe;
use App\Support\FotoQuadrada;
use Flux\Flux;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new #[Title('Peixes')] class extends Component {
    use WithFileUploads, WithPagination;

    // ---- Filtros ----
    #[Url(as: 'busca')]
    public string $busca = '';

    #[Url(as: 'situacao')]
    public string $filtroSituacao = '';

    // ---- Formulário (modal) ----
    public ?int $editandoId = null;
    public string $nome = '';
    public bool $ativo = true;
    public $foto = null;              // arquivo novo escolhido
    public ?string $fotoAtualUrl = null; // foto já salva (ao editar)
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

    /**
     * Valida a foto assim que é escolhida, antes de salvar.
     */
    public function updatedFoto(): void
    {
        $this->validateOnly('foto', $this->regras(), $this->mensagens());
        $this->removerFoto = false;
    }

    #[Computed]
    public function peixes()
    {
        return Peixe::query()
            ->when($this->busca !== '', fn ($q) => $q->where('nome', 'like', "%{$this->busca}%"))
            ->when($this->filtroSituacao === 'ativos', fn ($q) => $q->where('ativo', true))
            ->when($this->filtroSituacao === 'inativos', fn ($q) => $q->where('ativo', false))
            ->orderByDesc('ativo')
            ->orderBy('nome')
            ->paginate(15);
    }

    public function novo(): void
    {
        $this->autorizar();
        $this->resetForm();
        Flux::modal('peixe-form')->show();
    }

    public function editar(int $id): void
    {
        $this->autorizar();
        $this->resetForm();

        $peixe = Peixe::findOrFail($id);

        $this->editandoId = $peixe->id;
        $this->nome = $peixe->nome;
        $this->ativo = $peixe->ativo;
        $this->fotoAtualUrl = $peixe->foto_url;

        Flux::modal('peixe-form')->show();
    }

    public function tirarFoto(): void
    {
        $this->foto = null;
        $this->removerFoto = true;
        $this->resetValidation('foto');
    }

    private function regras(): array
    {
        return [
            'nome' => ['required', 'string', 'max:80', Rule::unique('peixes', 'nome')->ignore($this->editandoId)],
            'ativo' => ['boolean'],
            'foto' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    private function mensagens(): array
    {
        return [
            'nome.required' => 'Informe o nome da espécie.',
            'nome.unique' => 'Essa espécie já está cadastrada.',
            'foto.image' => 'O arquivo precisa ser uma imagem.',
            'foto.mimes' => 'Use uma imagem JPG, PNG ou WEBP.',
            'foto.max' => 'A imagem pode ter no máximo 5 MB.',
            'foto.uploaded' => 'Não foi possível enviar a imagem. Tente uma menor que 5 MB.',
        ];
    }

    public function salvar(): void
    {
        $this->autorizar();

        $this->nome = trim(preg_replace('/\s+/', ' ', $this->nome));

        $this->validate($this->regras(), $this->mensagens());

        $peixe = $this->editandoId ? Peixe::findOrFail($this->editandoId) : new Peixe();
        $fotoAntiga = $peixe->foto;

        $peixe->nome = $this->nome;
        $peixe->ativo = $this->ativo;

        $fotoNova = null;
        if ($this->foto) {
            try {
                $fotoNova = FotoQuadrada::salvar($this->foto, 'peixes');
                $peixe->foto = $fotoNova;
            } catch (\Throwable $e) {
                report($e);
                $this->addError('foto', 'Não foi possível processar essa imagem. Tente outra.');
                return;
            }
        } elseif ($this->removerFoto) {
            $peixe->foto = null;
        }

        // Se a gravação falhar, a foto nova não pode ficar sobrando na pasta
        try {
            $peixe->save();
        } catch (UniqueConstraintViolationException $e) {
            FotoQuadrada::apagar($fotoNova);
            $this->addError('nome', 'Essa espécie já está cadastrada.');
            return;
        } catch (QueryException $e) {
            FotoQuadrada::apagar($fotoNova);
            report($e);
            Flux::toast(variant: 'danger', text: 'Não foi possível salvar agora. Tente de novo.');
            return;
        }

        // Apaga o arquivo antigo se a foto foi trocada ou removida
        if ($fotoAntiga && $fotoAntiga !== $peixe->foto) {
            FotoQuadrada::apagar($fotoAntiga);
        }

        Flux::toast(variant: 'success', text: $this->editandoId ? 'Espécie atualizada.' : 'Espécie cadastrada.');
        Flux::modal('peixe-form')->close();
        $this->resetForm();
    }

    public function alternarAtivo(int $id): void
    {
        $this->autorizar();

        $peixe = Peixe::findOrFail($id);
        $peixe->update(['ativo' => ! $peixe->ativo]);

        Flux::toast(
            variant: 'success',
            text: $peixe->ativo ? "{$peixe->nome} foi ativado." : "{$peixe->nome} foi inativado.",
        );
    }

    private function resetForm(): void
    {
        $this->reset(['editandoId', 'nome', 'ativo', 'foto', 'fotoAtualUrl', 'removerFoto']);
        $this->resetValidation();
    }
}; ?>

<div class="flex flex-col gap-7">
    {{-- Título + botão --}}
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div class="flex flex-col gap-1">
            <h1 class="text-[30px] font-bold leading-tight text-[#003457]">Peixes</h1>
            <p class="text-[15px] text-[#4a5f6e]">Espécies que podem ser pesadas nos torneios</p>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="novo">Nova espécie</flux:button>
    </div>

    {{-- Filtros --}}
    <section class="grid gap-4 rounded-2xl border border-[#dde8ec] bg-white p-5 sm:grid-cols-[3fr_1fr]">
        <flux:input wire:model.live.debounce.300ms="busca" label="Buscar" placeholder="Nome da espécie" icon="magnifying-glass" />

        <flux:select wire:model.live="filtroSituacao" label="Situação">
            <option value="">Todos</option>
            <option value="ativos">Ativos</option>
            <option value="inativos">Inativos</option>
        </flux:select>
    </section>

    {{-- Lista --}}
    <section class="flex flex-col gap-4 rounded-2xl border border-[#dde8ec] bg-white p-6">
        <div class="flex flex-col gap-1">
            <h2 class="text-[17px] font-bold">Espécies cadastradas</h2>
            <p class="text-sm text-[#5b6f7c]">
                @if ($this->peixes->total() > 0)
                    Mostrando {{ $this->peixes->firstItem() }} a {{ $this->peixes->lastItem() }} de {{ $this->peixes->total() }} espécies
                @elseif ($busca !== '' || $filtroSituacao !== '')
                    Nenhuma espécie encontrada com esses filtros
                @else
                    Nenhuma espécie cadastrada ainda. Clique em "Nova espécie" para começar.
                @endif
            </p>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full min-w-[620px] text-left text-[15px]">
                <thead>
                    <tr class="border-b border-[#dde8ec] text-sm text-[#4a5f6e]">
                        <th class="w-24 py-3 pe-4 font-semibold">Foto</th>
                        <th class="py-3 pe-4 font-semibold">Espécie</th>
                        <th class="py-3 pe-4 font-semibold">Situação</th>
                        <th class="py-3 text-end font-semibold">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($this->peixes as $p)
                        <tr wire:key="peixe-{{ $p->id }}" class="border-b border-[#eef3f5] last:border-0">
                            <td class="py-2.5 pe-4">
                                <x-peixe-foto :url="$p->foto_url" :nome="$p->nome" :inativo="! $p->ativo" size="64" />
                            </td>
                            <td class="py-2.5 pe-4 font-semibold {{ $p->ativo ? 'text-[#0f2a3d]' : 'text-[#5b6f7c]' }}">
                                {{ $p->nome }}
                            </td>
                            <td class="py-2.5 pe-4">
                                @if ($p->ativo)
                                    <flux:badge size="sm" color="green" icon="check-circle">Ativo</flux:badge>
                                @else
                                    <flux:badge size="sm" color="zinc" icon="no-symbol">Inativo</flux:badge>
                                @endif
                            </td>
                            <td class="py-2.5">
                                <span class="flex justify-end gap-1">
                                    <flux:button size="sm" variant="ghost" icon="pencil-square"
                                        wire:click="editar({{ $p->id }})"
                                        aria-label="Editar {{ $p->nome }}" />

                                    @if ($p->ativo)
                                        <flux:button size="sm" variant="ghost" icon="no-symbol" class="text-red-600!"
                                            wire:click="alternarAtivo({{ $p->id }})"
                                            wire:confirm="Inativar {{ $p->nome }}? Ele deixa de aparecer na pesagem, mas continua no histórico."
                                            aria-label="Inativar {{ $p->nome }}" />
                                    @else
                                        <flux:button size="sm" variant="ghost" icon="arrow-path" class="text-[#006b78]!"
                                            wire:click="alternarAtivo({{ $p->id }})"
                                            aria-label="Ativar {{ $p->nome }}" />
                                    @endif
                                </span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{ $this->peixes->links() }}
    </section>

    {{-- Modal: nova / editar --}}
    <flux:modal name="peixe-form" class="w-full max-w-lg">
        <form wire:submit="salvar" class="flex flex-col gap-5">
            <div class="flex flex-col gap-1">
                <h2 class="text-xl font-bold text-[#003457]">{{ $editandoId ? 'Editar espécie' : 'Nova espécie' }}</h2>
                <p class="text-sm text-[#5b6f7c]">Cadastre o peixe que pode ser pesado nos torneios</p>
            </div>

            <flux:input wire:model="nome" label="Nome da espécie" placeholder="Ex.: Tambaqui, Pacu, Tilápia" />

            {{-- Foto --}}
            <div class="flex flex-col gap-2">
                <span class="text-sm font-medium text-[#0f2a3d]">
                    Foto da espécie <span class="font-normal text-[#5b6f7c]">(opcional)</span>
                </span>

                @php
                    $previa = null;
                    if ($foto && ! $errors->has('foto')) {
                        try { $previa = $foto->temporaryUrl(); } catch (\Throwable $e) { $previa = null; }
                    } elseif (! $removerFoto) {
                        $previa = $fotoAtualUrl;
                    }
                @endphp

                <div class="flex flex-wrap items-center gap-4">
                    <div class="relative">
                        <x-peixe-foto :url="$previa" :nome="$nome" size="140" />

                        {{-- Carregando o arquivo --}}
                        <div wire:loading.flex wire:target="foto"
                             class="absolute inset-0 items-center justify-center rounded-2xl bg-white/80">
                            <flux:icon.arrow-path class="size-7 animate-spin text-[#008291]" />
                        </div>
                    </div>

                    <div class="flex min-w-[200px] flex-1 flex-col gap-2">
                        <label class="flex min-h-[92px] cursor-pointer flex-col items-center justify-center gap-1.5 rounded-xl border-2 border-dashed border-[#9fcfd5] bg-[#f2fafb] p-3.5 text-center text-[#006b78] hover:bg-[#e3f3f4]">
                            <flux:icon.arrow-up-tray class="size-6" />
                            <span class="text-sm font-semibold">{{ $previa ? 'Trocar foto' : 'Escolher foto' }}</span>
                            <span class="text-xs text-[#4a5f6e]">JPG, PNG ou WEBP · até 5 MB</span>
                            <input type="file" wire:model="foto" accept="image/jpeg,image/png,image/webp" class="sr-only">
                        </label>

                        @if ($previa)
                            <button type="button" wire:click="tirarFoto"
                                class="min-h-10 self-start rounded-lg px-3 text-sm font-semibold text-[#b4441f] hover:bg-red-50">
                                Remover foto
                            </button>
                        @endif
                    </div>
                </div>

                <flux:error name="foto" />

                <p class="flex items-start gap-2 text-[13px] text-[#4a5f6e]">
                    <flux:icon.information-circle class="mt-px size-4 shrink-0 text-[#008291]" />
                    Qualquer tamanho serve: o sistema recorta no centro e ajusta para quadrado automaticamente.
                </p>
            </div>

            <flux:switch wire:model="ativo" label="Espécie ativa" description="Inativa não aparece na pesagem, mas continua no histórico" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancelar</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="foto,salvar">
                    Salvar espécie
                </flux:button>
            </div>
        </form>
    </flux:modal>
</div>
