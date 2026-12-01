<?php

namespace App\Concerns;

use App\Support\Ranking;

/**
 * Para models que mudam o ranking (pesagens, inscrições, prêmios, etapas, equipes, torneio):
 * ao gravar ou apagar, o ranking guardado em cache daquele torneio é descartado na hora,
 * e a próxima tela que pedir já vê o número novo.
 */
trait InvalidaRanking
{
    protected static function bootInvalidaRanking(): void
    {
        static::saved(fn (self $model) => Ranking::invalidar($model->torneioIdDoRanking()));
        static::deleted(fn (self $model) => Ranking::invalidar($model->torneioIdDoRanking()));
    }

    /** De qual torneio é este registro */
    public function torneioIdDoRanking(): ?int
    {
        return $this->torneio_id;
    }
}
