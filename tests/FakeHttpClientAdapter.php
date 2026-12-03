<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Tests;

use BetoCampoy\Champs\ContaAzulSdk\Contracts\HttpClientAdapterInterface;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\TransportException;

/** Adapter HTTP de teste: registra as chamadas e devolve respostas programadas, em ordem. */
final class FakeHttpClientAdapter implements HttpClientAdapterInterface
{
    /** @var list<array{method:string, url:string, options:array}> */
    public array $calls = [];

    /** @var list<array{status:int, headers:array, body:string}|\Throwable> */
    private array $queue = [];

    /** @param array<string, list<string>> $headers */
    public function respondJson(int $status, mixed $data, array $headers = []): self
    {
        $this->queue[] = ['status' => $status, 'headers' => $headers + ['content-type' => ['application/json']], 'body' => json_encode($data)];

        return $this;
    }

    public function respondEmpty(int $status = 204): self
    {
        $this->queue[] = ['status' => $status, 'headers' => [], 'body' => ''];

        return $this;
    }

    public function failTransport(string $message = 'Connection refused'): self
    {
        $this->queue[] = new TransportException($message);

        return $this;
    }

    public function request(string $method, string $url, array $options = []): array
    {
        $this->calls[] = compact('method', 'url', 'options');

        $next = array_shift($this->queue);
        if ($next === null) {
            throw new \LogicException(sprintf('Nenhuma resposta programada para %s %s.', $method, $url));
        }
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    /** @return array{method:string, url:string, options:array} */
    public function lastCall(): array
    {
        return $this->calls[array_key_last($this->calls)];
    }

    public function pendentes(): int
    {
        return count($this->queue);
    }
}
