<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Support;

use BetoCampoy\Champs\ContaAzulSdk\Dto\Pagina;

/**
 * Percorre todas as páginas de uma listagem.
 *
 * ```php
 * foreach (Paginacao::todos(fn (int $p) => $conta->categorias(pagina: $p)) as $categoria) { ... }
 * ```
 *
 * Cada página é uma chamada: listagens grandes gastam o limite (600 por minuto por conexão).
 */
final class Paginacao
{
    private function __construct() {}

    /**
     * @template T
     * @param \Closure(int): Pagina<T> $buscar
     * @return \Generator<int, T> chaves sequenciais (seguro para iterator_to_array)
     */
    public static function todos(\Closure $buscar, int $maximoPaginas = 100): \Generator
    {
        for ($numero = 1; $numero <= $maximoPaginas; ++$numero) {
            $pagina = $buscar($numero);
            foreach ($pagina->itens as $item) {
                yield $item;
            }
            if ($pagina->itens === [] || !$pagina->temProxima()) {
                return;
            }
        }
    }
}
