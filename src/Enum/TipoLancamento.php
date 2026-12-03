<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Enum;

/** Conta a receber (receita) ou a pagar (despesa). Decide o endpoint e o campo da pessoa. */
enum TipoLancamento: string
{
    case RECEITA = 'RECEITA';
    case DESPESA = 'DESPESA';

    /** Campo da pessoa no corpo do POST. */
    public function campoPessoa(): string
    {
        return $this === self::RECEITA ? 'id_cliente' : 'id_fornecedor';
    }

    public function caminho(): string
    {
        return $this === self::RECEITA ? 'contas-a-receber' : 'contas-a-pagar';
    }
}
