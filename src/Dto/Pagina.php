<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

/**
 * Uma página de uma listagem. As listagens do Conta Azul não são uniformes (`itens`/`itens_totais`
 * nas financeiras, `items` no centro de custo, `items`/`totalItems` em pessoas): o client normaliza.
 *
 * @template T
 */
final class Pagina
{
    /** @param list<T> $itens */
    public function __construct(
        public readonly array $itens,
        public readonly int $total,
        public readonly int $pagina,
        public readonly int $tamanhoPagina,
    ) {}

    public function temProxima(): bool
    {
        return $this->pagina * $this->tamanhoPagina < $this->total;
    }
}
