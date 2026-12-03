<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Enum;

/** `perfis[].tipo_perfil` da pessoa. */
enum TipoPerfil: string
{
    case CLIENTE = 'Cliente';
    case FORNECEDOR = 'Fornecedor';
    case TRANSPORTADORA = 'Transportadora';
}
