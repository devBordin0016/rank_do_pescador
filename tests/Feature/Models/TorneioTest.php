<?php

use App\Models\Torneio;

use function Pest\Laravel\travelTo;

it('starts the stage at the click time and ends it after the stage duration', function () {
    $torneio = Torneio::factory()->emAndamento()->create(['duracao_tempo_min' => 100]);
    travelTo('2026-12-19 08:20:00');

    $erro = $torneio->iniciarEtapa(1);

    expect($erro)->toBeNull()
        ->and($torneio->tempo_atual)->toBe(1)
        ->and($torneio->etapaRodando())->toBeTrue()
        ->and($torneio->etapaAtual()->iniciada_em->format('H:i'))->toBe('08:20')
        ->and($torneio->fimEtapaAtual()->format('H:i'))->toBe('10:00');
});

it('ignores a second click on the same stage instead of skipping a stage', function () {
    $torneio = Torneio::factory()->emAndamento()->create();
    travelTo('2026-12-19 08:00:00');
    $torneio->iniciarEtapa(1);
    travelTo('2026-12-19 10:00:00');
    $torneio->iniciarEtapa(2);

    $erro = $torneio->iniciarEtapa(2);

    expect($erro)->toBe('A Etapa 2 já foi iniciada.')
        ->and($torneio->tempo_atual)->toBe(2)
        ->and($torneio->etapas()->count())->toBe(2);
});

it('refuses to start the next stage while the current one is still running', function () {
    $torneio = Torneio::factory()->emAndamento()->create(['duracao_tempo_min' => 100]);
    travelTo('2026-12-19 08:00:00');
    $torneio->iniciarEtapa(1);
    travelTo('2026-12-19 09:00:00');

    $erro = $torneio->iniciarEtapa(2);

    expect($erro)->toBe('A Etapa 1 ainda está rodando. Encerre-a antes de iniciar a próxima.')
        ->and($torneio->tempo_atual)->toBe(1);
});

it('enters the lunch break when the stage before lunch ends', function () {
    $torneio = Torneio::factory()->emAndamento()->comAlmoco(aposEtapa: 2)->create(['duracao_tempo_min' => 100]);
    travelTo('2026-12-19 08:00:00');
    $torneio->iniciarEtapa(1);
    travelTo('2026-12-19 09:50:00');
    $torneio->iniciarEtapa(2);

    travelTo('2026-12-19 11:31:00');

    expect($torneio->emIntervalo())->toBeTrue()
        ->and($torneio->emAlmoco())->toBeTrue()
        ->and($torneio->proximaEtapa())->toBe(3);
});

it('treats the break after a stage without lunch as a regular interval', function () {
    $torneio = Torneio::factory()->emAndamento()->comAlmoco(aposEtapa: 2)->create(['duracao_tempo_min' => 100]);
    travelTo('2026-12-19 08:00:00');
    $torneio->iniciarEtapa(1);

    travelTo('2026-12-19 09:41:00');

    expect($torneio->emIntervalo())->toBeTrue()
        ->and($torneio->emAlmoco())->toBeFalse();
});

it('extends the running stage by the given minutes', function () {
    $torneio = Torneio::factory()->emAndamento()->create(['duracao_tempo_min' => 100]);
    travelTo('2026-12-19 08:00:00');
    $torneio->iniciarEtapa(1);

    $erro = $torneio->prorrogarEtapa(10);

    expect($erro)->toBeNull()
        ->and($torneio->fimEtapaAtual()->format('H:i'))->toBe('09:50');
});

it('does not extend a stage that already ended', function () {
    $torneio = Torneio::factory()->emAndamento()->create(['duracao_tempo_min' => 100]);
    travelTo('2026-12-19 08:00:00');
    $torneio->iniciarEtapa(1);
    travelTo('2026-12-19 09:45:00');

    $erro = $torneio->prorrogarEtapa(5);

    expect($erro)->toBe('Nenhuma etapa está rodando agora.')
        ->and($torneio->fimEtapaAtual()->format('H:i'))->toBe('09:40');
});

it('ends the running stage immediately when the organizer whistles early', function () {
    $torneio = Torneio::factory()->emAndamento()->create(['duracao_tempo_min' => 100]);
    travelTo('2026-12-19 08:00:00');
    $torneio->iniciarEtapa(1);
    travelTo('2026-12-19 09:30:00');

    $erro = $torneio->encerrarEtapaAgora();

    expect($erro)->toBeNull()
        ->and($torneio->fimEtapaAtual()->format('H:i'))->toBe('09:30')
        ->and($torneio->emIntervalo())->toBeTrue();
});

it('corrects the real start and end times of the current stage', function () {
    $torneio = Torneio::factory()->emAndamento()->create(['duracao_tempo_min' => 100]);
    travelTo('2026-12-19 08:23:00');
    $torneio->iniciarEtapa(1);

    $erro = $torneio->ajustarHorariosEtapa(now()->setTime(8, 20), now()->setTime(10, 0));

    expect($erro)->toBeNull()
        ->and($torneio->etapaAtual()->iniciada_em->format('H:i'))->toBe('08:20')
        ->and($torneio->fimEtapaAtual()->format('H:i'))->toBe('10:00');
});

it('rejects a corrected start before the previous stage ended', function () {
    $torneio = Torneio::factory()->emAndamento()->create(['duracao_tempo_min' => 100]);
    travelTo('2026-12-19 08:00:00');
    $torneio->iniciarEtapa(1);
    travelTo('2026-12-19 09:50:00');
    $torneio->iniciarEtapa(2);

    $erro = $torneio->ajustarHorariosEtapa(now()->setTime(9, 30), now()->setTime(11, 30));

    expect($erro)->toBe('O início não pode ser antes do término da Etapa 1 (09:40).')
        ->and($torneio->etapaAtual()->iniciada_em->format('H:i'))->toBe('09:50');
});

it('rejects a corrected end that is not after the start', function () {
    $torneio = Torneio::factory()->emAndamento()->create();
    travelTo('2026-12-19 08:20:00');
    $torneio->iniciarEtapa(1);

    $erro = $torneio->ajustarHorariosEtapa(now()->setTime(8, 20), now()->setTime(8, 20));

    expect($erro)->toBe('O término precisa ser depois do início.');
});

it('marks all stages as finished after the last stage ends', function () {
    $torneio = Torneio::factory()->emAndamento()->create(['qtd_tempos' => 1, 'duracao_tempo_min' => 100]);
    travelTo('2026-12-19 08:00:00');
    $torneio->iniciarEtapa(1);

    travelTo('2026-12-19 09:41:00');

    expect($torneio->etapasEncerradas())->toBeTrue()
        ->and($torneio->proximaEtapa())->toBeNull()
        ->and($torneio->emIntervalo())->toBeFalse();
});

it('includes the lunch break in the forecast of stage times', function () {
    $tempos = Torneio::calcularTempos('08:00', 4, 100, 2, 70);

    expect($tempos)->toBe([
        ['numero' => 1, 'inicio' => '08:00', 'fim' => '09:40', 'almoco_depois' => false],
        ['numero' => 2, 'inicio' => '09:40', 'fim' => '11:20', 'almoco_depois' => true],
        ['numero' => 3, 'inicio' => '12:30', 'fim' => '14:10', 'almoco_depois' => false],
        ['numero' => 4, 'inicio' => '14:10', 'fim' => '15:50', 'almoco_depois' => false],
    ]);
});
