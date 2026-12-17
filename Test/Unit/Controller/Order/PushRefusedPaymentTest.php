<?php declare(strict_types=1);

namespace Svea\Checkout\Test\Unit\Controller\Order;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Svea\Checkout\Controller\Order\Push;
use Svea\Checkout\Model\Checkout;
use Svea\Checkout\Model\CheckoutContext;
use Svea\Checkout\Model\Client\DTO\GetOrderResponse;
use Svea\Checkout\Model\Push as PushModel;
use Svea\Checkout\Model\PushRepository;
use Svea\Checkout\Model\PushRepositoryFactory;
use Svea\Checkout\Model\QuoteMismatchException;
use Svea\Checkout\Service\RefusedPaymentHandler;
use Svea\Checkout\Service\SveaOrderQuoteMatcher;

/**
 * SC-325: a refused order (the quote changed after Svea's validation) is handled once. Svea's push
 * retries and the confirmation page get the stored answer, and Svea gets 200 so it stops retrying.
 */
class PushRefusedPaymentTest extends TestCase
{
    private const SVEA_ORDER_ID = 9001;
    private const HASH = '3f7a0c9e2b1d4e6f8a0b2c4d6e8f0a1b3c5d7e9f';
    private const STORED_MESSAGE = 'Svea order 9001 (client order number 100000123) was paid with 1.00 SEK, but quote 12'
        . ' was changed after Svea\'s validation and no longer matches it: grand total 1999, Svea order 1.'
        . ' No Magento order was created.';

    public function testFlaggedPushIsNotComparedOrHandledAgain(): void
    {
        $push = $this->createPartialMock(PushModel::class, []);
        $push->setError(1);
        $push->setErrorMsg(self::STORED_MESSAGE);

        $matcher = $this->createMock(SveaOrderQuoteMatcher::class);
        $matcher->expects($this->never())->method('getMismatches');
        $handler = $this->createMock(RefusedPaymentHandler::class);
        $handler->expects($this->never())->method('handle');

        $lockManager = $this->createStub(LockManagerInterface::class);
        $lockManager->method('lock')->willReturn(true);

        $controller = $this->getMockBuilder(Push::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['loadSveaOrder', 'loadQuote', 'placeOrder'])
            ->getMock();
        $controller->method('loadSveaOrder')->willReturn($this->makeSveaOrder());
        $controller->expects($this->never())->method('loadQuote');
        $controller->expects($this->never())->method('placeOrder');

        $pushRepo = $this->createStub(PushRepository::class);
        $pushRepo->method('get')->willReturn($push);
        $context = $this->makeContext([
            'lockManager' => $lockManager,
            'quoteMatcher' => $matcher,
            'refusedPaymentHandler' => $handler,
        ]);
        $this->setProperty($controller, 'pushRepo', $pushRepo);
        $this->setProperty($controller, 'sveaCheckoutContext', $context);

        $this->expectException(QuoteMismatchException::class);
        $this->expectExceptionMessage(self::STORED_MESSAGE);
        $controller->tryToCreateOrder(self::SVEA_ORDER_ID, self::HASH);
    }

    public function testRespondsOkWhenOrderWasRefused(): void
    {
        $controller = $this->makeExecutableController(200);
        $controller->method('tryToCreateOrder')
            ->willThrowException(new QuoteMismatchException(__(self::STORED_MESSAGE)));

        $controller->execute();
    }

    public function testStillResponds404OnOtherErrors(): void
    {
        $controller = $this->makeExecutableController(404);
        $controller->method('tryToCreateOrder')->willThrowException(new \Exception('Could not place order'));

        $controller->execute();
    }

    private function makeExecutableController(int $expectedResponseCode): Push&MockObject
    {
        $result = $this->createMock(Json::class);
        $result->expects($this->once())
            ->method('setHttpResponseCode')
            ->with($expectedResponseCode)
            ->willReturnSelf();
        $jsonResultFactory = $this->createStub(JsonFactory::class);
        $jsonResultFactory->method('create')->willReturn($result);

        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnMap([
            ['sid', null, (string)self::SVEA_ORDER_ID],
            ['hash', null, self::HASH],
        ]);

        $sveaCheckout = $this->createStub(Checkout::class);
        $sveaCheckout->method('getLogger')->willReturn($this->createStub(LoggerInterface::class));

        $pushRepositoryFactory = $this->createStub(PushRepositoryFactory::class);
        $pushRepositoryFactory->method('create')->willReturn($this->createStub(PushRepository::class));

        $controller = $this->getMockBuilder(Push::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getRequest', 'tryToCreateOrder'])
            ->getMock();
        $controller->method('getRequest')->willReturn($request);

        $this->setProperty($controller, 'jsonResultFactory', $jsonResultFactory);
        $this->setProperty($controller, 'checkoutSession', $this->createStub(Session::class));
        $this->setProperty($controller, 'sveaCheckout', $sveaCheckout);
        $this->setProperty($controller, 'sveaCheckoutContext', $this->makeContext([]));
        $this->setProperty($controller, 'pushRepositoryFactory', $pushRepositoryFactory);

        return $controller;
    }

    private function makeContext(array $pushServices): CheckoutContext
    {
        $collection = $this->createStub(OrderCollection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('load')->willReturnSelf();
        $collection->method('count')->willReturn(0);
        $collectionFactory = $this->createStub(OrderCollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $context = $this->createStub(CheckoutContext::class);
        $context->method('getServiceContainer')->willReturnMap([['controller:order:push', $pushServices]]);
        $context->method('getOrderCollectionFactory')->willReturn($collectionFactory);

        return $context;
    }

    private function makeSveaOrder(): GetOrderResponse
    {
        $sveaOrder = $this->createStub(GetOrderResponse::class);
        $sveaOrder->method('getOrderId')->willReturn(self::SVEA_ORDER_ID);
        $sveaOrder->method('getStatus')->willReturn('Final');

        return $sveaOrder;
    }

    private function setProperty(object $object, string $name, $value): void
    {
        $class = new \ReflectionClass($object);
        while (!$class->hasProperty($name)) {
            $class = $class->getParentClass();
        }
        $class->getProperty($name)->setValue($object, $value);
    }
}
