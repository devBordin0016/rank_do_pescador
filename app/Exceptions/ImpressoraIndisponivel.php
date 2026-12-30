<?php

namespace App\Exceptions;

use Exception;

/**
 * Não deu para entregar o comprovante à impressora (compartilhamento fora do ar, impressora
 * desinstalada...). Nada chegou a ser impresso, então é seguro tentar de novo.
 */
class ImpressoraIndisponivel extends Exception
{
    //
}
