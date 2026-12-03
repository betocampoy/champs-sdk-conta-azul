<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Contracts;

use BetoCampoy\Champs\ContaAzulSdk\Exceptions\TransportException;

/**
 * Isola o SDK do client HTTP concreto (mesmo desenho dos outros SDKs champs).
 * A implementação padrão usa symfony/http-client; testes usam um fake.
 */
interface HttpClientAdapterInterface
{
    /**
     * @param array{
     *     headers?:array<string,string>,
     *     json?:mixed,
     *     form?:array<string,string>,
     *     timeout?:float|null
     * } $options
     * @return array{status:int, headers:array<string,string|array>, body:string}
     *
     * @throws TransportException quando não foi possível falar com o Conta Azul (rede, timeout, DNS, TLS)
     */
    public function request(string $method, string $url, array $options = []): array;
}
