<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Envio;

use BetoCampoy\Champs\ContaAzulSdk\Dto\NovoLancamento;
use BetoCampoy\Champs\ContaAzulSdk\Enum\TipoLancamento;

/**
 * Como achar no Conta Azul um lançamento cuja resposta da criação se perdeu. A API não filtra pela
 * referência externa: busca pelo vencimento (obrigatório na busca) e pelo valor da parcela, e
 * confere a referência de cada candidata lendo a parcela.
 */
final class CriterioBusca
{
    public function __construct(
        public readonly TipoLancamento $tipo,
        public readonly \DateTimeImmutable $vencimento,
        public readonly int $centavos,
    ) {}

    /** A primeira parcela do lançamento (à vista tem só ela). */
    public static function doLancamento(NovoLancamento $lancamento): self
    {
        $parcela = $lancamento->parcelas[0];

        return new self($lancamento->tipo, \DateTimeImmutable::createFromInterface($parcela->vencimento), $parcela->centavos);
    }
}
