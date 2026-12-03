<?php

/**
 * Teste manual na CONTA DE DESENVOLVIMENTO do Conta Azul (fase 0). Nunca aponte para uma empresa
 * real: o passo `lancamento` cria dados que a API não deixa apagar.
 *
 * Variáveis de ambiente: CONTA_AZUL_CLIENT_ID, CONTA_AZUL_CLIENT_SECRET, CONTA_AZUL_REDIRECT_URI
 * (idêntica à cadastrada no app).
 *
 *   php examples/testar_conta_dev.php autorizar            # imprime a URL; abra e autorize
 *   php examples/testar_conta_dev.php trocar <code>        # code do callback (vale 3 minutos)
 *   php examples/testar_conta_dev.php conectada            # empresa conectada
 *   php examples/testar_conta_dev.php catalogos            # contas, categorias, centros de custo
 *   php examples/testar_conta_dev.php lancamento <conta> <categoria> <pessoa>
 *       # cria uma receita de R$ 1,00 com referencia_externa, lê a parcela (codigo_referencia?),
 *       # baixa, desfaz a baixa e marca a perda: responde as dúvidas da fase 0 do plano.
 *
 * Os tokens ficam em examples/output/tokens.json (fora do git). São segredo: apague ao terminar.
 */

declare(strict_types=1);

use BetoCampoy\Champs\ContaAzulSdk\Auth\ContaAzulOAuth;
use BetoCampoy\Champs\ContaAzulSdk\Auth\Tokens;
use BetoCampoy\Champs\ContaAzulSdk\ContaAzulClient;
use BetoCampoy\Champs\ContaAzulSdk\Contracts\TokenStoreInterface;
use BetoCampoy\Champs\ContaAzulSdk\Dto\AlteracaoParcela;
use BetoCampoy\Champs\ContaAzulSdk\Dto\NovaBaixa;
use BetoCampoy\Champs\ContaAzulSdk\Dto\NovoLancamento;
use BetoCampoy\Champs\ContaAzulSdk\Dto\Rateio;
use BetoCampoy\Champs\ContaAzulSdk\Enum\MetodoPagamento;
use BetoCampoy\Champs\ContaAzulSdk\Enum\TipoLancamento;

require __DIR__ . '/../vendor/autoload.php';

/** Store num arquivo, com flock: o mínimo para um teste local respeitar o contrato da trava. */
final class ArquivoTokenStore implements TokenStoreInterface
{
    public function __construct(private readonly string $arquivo) {}

    public function get(string $conexao): ?Tokens
    {
        $dados = is_file($this->arquivo) ? json_decode((string) file_get_contents($this->arquivo), true) : null;

        return is_array($dados[$conexao] ?? null) ? Tokens::fromArray($dados[$conexao]) : null;
    }

    public function atualizar(string $conexao, \Closure $operacao): Tokens
    {
        @mkdir(dirname($this->arquivo), 0700, true);
        $handle = fopen($this->arquivo, 'c+');
        flock($handle, LOCK_EX);
        try {
            $dados = json_decode((string) stream_get_contents($handle), true) ?: [];
            $novo = $operacao(is_array($dados[$conexao] ?? null) ? Tokens::fromArray($dados[$conexao]) : null);
            $dados[$conexao] = $novo->toArray();
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($dados, JSON_PRETTY_PRINT));

            return $novo;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function remover(string $conexao): void
    {
        $this->atualizar($conexao, static fn () => new Tokens('', '', 0, 0));
    }
}

$env = static fn (string $nome): string => getenv($nome) ?: throw new RuntimeException("Defina {$nome}.");
$oauth = new ContaAzulOAuth($env('CONTA_AZUL_CLIENT_ID'), $env('CONTA_AZUL_CLIENT_SECRET'), $env('CONTA_AZUL_REDIRECT_URI'));
$store = new ArquivoTokenStore(__DIR__ . '/output/tokens.json');
$conta = ContaAzulClient::create($oauth, $store, 'dev');
$args = array_slice($argv, 1);

switch ($args[0] ?? '') {
    case 'autorizar':
        echo $oauth->urlAutorizacao(ContaAzulOAuth::novoState()), PHP_EOL;
        break;

    case 'trocar':
        $tokens = $oauth->trocarCodigo($args[1] ?? '');
        $store->atualizar('dev', static fn () => $tokens);
        echo 'Tokens gravados. Access token vale até ', date('H:i:s', $tokens->expiresAt), PHP_EOL;
        break;

    case 'conectada':
        print_r($conta->contaConectada());
        break;

    case 'catalogos':
        foreach ($conta->contasFinanceiras()->itens as $c) {
            echo "conta     {$c->id}  {$c->tipo}  {$c->nome}", PHP_EOL;
        }
        foreach ($conta->categorias()->itens as $c) {
            echo "categoria {$c->id}  {$c->tipo}  {$c->nome}", PHP_EOL;
        }
        foreach ($conta->centrosDeCusto()->itens as $c) {
            echo "centro    {$c->id}  {$c->nome}", PHP_EOL;
        }
        foreach ($conta->pessoas(tamanhoPagina: 10)->itens as $p) {
            echo "pessoa    {$p->id}  {$p->nome}", PHP_EOL;
        }
        break;

    case 'lancamento':
        [$contaId, $categoriaId, $pessoaId] = [$args[1] ?? '', $args[2] ?? '', $args[3] ?? ''];
        $hoje = new DateTimeImmutable('today');
        $referencia = 'teste-' . date('YmdHis');
        $criado = $conta->criarLancamento(NovoLancamento::aVista(TipoLancamento::RECEITA, 'Teste SDK', $hoje, $hoje, $contaId, $pessoaId, [new Rateio($categoriaId, '1.00')], MetodoPagamento::DINHEIRO, 'Teste do champs-sdk-conta-azul', $referencia));
        $parcelaId = $criado->parcela()->id;
        echo "1. Criado: evento {$criado->id}, parcela {$parcelaId}", PHP_EOL;

        $parcela = $conta->parcela($parcelaId);
        echo "2. codigo_referencia = ", var_export($parcela->codigoReferencia, true), " (enviado: {$referencia})", PHP_EOL;

        $baixa = $conta->baixar($parcelaId, new NovaBaixa($hoje, $contaId, '1.00', MetodoPagamento::DINHEIRO, juros: '0.10', nsu: $referencia));
        $parcela = $conta->parcela($parcelaId);
        echo "3. Baixa {$baixa->id} com 1,00 + 0,10 de juros: status {$parcela->status}, pago {$parcela->valorPago}", PHP_EOL;

        $conta->excluirBaixa($baixa->id);
        $parcela = $conta->parcela($parcelaId);
        echo "4. Baixa excluída: status {$parcela->status}", PHP_EOL;

        $parcela = $conta->alterarParcela($parcelaId, AlteracaoParcela::perda($parcela->versao, $hoje, '1.00'));
        echo "5. Perda marcada: status {$parcela->status}", PHP_EOL;
        break;

    default:
        echo 'Uso: veja o comentário no topo deste arquivo.', PHP_EOL;
}
