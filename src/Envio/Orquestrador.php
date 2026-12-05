<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Envio;

use BetoCampoy\Champs\ContaAzulSdk\ContaAzulInterface;
use BetoCampoy\Champs\ContaAzulSdk\Dto\AlteracaoParcela;
use BetoCampoy\Champs\ContaAzulSdk\Dto\FiltroParcelas;
use BetoCampoy\Champs\ContaAzulSdk\Dto\NovaBaixa;
use BetoCampoy\Champs\ContaAzulSdk\Dto\NovoLancamento;
use BetoCampoy\Champs\ContaAzulSdk\Dto\Parcela;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ApiException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\AuthenticationException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ContaAzulException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\NotFoundException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\RateLimitException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\TransportException;
use BetoCampoy\Champs\ContaAzulSdk\Support\Paginacao;
use BetoCampoy\Champs\ContaAzulSdk\Support\Valor;

/**
 * Leva um lançamento ao Conta Azul sem duplicar, com a situação sempre gravada na aplicação
 * ({@see RegistroEnvioInterface}). A aplicação decide O QUE mandar; o Orquestrador decide COMO, com
 * as regras que a API exige (ela não tem idempotência):
 *
 * - criar: grava ENVIANDO antes do POST; queda de rede ou 5xx → VERIFICAR, nunca reenvio às cegas;
 *   VERIFICAR/ENVIANDO conferem pela busca + `codigo_referencia` antes de criar de novo;
 * - baixar, alterar e cancelar leem a parcela antes: uma baixa cuja resposta se perdeu é
 *   reconhecida na próxima vez, sem segunda baixa;
 * - 400 (e outros 4xx) → ERRO, com a mensagem do Conta Azul;
 * - 404 numa parcela que já existia → ACAO_MANUAL (apagada lá);
 * - 429, 401 persistente e conexão caída: o pedido não foi processado. O registro volta para onde
 *   estava (com o motivo) e a exceção SOBE: a rotina para esta conexão (no 429, até
 *   `getRetryAfter()`; na reautorização, até o usuário reconectar). O SDK não dorme.
 *
 * Cada método devolve a situação em que o registro ficou.
 */
final class Orquestrador
{
    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $agora;

    /**
     * @param int $carenciaSegundos depois de um envio incerto, quanto tempo esperar antes de concluir
     *                              que "não está na busca" quer dizer "não foi criado"
     */
    public function __construct(
        private readonly ContaAzulInterface $conta,
        private readonly GravadorEnvioInterface $gravador,
        private readonly int $carenciaSegundos = 600,
        ?\Closure $agora = null,
    ) {
        $this->agora = $agora ?? static fn () => new \DateTimeImmutable();
    }

    /**
     * Cria o lançamento, se ainda não existe lá. Já lançado (tem parcela) → não faz nada.
     * `$lancamento->referenciaExterna` tem de ser a do registro.
     */
    public function lancar(RegistroEnvioInterface $registro, NovoLancamento $lancamento): SituacaoEnvio
    {
        if ($lancamento->referenciaExterna !== $registro->getReferenciaExterna()) {
            throw new \InvalidArgumentException(sprintf('A referência externa do lançamento ("%s") não é a do registro ("%s").', (string) $lancamento->referenciaExterna, $registro->getReferenciaExterna()));
        }
        $situacao = $registro->getSituacao();
        if ($registro->getParcelaId() !== null || $situacao === SituacaoEnvio::ACAO_MANUAL || $situacao === SituacaoEnvio::PERDIDO) {
            return $situacao;
        }
        if ($situacao->exigeConferencia() && $this->verificar($registro, CriterioBusca::doLancamento($lancamento)) !== SituacaoEnvio::PENDENTE) {
            return $registro->getSituacao();
        }

        $registro->marcarEnviando(($this->agora)());
        $this->gravar($registro);
        try {
            $criado = $this->conta->criarLancamento($lancamento);
        } catch (ContaAzulException $e) {
            return $this->falhou($registro, $e, recuo: SituacaoEnvio::PENDENTE, seIncerto: SituacaoEnvio::VERIFICAR);
        }

        $registro->registrarRemoto($criado->id, $criado->parcela()->id, null);

        return $this->mudar($registro, SituacaoEnvio::LANCADO);
    }

