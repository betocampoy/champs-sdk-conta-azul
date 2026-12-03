<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

/**
 * Filtro da busca de contas a receber/pagar. O período de vencimento é obrigatório na API.
 *
 * Os filtros de lista (status, ids) vão como parâmetro repetido (`status=A&status=B`): a
 * documentação não mostra o formato; funcionou na conta de desenvolvimento em 2026-12-03.
 */
final class FiltroParcelas
{
    /**
     * @param list<string> $status         ex.: EM_ABERTO, RECEBIDO, ATRASADO
     * @param list<string> $contasFinanceiras ids
     * @param list<string> $categorias     ids
     * @param list<string> $centrosCusto   ids
     */
    public function __construct(
        public readonly \DateTimeInterface $vencimentoDe,
        public readonly \DateTimeInterface $vencimentoAte,
        public readonly int $pagina = 1,
        public readonly int $tamanhoPagina = 50,
        public readonly array $status = [],
        public readonly ?\DateTimeInterface $competenciaDe = null,
        public readonly ?\DateTimeInterface $competenciaAte = null,
        public readonly ?\DateTimeInterface $pagamentoDe = null,
        public readonly ?\DateTimeInterface $pagamentoAte = null,
        public readonly ?string $descricao = null,
        public readonly array $contasFinanceiras = [],
        public readonly array $categorias = [],
        public readonly array $centrosCusto = [],
    ) {
        if ($vencimentoDe > $vencimentoAte) {
            throw new \InvalidArgumentException('Vencimento inicial depois do final.');
        }
        if ($pagina < 1 || $tamanhoPagina < 1) {
            throw new \InvalidArgumentException('Página e tamanho começam em 1.');
        }
    }

    /** @return array<string, scalar|list<string>> */
    public function toQuery(): array
    {
        $query = [
            'pagina' => $this->pagina,
            'tamanho_pagina' => $this->tamanhoPagina,
            'data_vencimento_de' => $this->vencimentoDe->format('Y-m-d'),
            'data_vencimento_ate' => $this->vencimentoAte->format('Y-m-d'),
        ];
        foreach ([
            'data_competencia_de' => $this->competenciaDe,
            'data_competencia_ate' => $this->competenciaAte,
            'data_pagamento_de' => $this->pagamentoDe,
            'data_pagamento_ate' => $this->pagamentoAte,
        ] as $campo => $data) {
            if ($data !== null) {
                $query[$campo] = $data->format('Y-m-d');
            }
        }
        if ($this->descricao !== null && $this->descricao !== '') {
            $query['descricao'] = $this->descricao;
        }
        foreach (['status' => $this->status, 'ids_contas_financeiras' => $this->contasFinanceiras, 'ids_categorias' => $this->categorias, 'ids_centros_de_custo' => $this->centrosCusto] as $campo => $lista) {
            if ($lista !== []) {
                $query[$campo] = array_values($lista);
            }
        }

        return $query;
    }
}
