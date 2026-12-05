<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Envio;

/**
 * Situação de um envio ao Conta Azul (um lançamento do sistema de origem).
 *
 * - `PENDENTE`: ainda não foi (ou pode ir de novo com segurança: nada foi criado lá).
 * - `ENVIANDO`: gravado ANTES do POST. Se o processo cair aqui, o lançamento pode existir lá: vale
 *   como `VERIFICAR`.
 * - `LANCADO`: criado no Conta Azul, em aberto.
 * - `BAIXADO`: criado e quitado.
 * - `BLOQUEADO`: a aplicação não tem como montar o lançamento (ex.: falta de-para). Não vai.
 * - `ERRO`: o Conta Azul recusou (400 e parecidos). Só vai de novo depois de corrigir a causa.
 * - `VERIFICAR`: o POST pode ter sido processado (queda de rede, 5xx). Conferir antes de repetir.
 * - `PERDIDO`: cancelado do nosso lado, a parcela foi marcada como perda (sai do "a receber").
 * - `ACAO_MANUAL`: o Orquestrador não decide sozinho (duplicata lá, lançamento apagado lá).
 */
enum SituacaoEnvio: string
{
    case PENDENTE = 'pendente';
    case ENVIANDO = 'enviando';
    case LANCADO = 'lancado';
    case BAIXADO = 'baixado';
    case BLOQUEADO = 'bloqueado';
    case ERRO = 'erro';
    case VERIFICAR = 'verificar';
    case PERDIDO = 'perdido';
    case ACAO_MANUAL = 'acao_manual';

    /** O lançamento pode existir no Conta Azul sem que o registro saiba o id. */
    public function exigeConferencia(): bool
    {
        return $this === self::ENVIANDO || $this === self::VERIFICAR;
    }
}