    /**
     * Confere se um envio incerto (ENVIANDO/VERIFICAR) foi criado lá:
     * - achou um com a referência → LANCADO (ou BAIXADO), com os ids;
     * - achou mais de um → ACAO_MANUAL (duplicata lá: alguém tem de decidir qual fica);
     * - não achou: PENDENTE (pode ir de novo), ou continua VERIFICAR dentro da carência.
     */
    public function verificar(RegistroEnvioInterface $registro, CriterioBusca $criterio): SituacaoEnvio
    {
        if ($registro->getParcelaId() !== null) {
            return $registro->getSituacao();
        }

        try {
            $achadas = [];
            $buscar = fn (int $pagina) => $this->conta->buscarParcelas($criterio->tipo, new FiltroParcelas($criterio->vencimento, $criterio->vencimento, $pagina, 100));
            foreach (Paginacao::todos($buscar) as $resumo) {
                if (self::centavos($resumo->total) !== $criterio->centavos) {
                    continue;
                }
                $parcela = $this->conta->parcela($resumo->id);
                if ($parcela->codigoReferencia === $registro->getReferenciaExterna()) {
                    $achadas[] = $parcela;
                }
            }
        } catch (ContaAzulException $e) {
            return $this->falhou($registro, $e, recuo: SituacaoEnvio::VERIFICAR, seIncerto: SituacaoEnvio::VERIFICAR, seRecusado: SituacaoEnvio::VERIFICAR);
        }

        if (count($achadas) > 1) {
            return $this->mudar($registro, SituacaoEnvio::ACAO_MANUAL, sprintf('%d lançamentos com a referência "%s" no Conta Azul: apague os repetidos lá e confira de novo.', count($achadas), $registro->getReferenciaExterna()));
        }
        if (count($achadas) === 1) {
            $parcela = $achadas[0];
            $registro->registrarRemoto($parcela->eventoId, $parcela->id, self::ultimaBaixa($parcela));

            return $this->mudar($registro, self::situacaoDa($parcela));
        }

        $enviadoEm = $registro->getUltimoEnvioEm();
        if ($enviadoEm !== null && $enviadoEm->modify(sprintf('+%d seconds', $this->carenciaSegundos)) > ($this->agora)()) {
            return $this->mudar($registro, SituacaoEnvio::VERIFICAR, 'O envio pode ter chegado ao Conta Azul e ainda não aparece na busca: conferir de novo mais tarde.');
        }

        return $this->mudar($registro, SituacaoEnvio::PENDENTE, 'Não foi criado no Conta Azul: pode ser enviado de novo.');
    }

    /**
     * Quita a parcela. Já tem baixa lá (inclusive uma cuja resposta se perdeu) → só registra.
     */
    public function baixar(RegistroEnvioInterface $registro, NovaBaixa $baixa): SituacaoEnvio
    {
        $parcelaId = $this->exigirParcela($registro);
        $situacao = $registro->getSituacao();
        if ($situacao === SituacaoEnvio::ACAO_MANUAL || $situacao === SituacaoEnvio::PERDIDO || ($situacao === SituacaoEnvio::BAIXADO && $registro->getBaixaId() !== null)) {
            return $situacao;
        }

        try {
            $parcela = $this->conta->parcela($parcelaId);
            if ($parcela->baixas !== []) {
                $registro->registrarRemoto($registro->getLancamentoId(), $parcelaId, self::ultimaBaixa($parcela));

                return $this->mudar($registro, SituacaoEnvio::BAIXADO);
            }
            if ($parcela->status === Parcela::STATUS_PERDIDO) {
                return $this->mudar($registro, SituacaoEnvio::ACAO_MANUAL, 'A parcela está como perda no Conta Azul: a baixa não foi feita.');
            }
            $feita = $this->conta->baixar($parcelaId, $baixa);
        } catch (ContaAzulException $e) {
            return $this->falhou($registro, $e, recuo: $situacao, seIncerto: $situacao);
        }

        $registro->registrarRemoto($registro->getLancamentoId(), $parcelaId, $feita->id);

        return $this->mudar($registro, SituacaoEnvio::BAIXADO);
    }

    /**
     * Corrige a parcela (vencimento, valor, descrição...). `$montar` recebe a parcela recém-lida
     * (com a versão atual) e devolve a alteração, ou null se não há o que mudar.
     *
     * @param \Closure(Parcela): ?AlteracaoParcela $montar
     */
    public function alterar(RegistroEnvioInterface $registro, \Closure $montar): SituacaoEnvio
    {
        $parcelaId = $this->exigirParcela($registro);
        $situacao = $registro->getSituacao();
        if ($situacao === SituacaoEnvio::ACAO_MANUAL || $situacao === SituacaoEnvio::PERDIDO) {
            return $situacao;
        }

        try {
            $parcela = $this->conta->parcela($parcelaId);
            $alteracao = $montar($parcela);
            if ($alteracao === null) {
                return $situacao;
            }
            $parcela = $this->conta->alterarParcela($parcelaId, $alteracao);
        } catch (ContaAzulException $e) {
            return $this->falhou($registro, $e, recuo: $situacao, seIncerto: $situacao);
        }

        return $this->mudar($registro, self::situacaoDa($parcela));
    }

