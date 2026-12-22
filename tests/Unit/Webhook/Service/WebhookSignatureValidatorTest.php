<?php

declare(strict_types=1);

namespace Kommandhub\PaystackSW\Tests\Unit\Webhook\Service;

use Kommandhub\PaystackSW\Checkout\Payment\Service\OrderTransactionService;
use Kommandhub\PaystackSW\Setting\Service\Config;
use Kommandhub\PaystackSW\Util\PaystackConstants;
use Kommandhub\PaystackSW\Webhook\Service\WebhookSignatureValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

#[CoversClass(WebhookSignatureValidator::class)]
class WebhookSignatureValidatorTest extends TestCase
{
    private Config&MockObject $config;
    private OrderTransactionService&MockObject $orderTransactionService;
    private WebhookSignatureValidator $validator;
    private Context $context;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->orderTransactionService = $this->createMock(OrderTransactionService::class);
        $this->validator = new WebhookSignatureValidator($this->config, $this->orderTransactionService);
        $this->context = Context::createDefaultContext();
    }

    public function testValidateSuccess(): void
    {
        $payload = '{"test":"data"}';
        $secret = 'test-secret';

        $this->config->method('getBool')->with('enableSandbox', null)->willReturn(false);
        $this->config->method('getString')->with('apiSecretKey', null)->willReturn($secret);

        $this->validator->validate($this->signedRequest($payload, $secret), $this->context);
        $this->addToAssertionCount(1);
    }

    public function testValidateSuccessSandbox(): void
    {
        $payload = '{"test":"data"}';
        $secret = 'test-secret-sandbox';

        $this->config->method('getBool')->with('enableSandbox', null)->willReturn(true);
        $this->config->method('getString')->with('apiSecretKeySandbox', null)->willReturn($secret);

        $this->validator->validate($this->signedRequest($payload, $secret), $this->context);
        $this->addToAssertionCount(1);
    }

    public function testValidateUsesSalesChannelKeyOfOrderFoundByReference(): void
    {
        $payload = (string)json_encode(['event' => 'charge.success', 'data' => ['reference' => 'ref_1']]);

        $this->orderTransactionService->expects($this->once())
            ->method('findOneByPaystackReference')
            ->with('ref_1', $this->context)
            ->willReturn($this->transactionForChannel('store-channel'));
        $this->orderTransactionService->expects($this->never())->method('findOneById');

        $this->config->method('getBool')->with('enableSandbox', 'store-channel')->willReturn(true);
        $this->config->method('getString')->with('apiSecretKeySandbox', 'store-channel')->willReturn('merchant-secret');

        $this->validator->validate($this->signedRequest($payload, 'merchant-secret'), $this->context);
    }

    public function testValidateUsesSalesChannelKeyOfOrderFoundByRefundTransactionReference(): void
    {
        $payload = (string)json_encode(['event' => 'refund.processed', 'data' => ['transaction_reference' => 'ref_2']]);

        $this->orderTransactionService->expects($this->once())
            ->method('findOneByPaystackReference')
            ->with('ref_2', $this->context)
            ->willReturn($this->transactionForChannel('store-channel'));

        $this->config->method('getBool')->with('enableSandbox', 'store-channel')->willReturn(false);
        $this->config->method('getString')->with('apiSecretKey', 'store-channel')->willReturn('merchant-secret');

        $this->validator->validate($this->signedRequest($payload, 'merchant-secret'), $this->context);
    }

    public function testValidateFallsBackToMetadataOrderTransactionId(): void
    {
        $payload = (string)json_encode(['event' => 'charge.success', 'data' => [
            'reference' => 'unknown_ref',
            'metadata' => [PaystackConstants::METADATA_ORDER_TRANSACTION_ID => 'tx-id'],
        ]]);

        $this->orderTransactionService->method('findOneByPaystackReference')->willReturn(null);
        $this->orderTransactionService->expects($this->once())
            ->method('findOneById')
            ->with('tx-id', $this->context)
            ->willReturn($this->transactionForChannel('store-channel'));

        $this->config->method('getBool')->with('enableSandbox', 'store-channel')->willReturn(false);
        $this->config->method('getString')->with('apiSecretKey', 'store-channel')->willReturn('merchant-secret');

        $this->validator->validate($this->signedRequest($payload, 'merchant-secret'), $this->context);
    }

    public function testValidateUsesGlobalKeyWhenMetadataHasNoTransactionId(): void
    {
        $payload = (string)json_encode(['event' => 'charge.success', 'data' => ['metadata' => ['other' => 'x']]]);

        $this->orderTransactionService->expects($this->never())->method('findOneById');

        $this->config->method('getBool')->with('enableSandbox', null)->willReturn(false);
        $this->config->method('getString')->with('apiSecretKey', null)->willReturn('global-secret');

        $this->validator->validate($this->signedRequest($payload, 'global-secret'), $this->context);
    }

    public function testValidateRejectsGlobalKeySignatureForMerchantOrder(): void
    {
        $payload = (string)json_encode(['event' => 'charge.success', 'data' => ['reference' => 'ref_1']]);

        $this->orderTransactionService->method('findOneByPaystackReference')
            ->willReturn($this->transactionForChannel('store-channel'));

        $this->config->method('getBool')->willReturn(false);
        $this->config->method('getString')->willReturnCallback(
            static fn (string $key, ?string $salesChannelId): string => $salesChannelId === 'store-channel' ? 'merchant-secret' : 'global-secret'
        );

        $this->expectException(AccessDeniedHttpException::class);
        $this->expectExceptionMessage('Invalid Paystack signature.');

        $this->validator->validate($this->signedRequest($payload, 'global-secret'), $this->context);
    }

    public function testValidateThrowsOnMissingHeader(): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        $this->expectExceptionMessage('Missing Paystack signature header.');

        $this->validator->validate(new Request(), $this->context);
    }

    public function testValidateThrowsOnMissingSecret(): void
    {
        $request = new Request();
        $request->headers->set('x-paystack-signature', 'some-sig');

        $this->config->method('getBool')->willReturn(false);
        $this->config->method('getString')->willReturn('');

        $this->expectException(AccessDeniedHttpException::class);
        $this->expectExceptionMessage('Paystack API secret key not configured.');

        $this->validator->validate($request, $this->context);
    }

    public function testValidateThrowsOnInvalidSignature(): void
    {
        $request = new Request([], [], [], [], [], [], '{"test":"data"}');
        $request->headers->set('x-paystack-signature', 'invalid-sig');

        $this->config->method('getBool')->willReturn(false);
        $this->config->method('getString')->willReturn('secret');

        $this->expectException(AccessDeniedHttpException::class);
        $this->expectExceptionMessage('Invalid Paystack signature.');

        $this->validator->validate($request, $this->context);
    }

    private function signedRequest(string $payload, string $secret): Request
    {
        $request = new Request([], [], [], [], [], [], $payload);
        $request->headers->set('x-paystack-signature', hash_hmac('sha512', $payload, $secret));

        return $request;
    }

    private function transactionForChannel(string $salesChannelId): OrderTransactionEntity
    {
        $order = new OrderEntity();
        $order->setSalesChannelId($salesChannelId);

        $transaction = new OrderTransactionEntity();
        $transaction->setOrder($order);

        return $transaction;
    }
}
