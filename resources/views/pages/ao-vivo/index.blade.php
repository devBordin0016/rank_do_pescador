<?php

use App\Models\Torneio;
use App\Support\Peso;
use App\Support\Ranking;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Ranking ao vivo para o público, sem login, pelo link /ao-vivo/{código}.
 * Continua no ar depois de encerrar o torneio (resultado final) até o admin desativar o link.
 * Atualiza sozinho: o ranking vem do cache (Ranking::obter), então muita gente olhando não pesa.
 */
new #[Layout('layouts::pescador')] #[Title('Ranking ao vivo')] class extends Component {
    public const ABAS = ['peso', 'quantidade', 'maior_peixe'];

    #[Locked]
    public string $codigo = '';

    /** Aba aberta: peso | quantidade | maior_peixe */
    public string $aba = 'peso';

    /** Ranking até o fim desta etapa (null = geral, agora) */
    public ?int $ateEtapa = null;

    public function mount(string $codigo): void
    {
        abort_unless(Torneio::doLinkPublico($codigo), 404);

        $this->codigo = $codigo;
    }

    public function mostrarAba(string $aba): void
    {
        if (in_array($aba, self::ABAS, true)) {
            $this->aba = $aba;
        }
    }

    public function mostrarEtapa(?int $etapa = null): void
    {
        $limite = (int) $this->torneio?->tempo_atual;

        $this->ateEtapa = $etapa !== null && $etapa >= 1 && $etapa <= $limite ? $etapa : null;
    }

    /** Busca de novo a cada atualização: se o admin desativar o link, a tela percebe */
    #[Computed]
    public function torneio(): ?Torneio
    {
        return Torneio::doLinkPublico($this->codigo);
    }

    /**
     * Tudo o que a tela mostra, já pronto.
     *
     * @return array{
     *   ranking: array<string, mixed>,
     *   posicaoAnterior: array<string, int>,
     *   posicaoNoPeso: array<int, int>,
     *   premiados: array<int, int>,
     *   nomeDosGrupos: string
     * }
     */
    #[Computed]
    public function painel(): array
    {
        $torneio = $this->torneio;
        $ranking = Ranking::obter($torneio, $this->ateEtapa);

        // Setas de subiu/desceu: compara com o fim da etapa anterior (só com o torneio rolando)
        $posicaoAnterior = Ranking::posicoesNaEtapaAnterior($torneio, $this->ateEtapa);

        $posicaoNoPeso = [];
        foreach ($ranking['peso'] as $linha) {
            foreach ($linha['inscricao_ids'] as $inscricaoId) {
                $posicaoNoPeso[$inscricaoId] = $linha['posicao'];
            }
        }

        $premiados = [];
        foreach ($ranking['maior_peixe_premiados'] as $p) {
            $premiados[$p['captura_id']] = $p['colocacao'];
        }

        $nomeDosGrupos = ! $torneio->isEquipe() ? 'pescadores' : match ((int) $torneio->pescadores_por_equipe) {
            2 => 'duplas',
            3 => 'trios',
            4 => 'quartetos',
            default => 'equipes',
        };

        return compact('ranking', 'posicaoAnterior', 'posicaoNoPeso', 'premiados', 'nomeDosGrupos');
    }

    public function kg(int $gramas): string
    {
        return Peso::formatar($gramas, false);
    }

    public function iniciais(string $nome): string
    {
        $partes = preg_split('/\s+/', trim($nome)) ?: [];

        return mb_strtoupper(mb_substr($partes[0] ?? '', 0, 1).(count($partes) > 1 ? mb_substr(end($partes), 0, 1) : '')) ?: '?';
    }

    /** Linha de baixo de cada competidor: integrantes da equipe ou o subtítulo do pescador */
    public function legenda(array $linha): string
    {
        return $linha['integrantes']
            ? implode(' & ', array_column($linha['integrantes'], 'nome'))
            : (string) $linha['sub'];
    }
}; ?>

@php
    $torneio = $this->torneio;
@endphp

