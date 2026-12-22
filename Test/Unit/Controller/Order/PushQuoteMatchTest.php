<?php declare(strict_types=1);

namespace Svea\Checkout\Test\Unit\Controller\Order;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Payment;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Svea\Checkout\Controller\Order\Push;
use Svea\Checkout\Model\CheckoutContext;
use Svea\Checkout\Model\Client\DTO\GetOrderResponse;
use Svea\Checkout\Model\Client\DTO\MerchantDataResponse;
use Svea\Checkout\Model\CheckoutException;
use Svea\Checkout\Model\QuoteMismatchException;
use Svea\Checkout\Service\RefusedPaymentHandler;
use Svea\Checkout\Service\SveaOrderQuoteMatcher;

/**
 * SC-325: the Magento order is only created when the quote still matches the Svea order.
 */
class PushQuoteMatchTest extends TestCase
{
    private const HASH = '3f7a0c9e2b1d4e6f8a0b2c4d6e8f0a1b3c5d7e9f';

    public function testPlacesOrderWhenQuoteMatches(): void
    {
        $controller = $this->makeController([]);
        $order = $this->createStub(Order::class);
        $controller->expects($this->once())->method('placeOrder')->willReturn($order);

        $this->assertSame($order, $this->createMagentoOrder($controller));
    }

    public function testDoesNotPlaceOrderWhenQuoteChanged(): void
    {
        $controller = $this->makeController(['grand total 1999, Svea order 1']);
        $controller->expects($this->never())->method('placeOrder');

        $this->expectException(CheckoutException::class);
        $this->expectExceptionMessage('Quote 12 does not match Svea order 9001: grand total 1999, Svea order 1.');
        $this->createMagentoOrder($controller);
    }

    public function testRefusedOrderIsHandledOnce(): void
    {
        $handler = $this->createMock(RefusedPaymentHandler::class);
        $handler->expects($this->once())
            ->method('handle')
            ->with(
                $this->callback(fn (GetOrderResponse $sveaOrder) => $sveaOrder->getOrderId() === 9001),
                $this->callback(fn (Quote $quote) => $quote->getId() === 12),
                'grand total 1999, Svea order 1; cart changed after Svea\'s validation (items, quantities, prices or currency)'
            );
        $controller = $this->makeController(
            ['grand total 1999, Svea order 1', 'cart changed after Svea\'s validation (items, quantities, prices or currency)'],
            false,
            $handler
        );
        $controller->expects($this->never())->method('placeOrder');

        $this->expectException(QuoteMismatchException::class);
        $this->createMagentoOrder($controller);
    }

    public function testMatchingQuoteIsNotHandledAsRefused(): void
    {
        $handler = $this->createMock(RefusedPaymentHandler::class);
        $handler->expects($this->never())->method('handle');
        $controller = $this->makeController([], false, $handler);
        $controller->method('placeOrder')->willReturn($this->createStub(Order::class));

        $this->createMagentoOrder($controller);
    }

    public function testFailsClearlyWithoutRefusedPaymentHandlerConfig(): void
    {
        $controller = $this->makeController(['grand total 1999, Svea order 1'], false, null);
        $controller->expects($this->never())->method('placeOrder');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('refusedPaymentHandler');
        $this->createMagentoOrder($controller);
    }

    public function testDoesNotCompareBeforeHashIsValid(): void
    {
        $matcher = $this->createMock(SveaOrderQuoteMatcher::class);
        $matcher->expects($this->never())->method('getMismatches');
        $controller = $this->makeController([], $matcher);
        $controller->expects($this->never())->method('placeOrder');

        $this->expectExceptionMessage('invalid svea hash');
        $this->createMagentoOrder($controller, 'wrong');
    }

    public function testFailsClearlyWithoutQuoteMatcherConfig(): void
    {
        $controller = $this->makeController([], null);
        $controller->expects($this->never())->method('placeOrder');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('quoteMatcher');
        $this->createMagentoOrder($controller);
    }

    private function createMagentoOrder(Push $controller, string $hash = self::HASH)
    {
        $merchantData = new MerchantDataResponse();
        $merchantData->setDataFromResponse(json_encode(['quote_id' => 12, 'total' => 1.0]));
        $sveaOrder = $this->createStub(GetOrderResponse::class);
        $sveaOrder->method('getOrderId')->willReturn(9001);
        $sveaOrder->method('getMerchantData')->willReturn($merchantData);

        $method = new \ReflectionMethod($controller, 'createMagentoOrder');

        return $method->invoke($controller, $sveaOrder, $hash);
    }

    /**
     * @param string[] $mismatches
     * @param SveaOrderQuoteMatcher|null|false $matcher false: a matcher returning $mismatches
     * @param RefusedPaymentHandler|null|false $handler false: a handler stub
     */
    private function makeController(array $mismatches, $matcher = false, $handler = false): Push&MockObject
    {
        if ($matcher === false) {
            $matcher = $this->createStub(SveaOrderQuoteMatcher::class);
            $matcher->method('getMismatches')->willReturn($mismatches);
        }
        if ($handler === false) {
            $handler = $this->createStub(RefusedPaymentHandler::class);
        }

        $services = [];
        if ($matcher) {
            $services['quoteMatcher'] = $matcher;
        }
        if ($handler) {
            $services['refusedPaymentHandler'] = $handler;
        }

        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getPayment'])
            ->getMock();
        $quote->setData('svea_hash', self::HASH);
        $quote->method('getId')->willReturn(12);
        $quote->method('getPayment')->willReturn($this->createStub(Payment::class));

        $context = $this->createStub(CheckoutContext::class);
        $context->method('getServiceContainer')
            ->willReturnMap([['controller:order:push', $services]]);

        $controller = $this->getMockBuilder(Push::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['loadQuote', 'placeOrder'])
            ->getMock();
        $controller->method('loadQuote')->willReturn($quote);

        $class = new \ReflectionClass($controller);
        while (!$class->hasProperty('sveaCheckoutContext')) {
            $class = $class->getParentClass();
        }
        $class->getProperty('sveaCheckoutContext')->setValue($controller, $context);

        return $controller;
    }
}
