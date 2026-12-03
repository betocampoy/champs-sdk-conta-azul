<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Enum;

/**
 * `metodo_pagamento` da parcela e da baixa. Os valores são os da documentação (2026-12); a criação
 * de parcela aceita mais alguns que a baixa (ex. PIX_COBRANCA, DEBITO_AUTOMATICO).
 */
enum MetodoPagamento: string
{
    case DINHEIRO = 'DINHEIRO';
    case CHEQUE = 'CHEQUE';
    case BOLETO_BANCARIO = 'BOLETO_BANCARIO';
    case PIX_PAGAMENTO_INSTANTANEO = 'PIX_PAGAMENTO_INSTANTANEO';
    case PIX_COBRANCA = 'PIX_COBRANCA';
    case TRANSFERENCIA_BANCARIA = 'TRANSFERENCIA_BANCARIA';
    case DEPOSITO_BANCARIO = 'DEPOSITO_BANCARIO';
    case CARTAO_CREDITO = 'CARTAO_CREDITO';
    case CARTAO_CREDITO_VIA_LINK = 'CARTAO_CREDITO_VIA_LINK';
    case CARTAO_DEBITO = 'CARTAO_DEBITO';
    case DEBITO_AUTOMATICO = 'DEBITO_AUTOMATICO';
    case CARTEIRA_DIGITAL = 'CARTEIRA_DIGITAL';
    case CASHBACK = 'CASHBACK';
    case CREDITO_LOJA = 'CREDITO_LOJA';
    case CREDITO_VIRTUAL = 'CREDITO_VIRTUAL';
    case OUTRO = 'OUTRO';
}
