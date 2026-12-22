<?php

declare(strict_types=1);

namespace Kommandhub\PaystackSW\Webhook\Service;

use Kommandhub\PaystackSW\Checkout\Payment\Service\OrderTransactionService;
use Kommandhub\PaystackSW\Setting\Service\Config;
use Kommandhub\PaystackSW\Util\PaystackConstants;
use Shopware\Core\Framework\Context;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class WebhookSignatureValidator
{
    public function __construct(
        private readonly Config $config,
        private readonly OrderTransactionService $orderTransactionService
    ) {
    }

    /**
     * Validates the Paystack webhook signature.
     *
     * Each sales channel may use its own Paystack account, so the event is
     * checked against the key of the channel whose order it refers to. Events
     * that match no order are checked against the default (global) key.
     *
     * @throws AccessDeniedHttpException If validation fails.
     */
    public function validate(Request $request, Context $context): void
    {
        $signature = $request->headers->get('x-paystack-signature');

        if (!$signature) {
            throw new AccessDeniedHttpException('Missing Paystack signature header.');
        }

        $payload = $request->getContent();
        $salesChannelId = $this->resolveSalesChannelId($payload, $context);

        $secret = $this->config->getBool('enableSandbox', $salesChannelId)
            ? $this->config->getString('apiSecretKeySandbox', $salesChannelId)
            : $this->config->getString('apiSecretKey', $salesChannelId);

        if (!$secret) {
            throw new AccessDeniedHttpException('Paystack API secret key not configured.');
        }

        $expectedSignature = hash_hmac('sha512', $payload, $secret);

        if (!hash_equals($expectedSignature, $signature)) {
            throw new AccessDeniedHttpException('Invalid Paystack signature.');
        }
    }

    /**
     * Finds the sales channel of the order the (still unverified) payload refers
     * to: by charge reference, refund transaction reference, or the order
     * transaction id echoed in metadata. The lookup only picks which key to check
     * the signature with; a forged payload still fails without that key.
     */
    private function resolveSalesChannelId(string $payload, Context $context): ?string
    {
        $decoded = json_decode($payload, true);
        $data = is_array($decoded) && is_array($decoded['data'] ?? null) ? $decoded['data'] : [];

        foreach (['reference', 'transaction_reference'] as $key) {
            $reference = $data[$key] ?? null;

            if (is_string($reference) && $reference !== '') {
                $transaction = $this->orderTransactionService->findOneByPaystackReference($reference, $context);

                if ($transaction !== null) {
                    return $transaction->getOrder()?->getSalesChannelId();
                }
            }
        }

        $metadata = $data['metadata'] ?? null;
        $transactionId = is_array($metadata) ? ($metadata[PaystackConstants::METADATA_ORDER_TRANSACTION_ID] ?? null) : null;

        if (!is_string($transactionId) || $transactionId === '') {
            return null;
        }

        return $this->orderTransactionService->findOneById($transactionId, $context)?->getOrder()?->getSalesChannelId();
    }
}