<div class="rk-envoltorio" @if ($torneio) wire:poll.{{ $torneio->isEncerrado() ? '60s' : '15s' }} @endif>
    @if (! $torneio)
        <div class="rk-desativado">
            <div>
                <p class="rk-titulo">Link encerrado</p>
                <p class="rk-etapa-info">Este ranking não está mais disponível. Obrigado por acompanhar!</p>
            </div>
        </div>
    @else
        @php
            $painel = $this->painel;
            $ranking = $painel['ranking'];
            $encerrado = $torneio->isEncerrado();
            $etapa = $torneio->etapaAtual();
        @endphp

        {{-- Cabeçalho --}}
        <header class="rk-cabecalho">
            <img src="{{ asset('images/logo-arnaldao.png') }}" alt="Pesqueiro do Arnaldão" class="rk-logo" />
            <div style="min-width: 0; flex: 1">
                <div class="rk-local">Pesqueiro do Arnaldão</div>
                <h1 class="rk-titulo">{{ $torneio->nome }}</h1>
            </div>
            <x-parceiros-selo />
        </header>

        {{-- Situação do torneio e relógio da etapa --}}
        <section class="rk-status" aria-live="polite">
            @if ($encerrado)
                <div>
                    <div class="rk-pilula"><span class="rk-ponto rk-ponto-final"></span>Resultado final</div>
                    <div class="rk-etapa-info">Torneio encerrado em {{ $torneio->encerrado_em?->format('d/m') }} às {{ $torneio->encerrado_em?->format('H:i') }}</div>
                </div>
                <div class="rk-etapa-info">{{ (int) $torneio->tempo_atual }} de {{ $torneio->qtd_tempos }} etapas</div>
            @elseif ($torneio->etapaRodando())
                <div>
                    <div class="rk-pilula"><span class="rk-ponto"></span>Ao vivo</div>
                    <div class="rk-etapa-info">Etapa {{ $torneio->tempo_atual }} de {{ $torneio->qtd_tempos }} · iniciada às {{ $etapa->iniciada_em->format('H:i') }}</div>
                </div>
                <div class="rk-relogio"
                    wire:key="relogio-{{ $torneio->fimEtapaAtual()->getTimestamp() }}"
                    x-data="{ s: {{ $torneio->segundosRestantes() }}, t: null, init() { this.t = setInterval(() => { if (this.s > 0) this.s-- }, 1000) }, destroy() { clearInterval(this.t) } }">
                    <small>Termina em</small>
                    <span x-text="(s >= 3600 ? Math.floor(s / 3600) + ':' : '') + String(Math.floor(s % 3600 / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0')"></span>
                </div>
            @elseif ($torneio->aguardandoEtapa1())
                <div>
                    <div class="rk-pilula"><span class="rk-ponto rk-ponto-pausa"></span>Aguardando o início</div>
                    <div class="rk-etapa-info">A Etapa 1 começa em instantes</div>
                </div>
            @elseif ($torneio->emIntervalo())
                <div>
                    <div class="rk-pilula"><span class="rk-ponto rk-ponto-pausa"></span>{{ $torneio->emAlmoco() ? 'Almoço' : 'Intervalo' }}</div>
                    <div class="rk-etapa-info">Etapa {{ $torneio->tempo_atual }} encerrada · a seguir: Etapa {{ $torneio->proximaEtapa() }}</div>
                </div>
            @else
                <div>
                    <div class="rk-pilula"><span class="rk-ponto rk-ponto-pausa"></span>Pesca encerrada</div>
                    <div class="rk-etapa-info">Todas as etapas terminaram · aguardando o resultado oficial</div>
                </div>
            @endif
        </section>

        {{-- Destaque: maior peixe (ao vivo) ou pódio (encerrado) --}}
        @if ($encerrado && count($ranking['peso']) > 0)
            <section class="rk-campeoes" aria-label="Campeões por peso">
                @foreach ([1, 0, 2] as $i)
                    @isset($ranking['peso'][$i])
                        @php
                            $l = $ranking['peso'][$i];
                        @endphp
                        <div class="rk-degrau rk-degrau-{{ $i + 1 }}">
                            <span class="rk-medalha rk-medalha-{{ $i + 1 }}">{{ $i + 1 }}</span>
                            <div class="rk-degrau-nome">{{ $l['nome'] }}</div>
                            @if ($this->legenda($l) !== '')
                                <div class="rk-degrau-sub">{{ $this->legenda($l) }}</div>
                            @endif
                            <div class="rk-degrau-valor">{{ $this->kg($l['peso_g']) }} kg</div>
                        </div>
                    @else
                        <div></div>
                    @endisset
                @endforeach
            </section>
        @elseif (! $encerrado && isset($ranking['maior_peixe'][0]))
            @php
                $p = $ranking['maior_peixe'][0];
            @endphp
            <section class="rk-destaque">
                <div class="rk-peixe-icone" aria-hidden="true">
                    @if ($p['foto_url'])
                        <img src="{{ $p['foto_url'] }}" alt="" />
                    @else
                        <svg viewBox="0 0 32 32" fill="none"><path d="M4 16c4-6 10-8 15-6 2 .8 4 2.4 5.5 4.2L29 11v10l-4.5-3.2C23 19.6 21 21.2 19 22c-5 2-11 0-15-6Z" fill="#f2c14e"/><circle cx="18.5" cy="14.5" r="1.4" fill="#04182a"/></svg>
                    @endif
                </div>
                <div>
                    <div class="rk-rotulo">Maior peixe até agora</div>
                    <div class="rk-quem">{{ $p['pescador'] }}</div>
                    <div class="rk-detalhe">{{ collect([$p['peixe'], $p['equipe'], 'Etapa '.$p['etapa']])->filter()->implode(' · ') }}</div>
                </div>
                <div class="rk-peso-grande">{{ $this->kg($p['peso_g']) }} <span>kg</span></div>
            </section>
        @endif

        {{-- Abas --}}
        <nav class="rk-abas" role="tablist" aria-label="Tipo de ranking">
            <button type="button" role="tab" class="rk-aba" aria-selected="{{ $aba === 'peso' ? 'true' : 'false' }}" wire:click="mostrarAba('peso')">
                Maior peso<small>{{ $torneio->isEquipe() ? 'total da equipe' : 'total pescado' }}</small>
            </button>
            <button type="button" role="tab" class="rk-aba" aria-selected="{{ $aba === 'quantidade' ? 'true' : 'false' }}" wire:click="mostrarAba('quantidade')">
                Quantidade<small>nº de peixes</small>
            </button>
            <button type="button" role="tab" class="rk-aba" aria-selected="{{ $aba === 'maior_peixe' ? 'true' : 'false' }}" wire:click="mostrarAba('maior_peixe')">
                Maior peixe<small>individual</small>
            </button>
        </nav>

        {{-- Ranking até o fim de cada etapa --}}
        @if ($torneio->tempo_atual)
            <div class="rk-filtros">
                <span class="rk-filtros-rotulo">Até a etapa</span>
                <div class="rk-chips">
                    <button type="button" class="rk-chip" aria-pressed="{{ $ateEtapa === null ? 'true' : 'false' }}" wire:click="mostrarEtapa">Geral</button>
                    @for ($n = 1; $n <= $torneio->qtd_tempos; $n++)
                        <button type="button" class="rk-chip" aria-pressed="{{ $ateEtapa === $n ? 'true' : 'false' }}"
                            wire:click="mostrarEtapa({{ $n }})" @disabled($n > $torneio->tempo_atual)>Etapa {{ $n }}</button>
                    @endfor
                </div>
            </div>
        @endif

        {{-- Lista --}}
        @if ($aba === 'maior_peixe')
            @php
                $podio = (int) $torneio->maior_peixe_exclui_podio;
            @endphp
            <div class="rk-aviso">
                O prêmio de maior peixe vai só para quem pescou.
                @if ($podio > 0)
                    <b>{{ $podio === 1 ? 'O 1º colocado do peso não concorre' : "Quem está entre os {$podio} primeiros do peso não concorre" }}</b> (regra deste torneio).
                @endif
            </div>

            @if (count($ranking['maior_peixe']) === 0)
                <p class="rk-vazio">Nenhum peixe pesado ainda.</p>
            @else
                @php
                    $maximo = max(1, $ranking['maior_peixe'][0]['peso_g']);
                @endphp
                <ol class="rk-lista">
                    @foreach ($ranking['maior_peixe'] as $p)
                        @php
                            $capturaId = (int) substr($p['chave'], 1);
                            $colocacao = $painel['premiados'][$capturaId] ?? null;
                            $noPodio = ! $colocacao && $podio > 0 && ($painel['posicaoNoPeso'][$p['inscricao_ids'][0]] ?? PHP_INT_MAX) <= $podio;
                        @endphp
                        <li wire:key="peixe-{{ $p['chave'] }}" class="rk-item {{ $colocacao ? 'rk-premio' : '' }}">
                            <div class="rk-posicao">
                                <span class="rk-medalha {{ $p['posicao'] <= 3 ? 'rk-medalha-'.$p['posicao'] : '' }}">{{ $p['posicao'] }}</span>
                            </div>
                            <div class="rk-avatar" aria-hidden="true">{{ $this->iniciais($p['pescador']) }}</div>
                            <div class="rk-miolo">
                                <div class="rk-nome-linha">
                                    <span class="rk-nome">{{ $p['pescador'] }}</span>
                                    @if ($colocacao)
                                        <span class="rk-selo rk-selo-ouro">{{ $colocacao }}º prêmio</span>
                                    @elseif ($noPodio)
                                        <span class="rk-selo rk-selo-cinza">no pódio</span>
                                    @endif
                                </div>
                                <div class="rk-sub">{{ collect([$p['peixe'], $p['equipe'], 'Etapa '.$p['etapa']])->filter()->implode(' · ') }}</div>
                                <div class="rk-trilho"><div class="rk-barra" style="width: {{ max(3, round($p['peso_g'] / $maximo * 100)) }}%"></div></div>
                            </div>
                            <div class="rk-valor"><div class="rk-num">{{ $this->kg($p['peso_g']) }} <span>kg</span></div></div>
                        </li>
                    @endforeach
                </ol>
            @endif
        @else
            @php
                $porQtd = $aba === 'quantidade';
                $linhas = $ranking[$aba];
                $campo = $porQtd ? 'qtd' : 'peso_g';
                $maximo = max(1, $linhas[0][$campo] ?? 0);
                // Barras de cada integrante: proporcionais ao maior valor individual do torneio
                $maximoIndividual = max(1, (int) collect($linhas)->flatMap(fn ($l) => array_column($l['integrantes'], $campo))->max());
            @endphp

            @if (count($linhas) === 0)
                <p class="rk-vazio">Ninguém inscrito neste torneio.</p>
            @else
                <ol class="rk-lista">
                    @foreach ($linhas as $i => $l)
                        @php
                            $pos = $l['posicao'];
                            $valor = $l[$campo];
                            $acima = $i > 0 ? $linhas[$i - 1][$campo] : null;
                            $antes = $porQtd ? null : ($painel['posicaoAnterior'][$l['chave']] ?? null);
                            $mudou = $antes ? $antes - $pos : 0;

                            if ($valor === 0) {
                                $diferenca = 'sem peixes ainda';
                            } elseif ($acima === null) {
                                $diferenca = 'líder';
                            } elseif ($acima === $valor) {
                                $diferenca = 'empatado com o '.($pos - 1).'º';
                            } else {
                                $diferenca = '−'.($porQtd ? $acima - $valor : $this->kg($acima - $valor)).' do '.($pos - 1).'º';
                            }
                        @endphp
                        @if ($torneio->isEquipe())
                            {{-- Equipe: cabeçalho com posição e total, e um card colado para cada integrante --}}
                            <li wire:key="equipe-{{ $aba }}-{{ $l['chave'] }}" class="rk-equipe {{ $pos <= 3 && $valor > 0 ? 'rk-top-'.$pos : '' }}">
                                <div class="rk-equipe-cab">
                                    <span class="rk-medalha {{ $pos <= 3 && $valor > 0 ? 'rk-medalha-'.$pos : '' }}">{{ $pos }}</span>
                                    @if ($antes && $mudou > 0)
                                        <span class="rk-seta rk-sobe" title="Subiu {{ $mudou }}">▲{{ $mudou }}</span>
                                    @elseif ($antes && $mudou < 0)
                                        <span class="rk-seta rk-desce" title="Desceu {{ -$mudou }}">▼{{ -$mudou }}</span>
                                    @endif
                                    <span class="rk-equipe-nome">{{ $l['nome'] }}</span>
                                    <span class="rk-equipe-total">
                                        <span class="rk-num">
                                            @if ($porQtd)
                                                {{ $valor }} <span>{{ $valor === 1 ? 'peixe' : 'peixes' }}</span>
                                            @else
                                                {{ $this->kg($valor) }} <span>kg</span>
                                            @endif
                                        </span>
                                        <span class="rk-dif">{{ $diferenca }}</span>
                                    </span>
                                </div>
                                @foreach ($l['integrantes'] as $m)
                                    <div class="rk-membro" wire:key="membro-{{ $aba }}-{{ $m['chave'] }}">
                                        <div class="rk-avatar" aria-hidden="true">
                                            @if ($m['foto_url'])
                                                <img src="{{ $m['foto_url'] }}" alt="" />
                                            @else
                                                {{ $this->iniciais($m['iniciais_de']) }}
                                            @endif
                                        </div>
                                        <div class="rk-miolo">
                                            <span class="rk-nome">{{ $m['nome'] }}</span>
                                            <div class="rk-trilho"><div class="rk-barra" style="width: {{ $m[$campo] > 0 ? max(3, round($m[$campo] / $maximoIndividual * 100)) : 0 }}%"></div></div>
                                        </div>
                                        <span class="rk-membro-valor">
                                            @if ($porQtd)
                                                {{ $m['qtd'] }} <span>{{ $m['qtd'] === 1 ? 'peixe' : 'peixes' }}</span>
                                            @else
                                                {{ $this->kg($m['peso_g']) }} <span>kg</span>
                                            @endif
                                        </span>
                                    </div>
                                @endforeach
                            </li>
                            @continue
                        @endif
                        <li wire:key="linha-{{ $aba }}-{{ $l['chave'] }}" class="rk-item {{ $pos <= 3 && $valor > 0 ? 'rk-top-'.$pos : '' }}">
                            <div class="rk-posicao">
                                <span class="rk-medalha {{ $pos <= 3 && $valor > 0 ? 'rk-medalha-'.$pos : '' }}">{{ $pos }}</span>
                                @if ($antes && $mudou > 0)
                                    <span class="rk-seta rk-sobe" title="Subiu {{ $mudou }}">▲{{ $mudou }}</span>
                                @elseif ($antes && $mudou < 0)
                                    <span class="rk-seta rk-desce" title="Desceu {{ -$mudou }}">▼{{ -$mudou }}</span>
                                @elseif ($antes)
                                    <span class="rk-seta rk-igual">–</span>
                                @endif
                            </div>
                            <div class="rk-avatar" aria-hidden="true">
                                @if ($l['foto_url'])
                                    <img src="{{ $l['foto_url'] }}" alt="" />
                                @else
                                    {{ $this->iniciais($l['iniciais_de']) }}
                                @endif
                            </div>
                            <div class="rk-miolo">
                                <div class="rk-nome-linha"><span class="rk-nome">{{ $l['nome'] }}</span></div>
                                @if ($this->legenda($l) !== '')
                                    <div class="rk-sub">{{ $this->legenda($l) }}</div>
                                @endif
                                <div class="rk-trilho"><div class="rk-barra" style="width: {{ $valor > 0 ? max(3, round($valor / $maximo * 100)) : 0 }}%"></div></div>
                            </div>
                            <div class="rk-valor">
                                <div class="rk-num">
                                    @if ($porQtd)
                                        {{ $valor }} <span>{{ $valor === 1 ? 'peixe' : 'peixes' }}</span>
                                    @else
                                        {{ $this->kg($valor) }} <span>kg</span>
                                    @endif
                                </div>
                                <div class="rk-dif">{{ $diferenca }}</div>
                            </div>
                        </li>
                    @endforeach
                </ol>
            @endif
        @endif

        <footer class="rk-rodape">
            <span>
                @if ($encerrado)
                    Resultado oficial do torneio
                @else
                    Atualizado às {{ now()->format('H:i:s') }} · atualiza sozinho a cada 15 segundos
                @endif
            </span>
            <span>{{ count($ranking['peso']) }} {{ $painel['nomeDosGrupos'] }} · {{ $torneio->qtd_tempos }} etapas</span>
        </footer>
    @endif
</div>
