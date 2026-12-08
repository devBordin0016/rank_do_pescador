<?php

use App\Enums\StatusTorneio;
use App\Models\Torneio;
use App\Models\TorneioCaptura;
use App\Support\Peso;
use App\Support\Ranking;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Tela da TV: ranking ao vivo em tela cheia, sem rolagem, com o relógio da etapa
 * e o alerta de fim de etapa (A4). Mostra sozinha o torneio em andamento; depois de
 * encerrado, mostra o resultado final só no mesmo dia. Sem torneio: tela de espera.
 */
new #[Layout('layouts::pescador')] #[Title('Tela da TV')] class extends Component {
    /** Competidores por página (2 colunas de 10); acima disso as páginas trocam sozinhas */
    public const POR_PAGINA = 20;

    /** O alerta "faltam X minutos" aparece quando faltar isto para o fim da etapa */
    public const ALERTA_SEGUNDOS = 300;

    /** Cada alerta some sozinho depois disto (ou no OK) */
    public const ALERTA_DURACAO_SEGUNDOS = 60;

    /** Torneio em andamento; ou o encerrado hoje (para a premiação); ou nenhum */
    #[Computed]
    public function torneio(): ?Torneio
    {
        return Torneio::emAndamento()
            ?? Torneio::where('status', StatusTorneio::Encerrado)
                ->whereDate('encerrado_em', today())
                ->latest('encerrado_em')
                ->first();
    }

    /**
     * @return array{ranking: array<string, mixed>, totais: array{etapas: array<int, array{peso_g:int, qtd:int}>, peso_g:int, qtd:int}, posicaoAnterior: array<string, int>, ultima: ?TorneioCaptura, nomeDosGrupos: string}
     */
    #[Computed]
    public function painel(): array
    {
        $torneio = $this->torneio;

        return [
            'ranking' => Ranking::obter($torneio),
            'totais' => Ranking::totaisPorEtapa($torneio),
            'posicaoAnterior' => Ranking::posicoesNaEtapaAnterior($torneio),
            'ultima' => TorneioCaptura::with(['inscricao.pescador', 'inscricao.equipe', 'peixe'])
                ->where('torneio_id', $torneio->id)
                ->validas()
                ->latest('id')
                ->first(),
            'nomeDosGrupos' => ! $torneio->isEquipe() ? 'pescadores' : match ((int) $torneio->pescadores_por_equipe) {
                2 => 'duplas',
                3 => 'trios',
                4 => 'quartetos',
                default => 'equipes',
            },
        ];
    }

    /**
     * Quantas linhas do ranking cabem em cada página.
     * Individual: 2 colunas de 10. Equipes: cada equipe ocupa um cabeçalho e um card por integrante,
     * então cabem menos (duplas: 10 por página; trios e quartetos: 6), contando com espaço para o alerta.
     */
    public function porPagina(Torneio $torneio): int
    {
        if (! $torneio->isEquipe()) {
            return self::POR_PAGINA;
        }

        $alturaDaEquipe = 44 + 36 * max(1, (int) $torneio->pescadores_por_equipe);

        return 2 * max(1, intdiv(600, $alturaDaEquipe));
    }

    /** Segundos até o fim da etapa atual: negativo depois que ela terminou; null sem etapa */
    public function segundosAteFimDaEtapa(): ?int
    {
        $fim = $this->torneio?->fimEtapaAtual();

        return $fim ? (int) now()->diffInSeconds($fim, false) : null;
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

    public function legenda(array $linha): string
    {
        return $linha['integrantes']
            ? implode(' & ', array_column($linha['integrantes'], 'nome'))
            : (string) $linha['sub'];
    }
}; ?>

@php
    $torneio = $this->torneio;
    $paginas = 1;

    if ($torneio) {
        $painel = $this->painel;
        $ranking = $painel['ranking'];
        $linhas = $ranking['peso'];
        $porPagina = $this->porPagina($torneio);
        $paginas = max(1, (int) ceil(count($linhas) / $porPagina));
        $maximo = max(1, $linhas[0]['peso_g'] ?? 0);
        // Barras de cada integrante: proporcionais ao maior peso individual do torneio
        $maximoIndividual = max(1, (int) collect($linhas)->flatMap(fn ($l) => array_column($l['integrantes'], 'peso_g'))->max());
        $encerrado = $torneio->isEncerrado();
        $etapa = $torneio->etapaAtual();
        $segundos = $this->segundosAteFimDaEtapa();    }
