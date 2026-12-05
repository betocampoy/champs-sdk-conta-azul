<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Testing;

use BetoCampoy\Champs\ContaAzulSdk\Envio\GravadorEnvioInterface;
use BetoCampoy\Champs\ContaAzulSdk\Envio\RegistroEnvioInterface;
use BetoCampoy\Champs\ContaAzulSdk\Envio\SituacaoEnvio;

/**
 * Registro de envio em memória, para testes. Também serve de gravador: guarda o histórico de
 * situações gravadas (`$gravadas`), para conferir que ENVIANDO foi gravado antes do POST.
 */
final class RegistroEnvioEmMemoria implements RegistroEnvioInterface, GravadorEnvioInterface
{
    public SituacaoEnvio $situacao = SituacaoEnvio::PENDENTE;
    public ?string $lancamentoId = null;
    public ?string $parcelaId = null;
    public ?string $baixaId = null;
    public ?\DateTimeImmutable $ultimoEnvioEm = null;
    public ?string $erro = null;
    public int $tentativas = 0;
    /** @var list<string> situação a cada gravação */
    public array $gravadas = [];

    public function __construct(private readonly string $referenciaExterna)
    {
    }

    public function getReferenciaExterna(): string
    {
        return $this->referenciaExterna;
    }

    public function getSituacao(): SituacaoEnvio
    {
        return $this->situacao;
    }

    public function getLancamentoId(): ?string
    {
        return $this->lancamentoId;
    }

    public function getParcelaId(): ?string
    {
        return $this->parcelaId;
    }

    public function getBaixaId(): ?string
    {
        return $this->baixaId;
    }

    public function getUltimoEnvioEm(): ?\DateTimeImmutable
    {
        return $this->ultimoEnvioEm;
    }

    public function marcarEnviando(\DateTimeImmutable $em): void
    {
        $this->situacao = SituacaoEnvio::ENVIANDO;
        $this->ultimoEnvioEm = $em;
        ++$this->tentativas;
    }

    public function registrarRemoto(?string $lancamentoId, ?string $parcelaId, ?string $baixaId): void
    {
        $this->lancamentoId = $lancamentoId;
        $this->parcelaId = $parcelaId;
        $this->baixaId = $baixaId;
    }

    public function mudarSituacao(SituacaoEnvio $situacao, ?string $erro = null): void
    {
        $this->situacao = $situacao;
        $this->erro = $erro;
    }

    public function gravar(RegistroEnvioInterface $registro): void
    {
        $this->gravadas[] = $registro->getSituacao()->value;
    }
}
