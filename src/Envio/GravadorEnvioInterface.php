<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Envio;

/**
 * Grava o registro de verdade (ex.: `$em->flush()`), na hora. O Orquestrador chama depois de cada
 * mudança, e em especial ENTRE `marcarEnviando()` e o POST: se o processo cair durante o POST, o
 * registro já diz "enviando" e o próximo passo confere antes de criar de novo.
 */
interface GravadorEnvioInterface
{
    public function gravar(RegistroEnvioInterface $registro): void;
}
