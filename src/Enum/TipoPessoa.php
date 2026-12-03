<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Enum;

/** `tipo_pessoa` no POST /v1/pessoas (a resposta devolve em maiúsculas, sem acento: "FISICA"). */
enum TipoPessoa: string
{
    case FISICA = 'Física';
    case JURIDICA = 'Jurídica';
    case ESTRANGEIRA = 'Estrangeira';

    /** Pelo tamanho do documento (11 = CPF, 14 = CNPJ). */
    public static function doDocumento(string $documento): self
    {
        return match (strlen((string) preg_replace('/\D/', '', $documento))) {
            11 => self::FISICA,
            14 => self::JURIDICA,
            default => throw new \InvalidArgumentException('Documento deve ser CPF (11 dígitos) ou CNPJ (14).'),
        };
    }
}
