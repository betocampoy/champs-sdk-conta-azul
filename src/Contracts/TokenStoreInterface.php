<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Contracts;

use BetoCampoy\Champs\ContaAzulSdk\Auth\Tokens;

/**
 * Onde ficam os tokens de cada conexão (uma autorização de uma empresa do Conta Azul).
 *
 * Por que a trava é parte do contrato: o Conta Azul ROTACIONA o refresh token. Cada renovação
 * devolve um refresh token novo e invalida o anterior. Se dois processos renovarem ao mesmo tempo
 * com o mesmo refresh token, um deles recebe `invalid_refresh_token` e, pior, o token que ficar
 * gravado pode ser o que já morreu: a conexão se perde e só volta com o usuário autorizando de
 * novo. Por isso toda renovação passa por {@see atualizar()}, com exclusão mútua por conexão.
 *
 * Implementações:
 * - `InMemoryTokenStore` (do SDK): testes e comandos de um processo só.
 * - Na aplicação: tabela com `SELECT ... FOR UPDATE` (Doctrine `PESSIMISTIC_WRITE`) dentro de uma
 *   transação, gravando o resultado antes do commit. O conteúdo é segredo: guarde cifrado.
 *
 * Não use um cache comum (PSR-6) como store: o refresh token vale até 2 anos e não pode sumir
 * num `cache:clear`.
 */
interface TokenStoreInterface
{
    /** Leitura sem trava (o caminho rápido: token de acesso ainda válido). */
    public function get(string $conexao): ?Tokens;

    /**
     * Executa `$operacao` com exclusão mútua para `$conexao` e grava o que ela devolver, antes de
     * liberar a trava. `$operacao` recebe o token RELIDO dentro da trava: outro processo pode ter
     * acabado de renovar, e aí não há o que fazer.
     *
     * Se `$operacao` lançar exceção, nada é gravado e a exceção sobe.
     *
     * @param \Closure(?Tokens): Tokens $operacao
     */
    public function atualizar(string $conexao, \Closure $operacao): Tokens;

    /** Esquece a conexão (desconectar, ou o Conta Azul revogou). */
    public function remover(string $conexao): void;
}