@endphp

<div class="tv-tela" style="position: fixed; inset: 0; overflow: hidden" wire:poll.10s
    data-paginas="{{ $paginas }}"
    x-data="{
        escala: 1,
        pagina: 0,
        ajustar() { this.escala = Math.min(document.documentElement.clientWidth / 1920, document.documentElement.clientHeight / 1080) },
        init() {
            this.ajustar();
            this.trocaPagina = setInterval(() => { this.pagina = (this.pagina + 1) % Math.max(1, Number(this.$el.dataset.paginas)) }, 15000);
        },
        destroy() { clearInterval(this.trocaPagina) },
    }"
    x-on:resize.window="ajustar()">
    <div class="tv-palco"
        style="position: absolute; left: 50%; top: 50%; transform-origin: center; transform: translate(-50%, -50%) scale(0.5)"
        x-bind:style="{ transform: `translate(-50%, -50%) scale(${escala})` }">
        @if (! $torneio)
            {{-- Nenhum torneio rolando --}}
            <div class="tv-espera" style="grid-row: 1 / -1">
                <img src="{{ asset('images/logo-arnaldao.png') }}" alt="Pesqueiro do Arnaldão" class="tv-logo" />
                <div class="tv-local">Pesqueiro do Arnaldão</div>
                <h1 class="tv-titulo">Aguardando o início do torneio</h1>
                <p>Esta tela começa sozinha assim que o torneio for iniciado.</p>
                <x-parceiros-selo tv />
            </div>
        @else
            {{-- Topo + alerta: o relógio conta no navegador e é corrigido a cada atualização --}}
            <div class="contents"
                wire:key="relogio-{{ $torneio->tempo_atual }}-{{ $torneio->fimEtapaAtual()?->getTimestamp() }}"
                x-data="{
                    s: @js($encerrado ? null : $segundos),
                    fechado: null,
                    init() { this.relogio = setInterval(() => { if (this.s !== null) this.s-- }, 1000) },
                    destroy() { clearInterval(this.relogio) },
                    get aviso() {
                        if (this.s === null) return null;
                        if (this.s <= {{ $this::ALERTA_SEGUNDOS }} && this.s > {{ $this::ALERTA_SEGUNDOS - $this::ALERTA_DURACAO_SEGUNDOS }}) return this.fechado === 'faltam' ? null : 'faltam';
                        if (this.s <= 0 && this.s > -{{ $this::ALERTA_DURACAO_SEGUNDOS }}) return this.fechado === 'fim' ? null : 'fim';
                        return null;
                    },
                    get texto() {
                        const t = Math.max(0, this.s ?? 0);
                        return (t >= 3600 ? Math.floor(t / 3600) + ':' : '') + String(Math.floor(t % 3600 / 60)).padStart(2, '0') + ':' + String(t % 60).padStart(2, '0');
                    },
                }">
                <header class="tv-topo">
                    <div class="tv-topo-marca">
                        <img src="{{ asset('images/logo-arnaldao.png') }}" alt="Pesqueiro do Arnaldão" class="tv-logo" />
                        <div style="min-width: 0">
                            <div class="tv-local">Pesqueiro do Arnaldão</div>
                            <h1 class="tv-titulo">{{ $torneio->nome }}</h1>
                        </div>
                    </div>

                    <x-parceiros-selo tv />

                    <div class="tv-relogio-bloco">
                        @if ($encerrado)
                            <div>
                                <div class="rk-pilula"><span class="rk-ponto rk-ponto-final"></span>Resultado final</div>
                                <div class="tv-etapa">Torneio encerrado às {{ $torneio->encerrado_em?->format('H:i') }}</div>
                            </div>
                        @elseif ($torneio->etapaRodando())
                            <div>
                                <div class="rk-pilula"><span class="rk-ponto"></span>Ao vivo</div>
                                <div class="tv-etapa">Etapa {{ $torneio->tempo_atual }} de {{ $torneio->qtd_tempos }} · início {{ $etapa->iniciada_em->format('H:i') }}</div>
                            </div>
                            <div class="tv-relogio" x-bind:class="{ 'tv-acabando': s <= {{ $this::ALERTA_SEGUNDOS }} }">
                                <small>Termina em</small>
                                <span x-text="texto"></span>
                            </div>
                        @elseif ($torneio->aguardandoEtapa1())
                            <div>
                                <div class="rk-pilula"><span class="rk-ponto rk-ponto-pausa"></span>Aguardando o início</div>
                                <div class="tv-etapa">A Etapa 1 começa em instantes</div>
                            </div>
                        @elseif ($torneio->emIntervalo())
                            <div>
                                <div class="rk-pilula"><span class="rk-ponto rk-ponto-pausa"></span>{{ $torneio->emAlmoco() ? 'Almoço' : 'Intervalo' }}</div>
                                <div class="tv-etapa">Etapa {{ $torneio->tempo_atual }} encerrada · a seguir: Etapa {{ $torneio->proximaEtapa() }}</div>
                            </div>
                        @else
                            <div>
                                <div class="rk-pilula"><span class="rk-ponto rk-ponto-pausa"></span>Pesca encerrada</div>
                                <div class="tv-etapa">Aguardando o resultado oficial</div>
                            </div>
                        @endif
                    </div>
                </header>

                {{-- Alerta de fim de etapa (A4): só visual, nunca para o relógio --}}
                <div class="tv-alerta-linha" x-show="aviso" x-cloak style="display: none">
                    <div class="tv-alerta" x-bind:class="{ 'tv-alerta-fim': aviso === 'fim' }">
                        <div>
                            <span x-show="aviso === 'faltam'">Faltam {{ intdiv($this::ALERTA_SEGUNDOS, 60) }} minutos para o fim da Etapa {{ $torneio->tempo_atual }}</span>
                            <span x-show="aviso === 'fim'">Etapa {{ $torneio->tempo_atual }} encerrada</span>
                            <small x-show="aviso === 'faltam'">O relógio continua correndo normalmente</small>
                            <small x-show="aviso === 'fim'">Os peixes desta etapa ainda podem ser levados para a pesagem</small>
                        </div>
                        <button type="button" x-on:click="fechado = aviso">OK</button>
                    </div>
                </div>
            </div>

            <main class="tv-corpo">
                {{-- Ranking por peso --}}
                <section class="tv-cartao">
                    <div class="tv-cartao-titulo">
                        <h2>Ranking por peso</h2>
                        <span>
                            {{ count($linhas) }} {{ $painel['nomeDosGrupos'] }} · diferença para o colocado de cima
                            @if ($paginas > 1)
                                · <span class="tv-pagina" x-text="'página ' + (pagina + 1) + ' de {{ $paginas }}'"></span>
                            @endif
                        </span>
                    </div>

                    @if (count($linhas) === 0)
                        <p class="rk-vazio">Ninguém inscrito neste torneio.</p>
                    @elseif ($torneio->isEquipe())
                        {{-- Equipes: cabeçalho da equipe e um card colado para cada integrante --}}
                        <ol class="tv-equipes">
                            @foreach ($linhas as $i => $l)
                                @php
                                    $pos = $l['posicao'];
                                    $valor = $l['peso_g'];
                                    $acima = $i > 0 ? $linhas[$i - 1]['peso_g'] : null;
                                    $antes = $painel['posicaoAnterior'][$l['chave']] ?? null;
                                    $mudou = $antes ? $antes - $pos : 0;

                                    if ($valor === 0) {
                                        $diferenca = 'sem peixes';
                                    } elseif ($acima === null) {
                                        $diferenca = 'líder';
                                    } elseif ($acima === $valor) {
                                        $diferenca = 'empatado';
                                    } else {
                                        $diferenca = '−'.$this->kg($acima - $valor);
                                    }
                                @endphp
                                <li wire:key="tv-{{ $l['chave'] }}"
                                    class="tv-equipe {{ $pos <= 3 && $valor > 0 ? 'rk-top-'.$pos : '' }}"
                                    @if ($paginas > 1) x-show="pagina === {{ intdiv($i, $porPagina) }}" @endif>
                                    <div class="tv-equipe-cab">
                                        <span class="rk-medalha {{ $pos <= 3 && $valor > 0 ? 'rk-medalha-'.$pos : '' }}">{{ $pos }}</span>
                                        @if ($mudou > 0)
                                            <span class="rk-seta rk-sobe">▲{{ $mudou }}</span>
                                        @elseif ($mudou < 0)
                                            <span class="rk-seta rk-desce">▼{{ -$mudou }}</span>
                                        @endif
                                        <span class="tv-equipe-nome">{{ $l['nome'] }}</span>
                                        <span class="tv-equipe-total">{{ $this->kg($valor) }} <small>kg</small></span>
                                        <span class="tv-equipe-dif">{{ $diferenca }}</span>
                                    </div>
                                    <div class="tv-membros">
                                        @foreach ($l['integrantes'] as $m)
                                            <div class="tv-membro" wire:key="tv-membro-{{ $m['chave'] }}">
                                                <div class="rk-avatar" aria-hidden="true">
                                                    @if ($m['foto_url'])
                                                        <img src="{{ $m['foto_url'] }}" alt="" />
                                                    @else
                                                        {{ $this->iniciais($m['iniciais_de']) }}
                                                    @endif
                                                </div>
                                                <span class="tv-membro-nome">{{ $m['nome'] }}</span>
                                                <div class="rk-trilho"><div class="rk-barra" style="width: {{ $m['peso_g'] > 0 ? max(3, round($m['peso_g'] / $maximoIndividual * 100)) : 0 }}%"></div></div>
                                                <span class="tv-membro-kg">{{ $this->kg($m['peso_g']) }} <small>kg</small></span>
                                            </div>
                                        @endforeach
                                    </div>
                                </li>
                            @endforeach
                        </ol>
                    @else
                        <ol class="tv-colunas">
                            @foreach ($linhas as $i => $l)
                                @php
                                    $pos = $l['posicao'];
                                    $valor = $l['peso_g'];
                                    $acima = $i > 0 ? $linhas[$i - 1]['peso_g'] : null;
                                    $antes = $painel['posicaoAnterior'][$l['chave']] ?? null;
                                    $mudou = $antes ? $antes - $pos : 0;

                                    if ($valor === 0) {
                                        $diferenca = 'sem peixes';
                                    } elseif ($acima === null) {
                                        $diferenca = 'líder';
                                    } elseif ($acima === $valor) {
                                        $diferenca = 'empatado';
                                    } else {
                                        $diferenca = '−'.$this->kg($acima - $valor);
                                    }
                                @endphp
                                <li wire:key="tv-{{ $l['chave'] }}"
                                    class="tv-item {{ $pos <= 3 && $valor > 0 ? 'rk-top-'.$pos : '' }}"
                                    @if ($paginas > 1) x-show="pagina === {{ intdiv($i, $porPagina) }}" @endif>
                                    <div class="rk-posicao">
                                        <span class="rk-medalha {{ $pos <= 3 && $valor > 0 ? 'rk-medalha-'.$pos : '' }}">{{ $pos }}</span>
                                        @if ($mudou > 0)
                                            <span class="rk-seta rk-sobe">▲{{ $mudou }}</span>
                                        @elseif ($mudou < 0)
                                            <span class="rk-seta rk-desce">▼{{ -$mudou }}</span>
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
                                        <div class="tv-nome">{{ $l['nome'] }}<small>{{ $this->legenda($l) }}</small></div>
                                        <div class="rk-trilho"><div class="rk-barra" style="width: {{ $valor > 0 ? max(3, round($valor / $maximo * 100)) : 0 }}%"></div></div>
                                    </div>
                                    <div class="rk-valor">
                                        <div class="rk-num">{{ $this->kg($valor) }} <span>kg</span></div>
                                        <div class="rk-dif">{{ $diferenca }}</div>
                                    </div>
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </section>

                {{-- Painel lateral --}}
                <aside class="tv-lateral">
                    @if (isset($ranking['maior_peixe'][0]))
                        @php
                            $p = $ranking['maior_peixe'][0];
                        @endphp
                        <div class="tv-destaque tv-destaque-com-foto">
                            <div style="min-width: 0">
                                <div class="rk-rotulo">{{ $encerrado ? 'Maior peixe do torneio' : 'Maior peixe até agora' }}</div>
                                <div class="tv-quem">{{ $p['pescador'] }}</div>
                                <div class="tv-detalhe">{{ collect([$p['peixe'], $p['equipe'], 'Etapa '.$p['etapa']])->filter()->implode(' · ') }}</div>
                                <div class="tv-peso-grande">{{ $this->kg($p['peso_g']) }} <span>kg</span></div>
                            </div>
                            {{-- Foto de quem pescou (ou as iniciais, se não tiver foto) --}}
                            <div class="tv-destaque-foto">
                                @if ($p['pescador_foto_url'])
                                    <img src="{{ $p['pescador_foto_url'] }}" alt="Foto de {{ $p['pescador'] }}" />
                                @else
                                    <span aria-hidden="true">{{ $this->iniciais($p['pescador']) }}</span>
                                @endif
                            </div>
                        </div>
                    @else
                        <div class="tv-destaque">
                            <div class="rk-rotulo">Maior peixe</div>
                            <div class="tv-detalhe">Nenhum peixe pesado ainda</div>
                        </div>
                    @endif

                    <div class="tv-cartao">
                        <div class="tv-subtitulo" style="margin-top: 0">Mais peixes</div>
                        <ol class="tv-mini tv-mini-compacto">
                            @foreach (array_slice($ranking['quantidade'], 0, 3) as $q)
                                <li wire:key="tv-qtd-{{ $q['chave'] }}">
                                    <span class="rk-medalha {{ $q['qtd'] > 0 ? 'rk-medalha-'.$q['posicao'] : '' }}">{{ $q['posicao'] }}</span>
                                    <div style="min-width: 0"><div class="tv-mini-nome">{{ $q['nome'] }}</div></div>
                                    <div class="tv-mini-valor">{{ $q['qtd'] }}</div>
                                </li>
                            @endforeach
                        </ol>

                        {{-- Quanto saiu do lago: cada etapa e o total geral --}}
                        @php
                            $totais = $painel['totais'];
                        @endphp
                        <div class="tv-subtitulo">Total do torneio</div>
                        <table class="tv-totais" style="width: 100%; border-collapse: collapse">
                            <thead>
                                <tr>
                                    <th style="text-align: left">Etapa</th>
                                    <th style="text-align: right">Peso (kg)</th>
                                    <th style="text-align: right">Peixes</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($totais['etapas'] as $numero => $t)
                                    <tr @class(['tv-totais-atual' => ! $encerrado && $numero === (int) $torneio->tempo_atual])>
                                        <td style="text-align: left">Etapa {{ $numero }}</td>
                                        @if ($numero <= (int) $torneio->tempo_atual)
                                            <td style="text-align: right">{{ $this->kg($t['peso_g']) }}</td>
                                            <td style="text-align: right">{{ $t['qtd'] }}</td>
                                        @else
                                            <td style="text-align: right" class="tv-totais-futura">—</td>
                                            <td style="text-align: right" class="tv-totais-futura">—</td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td style="text-align: left">Total geral</td>
                                    <td style="text-align: right">{{ $this->kg($totais['peso_g']) }}</td>
                                    <td style="text-align: right">{{ $totais['qtd'] }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </aside>
            </main>

            {{-- Faixa de baixo: última pesagem (ao vivo) ou campeões (encerrado) --}}
            <footer class="tv-faixa">
                @if ($encerrado)
                    <span class="tv-faixa-tag">Campeões</span>
                    @foreach (array_slice($linhas, 0, 3) as $c)
                        <span>{{ $c['posicao'] }}º {{ $c['nome'] }} <b>{{ $this->kg($c['peso_g']) }} kg</b></span>
                    @endforeach
                @elseif ($painel['ultima'])
                    @php
                        $u = $painel['ultima'];
                    @endphp
                    <span class="tv-faixa-tag">Última pesagem</span>
                    <span>
                        {{ $u->inscricao->pescador->nome_exibicao }}{{ $u->inscricao->equipe ? ' ('.$u->inscricao->equipe->nome.')' : '' }}
                        · {{ $u->peixe?->nome ?? 'Peixe' }} <b>{{ $this->kg($u->peso_gramas) }} kg</b>
                    </span>
                    <span class="tv-faixa-hora">{{ $u->created_at->format('H:i') }}{{ $u->raia ? ' · Raia '.$u->raia : '' }}</span>
                @else
                    <span class="tv-faixa-tag">Pesagem</span>
                    <span>Nenhum peixe pesado ainda. Boa pescaria!</span>
                @endif
            </footer>
        @endif
    </div>
</div>
