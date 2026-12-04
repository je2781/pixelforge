<?php

namespace App\Services\Pixelforge;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class PixelforgeClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
    ) {}

    /**
     * Submit a generation. The idempotency key makes retries safe: the same key
     * returns the same generation instead of creating (and billing) another.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> The generation object.
     */
    public function createGeneration(array $params, string $idempotencyKey): array
    {
        return $this->send(
            $this->request()->withHeaders(['Idempotency-Key' => $idempotencyKey])->post('/generations', $params)
        );
    }

    /** @return array<string, mixed> The generation object. */
    public function getGeneration(string $id): array
    {
        return $this->send($this->request()->get('/generations/'.urlencode($id)));
    }

    /** @return array<string, mixed> */
    public function pricing(): array
    {
        return $this->send($this->request()->get('/pricing'));
    }

    /** @return array<string, mixed> */
    public function usage(string $startDate, string $endDate): array
    {
        return $this->send($this->request()->get('/usage', ['start_date' => $startDate, 'end_date' => $endDate]));
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withToken((string) $this->apiKey)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15);
    }

    /** @return array<string, mixed> */
    private function send(Response $response): array
    {
        if ($response->failed()) {
            throw PixelforgeException::fromResponse($response);
        }

        return $response->json();
    }
}
