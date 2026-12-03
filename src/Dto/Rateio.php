<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Support\Valor;

/**
 * Parte do lançamento numa categoria, com o rateio opcional por centro de custo.
 *
 * Regras do Conta Azul conferidas aqui, antes de chamar a API: valor maior que zero, centros de
 * custo sem repetição, soma dos centros não passa do valor da categoria. Categoria repetida no
 * mesmo lançamento também é recusada lá: use {@see agrupar()}.
 */
final class Rateio
{
    public readonly int $centavos;

    /** @param list<RateioCentroCusto> $centrosCusto */
    public function __construct(
        public readonly string $categoriaId,
        string $valor,
        public readonly array $centrosCusto = [],
    ) {
        if ($categoriaId === '') {
            throw new \InvalidArgumentException('Rateio sem categoria.');
        }
        $this->centavos = Valor::centavos($valor, 'Valor da categoria', permitirZero: false);

        $ids = array_map(static fn (RateioCentroCusto $c) => $c->centroCustoId, $centrosCusto);
        if (count($ids) !== count(array_unique($ids))) {
            throw new \InvalidArgumentException('Centro de custo repetido no rateio da categoria ' . $categoriaId . '.');
        }
        $soma = array_sum(array_map(static fn (RateioCentroCusto $c) => $c->centavos, $centrosCusto));
        if ($soma > $this->centavos) {
            throw new \InvalidArgumentException(sprintf('Centros de custo (%s) passam do valor da categoria (%s).', Valor::decimal($soma), Valor::decimal($this->centavos)));
        }
    }

    /** Categoria inteira num centro de custo só (o caso comum). */
    public static function comCentro(string $categoriaId, string $valor, ?string $centroCustoId): self
    {
        return new self($categoriaId, $valor, $centroCustoId === null || $centroCustoId === '' ? [] : [new RateioCentroCusto($centroCustoId, $valor)]);
    }

    /**
     * Junta as partes da mesma categoria (somando valores e, dentro dela, os mesmos centros de
     * custo). Ex.: dois itens de venda na mesma categoria viram uma linha só, como a API exige.
     *
     * @param list<self> $rateios
     * @return list<self>
     */
    public static function agrupar(array $rateios): array
    {
        /** @var array<string, array{centavos:int, centros:array<string,int>}> $grupos */
        $grupos = [];
        foreach ($rateios as $rateio) {
            $grupo = $grupos[$rateio->categoriaId] ?? ['centavos' => 0, 'centros' => []];
            $grupo['centavos'] += $rateio->centavos;
            foreach ($rateio->centrosCusto as $centro) {
                $grupo['centros'][$centro->centroCustoId] = ($grupo['centros'][$centro->centroCustoId] ?? 0) + $centro->centavos;
            }
            $grupos[$rateio->categoriaId] = $grupo;
        }

        $resultado = [];
        foreach ($grupos as $categoriaId => $grupo) {
            $centros = [];
            foreach ($grupo['centros'] as $centroId => $centavos) {
                $centros[] = new RateioCentroCusto((string) $centroId, Valor::decimal($centavos));
            }
            $resultado[] = new self((string) $categoriaId, Valor::decimal($grupo['centavos']), $centros);
        }

        return $resultado;
    }

    public function valor(): string
    {
        return Valor::decimal($this->centavos);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $corpo = ['id_categoria' => $this->categoriaId, 'valor' => Valor::paraApi($this->centavos)];
        if ($this->centrosCusto !== []) {
            $corpo['rateio_centro_custo'] = array_map(static fn (RateioCentroCusto $c) => $c->toArray(), $this->centrosCusto);
        }

        return $corpo;
    }
}
