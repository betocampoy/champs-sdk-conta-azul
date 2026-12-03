<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Http;

use BetoCampoy\Champs\ContaAzulSdk\Contracts\HttpClientAdapterInterface;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\TransportException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface as SymfonyHttpClient;

final class SymfonyHttpClientAdapter implements HttpClientAdapterInterface
{
    /** User-Agent próprio, como no champs-sdk-sicredi (bordas de API costumam barrar o padrão do Symfony). */
    public const USER_AGENT = 'champs-sdk-conta-azul/0.1 (+https://github.com/betocampoy/champs-sdk-conta-azul)';

    public function __construct(
        private ?SymfonyHttpClient $client = null,
        private readonly string $userAgent = self::USER_AGENT,
    ) {}

    public function request(string $method, string $url, array $options = []): array
    {
        $client = $this->client ??= HttpClient::create();

        $requestOptions = [
            'headers' => ($options['headers'] ?? []) + ['User-Agent' => $this->userAgent],
            'timeout' => $options['timeout'] ?? 30,
        ];
        if (array_key_exists('json', $options)) {
            $requestOptions['json'] = $options['json'];
        }
        if (array_key_exists('form', $options)) {
            $requestOptions['body'] = $options['form'];
        }

        try {
            $response = $client->request($method, $url, $requestOptions);

            return [
                'status' => $response->getStatusCode(),
                'headers' => $response->getHeaders(false),
                'body' => $response->getContent(false),
            ];
        } catch (TransportExceptionInterface $e) {
            // Sem a query nem os headers: a mensagem pode ir para o log da aplicação.
            throw new TransportException(
                sprintf('Falha ao falar com o Conta Azul (%s %s): %s', $method, (string) parse_url($url, PHP_URL_PATH), $e->getMessage()),
                previous: $e,
            );
        }
    }
}
