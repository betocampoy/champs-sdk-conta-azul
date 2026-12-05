<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Envio;

/**
 * O registro, NA APLICAÇÃO, de um lançamento que vai (ou foi) para o Conta Azul. Normalmente uma
 * entidade com chave única pela origem (ex.: UNIQUE(origem, origem_id)): é essa unicidade, e não a
 * API, que impede a duplicata.
 *
 * O Orquestrador só muda o registro por estes métodos e chama {@see GravadorEnvioInterface::gravar()}
 * logo depois de cada mudança.
 */
interface RegistroEnvioInterface
{
    /**
     * A `referencia_externa` do lançamento, única na aplicação (ex.: "fatura-123"). É por ela que o
     * Orquestrador reconhece o próprio lançamento quando a resposta da criação se perdeu.
     */
    public function getReferenciaExterna(): string;

    public function getSituacao(): SituacaoEnvio;

    public function getLancamentoId(): ?string;

    public function getParcelaId(): ?string;

    public function getBaixaId(): ?string;

    /** Quando foi o último `marcarEnviando()`; null se nunca foi. */
    public function getUltimoEnvioEm(): ?\DateTimeImmutable;

    /** Situação ENVIANDO e a hora do envio. Gravado antes do POST. */
    public function marcarEnviando(\DateTimeImmutable $em): void;

    /** Ids do Conta Azul. `$baixaId` null = sem baixa (inclusive depois de excluí-la). */
    public function registrarRemoto(?string $lancamentoId, ?string $parcelaId, ?string $baixaId): void;

    /**
     * Nova situação. `$erro` null limpa o último erro; com texto, é o motivo para o usuário (e a
     * aplicação pode contar a tentativa).
     */
    public function mudarSituacao(SituacaoEnvio $situacao, ?string $erro = null): void;
}
