<?php

declare(strict_types=1);

namespace Kommandhub\PaystackSW\Checkout\Payment\Service;

use Kommandhub\PaystackSW\Checkout\Payment\Enum\PaystackTransactionStatus;
use Kommandhub\PaystackSW\Exception\PaymentException;
use Kommandhub\PaystackSW\Util\PaystackCurrencyHelper;
use Kommandhub\PaystackSW\Logging\ConfigurableLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Framework\Context;

readonly class TransactionVerificationProcessor implements TransactionVerificationProcessorInterface
{
    public function __construct(
        private TransactionService $transactionService,
        private ConfigurableLogger $logger,
    ) {
    }

    /**
     * @throws PaymentException
     */
    public function verify(
        string $reference,
        OrderTransactionEntity $transaction,
        Context $context
    ): array {
        $verification = $this->fetchVerification($reference, $transaction);

        $this->assertSuccessfulResponse($verification, $transaction);

        $data = $this->getData($verification, $transaction);

        $this->assertTransactionAmount($data, $transaction);

        $this->assertTransactionCurrency($data, $transaction);

        $this->assertTransactionStatus($data, $transaction);

        return $verification;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws PaymentException
     */
    private function fetchVerification(
        string $reference,
        OrderTransactionEntity $transaction
    ): array {
        try {
            return $this->transactionService->verify(
                $reference,
                $transaction->getOrder()?->getSalesChannelId()
            );
        } catch (\Throwable $e) {
            $this->logger->error('[Paystack] Verification API failure.', [
                'transactionId' => $transaction->getId(),
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);

            throw PaymentException::asyncFinalizeInterrupted(
                $transaction->getId(),
                'Payment verification temporarily unavailable.'
            );
        }
    }

    /**
     * @param array<string, mixed> $verification
     */
    private function assertSuccessfulResponse(
        array $verification,
        OrderTransactionEntity $transaction
    ): void {
        if (($verification['status'] ?? false) !== true) {
            $this->fail(
                $transaction->getId(),
                is_scalar($verification['message'] ?? null) ? (string)$verification['message'] : 'Invalid Paystack verification response.'
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getData(
        array $verification,
        OrderTransactionEntity $transaction
    ): array {
        $data = $verification['data'] ?? null;

        if (!is_array($data)) {
            $this->fail($transaction->getId(), 'Missing Paystack transaction data.');
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertTransactionAmount(
        array $data,
        OrderTransactionEntity $transaction
    ): void {
        $paystackAmount = $data['amount'] ?? null;

        if (!is_numeric($paystackAmount)) {
            $this->fail($transaction->getId(), 'Invalid or missing Paystack amount.');
        }

        $order = $transaction->getOrder();

        if ($order === null || $order->getCurrency() === null) {
            $this->fail($transaction->getId(), 'Missing order currency information.');
        }

        $expected = PaystackCurrencyHelper::toMinorUnit(
            $transaction->getAmount()->getTotalPrice(),
            $order->getCurrency()->getIsoCode()
        );

        if ((int)$paystackAmount !== $expected) {
            $this->logger->warning('[Paystack] Amount mismatch.', [
                ConfigurableLogger::CONTEXT_SALES_CHANNEL_ID => $order->getSalesChannelId(),
                'transactionId' => $transaction->getId(),
                'expected' => $expected,
                'received' => (int)$paystackAmount,
            ]);

            $this->fail(
                $transaction->getId(),
                'Payment amount mismatch detected.'
            );
        }
    }

    /**
     * Guards against a swapped callback reference that points at a transaction
     * in a different currency whose minor-unit integer collides with the order.
     *
     * @param array<string, mixed> $data
     */
    private function assertTransactionCurrency(
        array $data,
        OrderTransactionEntity $transaction
    ): void {
        $order = $transaction->getOrder();

        if ($order === null || $order->getCurrency() === null) {
            $this->fail($transaction->getId(), 'Missing order currency information.');
        }

        $expected = strtoupper($order->getCurrency()->getIsoCode());
        $received = is_scalar($data['currency'] ?? null) ? strtoupper((string)$data['currency']) : '';

        if ($received !== $expected) {
            $this->logger->warning('[Paystack] Currency mismatch.', [
                'transactionId' => $transaction->getId(),
                'expected' => $expected,
                'received' => $received,
            ]);

            $this->fail(
                $transaction->getId(),
                'Payment currency mismatch detected.'
            );
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertTransactionStatus(
        array $data,
        OrderTransactionEntity $transaction
    ): void {
        $statusValue = $data['status'] ?? null;

        if (!is_string($statusValue)) {
            $this->fail($transaction->getId(), 'Missing Paystack transaction status.');
        }

        $status = PaystackTransactionStatus::tryFrom($statusValue);

        if ($status === null) {
            $this->fail(
                $transaction->getId(),
                sprintf('Unknown Paystack status: %s', $statusValue)
            );
        }

        match ($status) {
            PaystackTransactionStatus::SUCCESS => null,
            PaystackTransactionStatus::PENDING,
            PaystackTransactionStatus::PROCESSING,
            PaystackTransactionStatus::QUEUED,
            PaystackTransactionStatus::ONGOING,
            PaystackTransactionStatus::ABANDONED => $this->logger->info('[Paystack] Transaction not final yet.', [
                'transactionId' => $transaction->getId(),
                'status' => $statusValue,
            ]),
            default => $this->fail(
                $transaction->getId(),
                sprintf('Payment failed with status: %s', $statusValue)
            ),
        };
    }

    /**
     * @throws PaymentException
     */
    private function fail(string $transactionId, string $message): never
    {
        throw PaymentException::asyncFinalizeInterrupted($transactionId, $message);
    }
}