    /**
     * Cancelado do nosso lado. A API não apaga lançamento: exclui a baixa (se houver) e marca o que
     * está em aberto como perda em `$data`. Nunca foi criado lá → só marca PERDIDO. Envio incerto
     * precisa do critério para conferir antes.
     */
    public function cancelar(RegistroEnvioInterface $registro, \DateTimeInterface $data, ?CriterioBusca $criterio = null): SituacaoEnvio
    {
        $situacao = $registro->getSituacao();
        if ($situacao === SituacaoEnvio::PERDIDO) {
            return $situacao;
        }
        if ($registro->getParcelaId() === null) {
            if ($situacao->exigeConferencia()) {
                if ($criterio === null) {
                    throw new \LogicException('Envio incerto: passe o critério de busca para conferir antes de cancelar.');
                }
                if ($this->verificar($registro, $criterio) !== SituacaoEnvio::PENDENTE) {
                    return $registro->getParcelaId() === null ? $registro->getSituacao() : $this->cancelar($registro, $data);
                }
            }

            return $this->mudar($registro, SituacaoEnvio::PERDIDO);
        }

        $parcelaId = $registro->getParcelaId();
        try {
            $parcela = $this->conta->parcela($parcelaId);
            if ($parcela->baixas !== []) {
                foreach ($parcela->baixas as $baixa) {
                    $this->conta->excluirBaixa($baixa->id);
                }
                $registro->registrarRemoto($registro->getLancamentoId(), $parcelaId, null);
                $this->gravar($registro);
                $parcela = $this->conta->parcela($parcelaId);
            }
            $aberto = self::centavos($parcela->naoPago);
            if ($parcela->status !== Parcela::STATUS_PERDIDO && $aberto > 0) {
                $this->conta->alterarParcela($parcelaId, AlteracaoParcela::perda($parcela->versao, $data, Valor::decimal($aberto)));
            }
        } catch (ContaAzulException $e) {
            return $this->falhou($registro, $e, recuo: $situacao, seIncerto: $situacao);
        }

        return $this->mudar($registro, SituacaoEnvio::PERDIDO);
    }

    // ---- interno --------------------------------------------------------------------------------

    /**
     * @param SituacaoEnvio $recuo      onde fica quando o pedido não foi processado (429, conexão)
     * @param SituacaoEnvio $seIncerto  onde fica quando pode ter sido processado (rede, 5xx)
     * @param SituacaoEnvio $seRecusado onde fica num 4xx (padrão ERRO)
     */
    private function falhou(RegistroEnvioInterface $registro, ContaAzulException $erro, SituacaoEnvio $recuo, SituacaoEnvio $seIncerto, SituacaoEnvio $seRecusado = SituacaoEnvio::ERRO): SituacaoEnvio
    {
        $mensagem = $erro->getMessage();
        if ($erro instanceof RateLimitException || $erro instanceof AuthenticationException || !$erro instanceof ApiException && !$erro instanceof TransportException) {
            $this->mudar($registro, $recuo, $mensagem);

            throw $erro;
        }
        if ($erro instanceof TransportException || $erro->isErroDoServidor()) {
            return $this->mudar($registro, $seIncerto, $mensagem);
        }
        if ($erro instanceof NotFoundException && $registro->getParcelaId() !== null) {
            return $this->mudar($registro, SituacaoEnvio::ACAO_MANUAL, 'O lançamento não existe mais no Conta Azul (apagado lá?): ' . $mensagem);
        }

        return $this->mudar($registro, $seRecusado, $mensagem);
    }

    private function mudar(RegistroEnvioInterface $registro, SituacaoEnvio $situacao, ?string $erro = null): SituacaoEnvio
    {
        $registro->mudarSituacao($situacao, $erro);
        $this->gravar($registro);

        return $situacao;
    }

    private function gravar(RegistroEnvioInterface $registro): void
    {
        $this->gravador->gravar($registro);
    }

    private function exigirParcela(RegistroEnvioInterface $registro): string
    {
        return $registro->getParcelaId() ?? throw new \LogicException(sprintf('"%s" ainda não foi lançado no Conta Azul: chame lancar() antes.', $registro->getReferenciaExterna()));
    }

    private static function situacaoDa(Parcela $parcela): SituacaoEnvio
    {
        return match (true) {
            $parcela->status === Parcela::STATUS_PERDIDO => SituacaoEnvio::PERDIDO,
            $parcela->isQuitada() => SituacaoEnvio::BAIXADO,
            default => SituacaoEnvio::LANCADO,
        };
    }

    private static function ultimaBaixa(Parcela $parcela): ?string
    {
        $baixas = $parcela->baixas;
        $ultima = end($baixas);

        return $ultima === false ? null : $ultima->id;
    }

    private static function centavos(?string $valor): int
    {
        return (int) round(((float) ($valor ?? '0')) * 100);
    }
}
