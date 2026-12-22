<?php

declare(strict_types=1);

namespace Kommandhub\PaystackSW\Client\Resource;

use Kommandhub\PaystackSW\Exception\PaystackException;

/**
 * Class Transaction.
 */
class Transaction extends ApiResource
{
    /**
     * Initialize a transaction.
     *
     * @see https://paystack.com/docs/api/transaction/#initialize
     *
     * @throws PaystackException
     */
    public function initialize(array $payload, ?string $salesChannelId = null): array
    {
        return $this->response($this->httpClient->post('/transaction/initialize', $payload, $salesChannelId));
    }

    /**
     * Verify a transaction.
     *
     * @see https://paystack.com/docs/api/transaction/#verify
     *
     * @throws PaystackException
     */
    public function verify(string $reference, ?string $salesChannelId = null): array
    {
        return $this->response($this->httpClient->get("/transaction/verify/{$reference}", [], $salesChannelId));
    }

    /**
     * List transactions.
     *
     * @see https://paystack.com/docs/api/transaction/#list
     *
     * @throws PaystackException
     */
    public function list(array $queryParams = []): array
    {
        return $this->response($this->httpClient->get('/transaction', $queryParams));
    }

    /**
     * Fetch a transaction.
     *
     * @see https://paystack.com/docs/api/transaction/#fetch
     *
     * @throws PaystackException
     */
    public function fetch(string $id): array
    {
        return $this->response($this->httpClient->get("/transaction/{$id}"));
    }
}
