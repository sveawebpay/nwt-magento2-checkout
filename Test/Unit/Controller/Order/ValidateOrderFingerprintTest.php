<?php declare(strict_types=1);

namespace Svea\Checkout\Test\Unit\Controller\Order;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Svea\Checkout\Api\Data\PushInterface;
use Svea\Checkout\Controller\Order\ValidateOrder;
use Svea\Checkout\Model\Checkout;
use Svea\Checkout\Model\CheckoutContext;
use Svea\Checkout\Model\CheckoutException;
use Svea\Checkout\Model\Client\DTO\GetOrderResponse;
use Svea\Checkout\Model\Client\DTO\MerchantDataResponse;
use Svea\Checkout\Model\PushRepository;
use Svea\Checkout\Model\PushRepositoryFactory;
use Svea\Checkout\Service\QuoteFingerprint;

/**
 * SC-325: ValidateOrder stores the cart fingerprint the push checks the cart against. Without it the
 * push cannot verify the cart, so the validation must fail when it cannot be stored.
 */
class ValidateOrderFingerprintTest extends TestCase
{
    private const QUOTE_ID = 42;
    private const SVEA_ORDER_ID = 9001;
    private const CLIENT_ORDER_NUMBER = '100000123';
    private const QUOTE_HASH = '3f7a0c9e2b1d4e6f8a0b2c4d6e8f0a1b3c5d7e9f';

    public function testFingerprintIsStoredWhenValid(): void
    {
        $data = [];
        $fingerprint = $this->createMock(QuoteFingerprint::class);
        $fingerprint->expects($this->once())
            ->method('store')
            ->with(
                $this->callback(fn (Quote $quote) => $quote->getId() === self::QUOTE_ID),
                (string)self::SVEA_ORDER_ID
            );
        $pushRepo = $this->createMock(PushRepository::class);
        $pushRepo->method('get')->willThrowException(new NoSuchEntityException());
        $pushRepo->expects($this->once())->method('save');

        $controller = $this->makeController($fingerprint, $pushRepo, $this->makeResult($data, 200));
        $controller->execute();

        $this->assertSame(['Valid' => true, 'ClientOrderNumber' => self::CLIENT_ORDER_NUMBER], $data);
    }

    public function testFingerprintIsNotStoredWhenValidationFails(): void
    {
        $data = [];
        $fingerprint = $this->createMock(QuoteFingerprint::class);
        $fingerprint->expects($this->never())->method('store');
        $pushRepo = $this->createMock(PushRepository::class);
        $pushRepo->method('get')->willThrowException(new NoSuchEntityException());
        $pushRepo->expects($this->never())->method('save');

        $controller = $this->makeController($fingerprint, $pushRepo, $this->makeResult($data, 400));
        $controller->method('validateOrder')->willThrowException(new CheckoutException(__('Totals not matching.')));
        $controller->execute();

        $this->assertSame(false, $data['Valid']);
    }

    public function testValidationFailsWhenFingerprintCannotBeStored(): void
    {
        $data = [];
        $fingerprint = $this->createMock(QuoteFingerprint::class);
        $fingerprint->expects($this->once())->method('store')->willThrowException(new \RuntimeException('DB down'));
        $pushRepo = $this->createMock(PushRepository::class);
        $pushRepo->method('get')->willThrowException(new NoSuchEntityException());
        $pushRepo->expects($this->never())->method('save');

        $controller = $this->makeController($fingerprint, $pushRepo, $this->makeResult($data, 400));
        $controller->execute();

        $this->assertSame(['errorMessage' => 'Could not place order', 'Valid' => false], $data);
    }

    private function makeResult(array &$data, int $expectedHttpCode): Json&MockObject
    {
        $result = $this->createMock(Json::class);
        $result->method('setData')->willReturnCallback(function ($value) use (&$data, &$result) {
            $data = $value;
            return $result;
        });
        $result->expects($this->atLeastOnce())->method('setHttpResponseCode')->with($expectedHttpCode)->willReturnSelf();

        return $result;
    }

    private function makeController(
        QuoteFingerprint $fingerprint,
        PushRepository $pushRepo,
        Json $result
    ): ValidateOrder&MockObject {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnMap([
            ['sid', null, (string)self::SVEA_ORDER_ID],
            ['hash', null, self::QUOTE_HASH],
        ]);

        $merchantData = $this->createStub(MerchantDataResponse::class);
        $merchantData->method('getQuoteId')->willReturn(self::QUOTE_ID);
        $sveaOrder = $this->createStub(GetOrderResponse::class);
        $sveaOrder->method('getMerchantData')->willReturn($merchantData);
        $sveaOrder->method('getOrderId')->willReturn(self::SVEA_ORDER_ID);

        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $quote->method('getId')->willReturn(self::QUOTE_ID);
        $quote->setData('svea_hash', self::QUOTE_HASH);
        $quote->setData('svea_client_order_id', self::CLIENT_ORDER_NUMBER);

        $sveaCheckout = $this->createStub(Checkout::class);
        $sveaCheckout->method('getLogger')->willReturn($this->createStub(LoggerInterface::class));

        $pushRepositoryFactory = $this->createStub(PushRepositoryFactory::class);
        $pushRepositoryFactory->method('create')->willReturn($pushRepo);

        $jsonResultFactory = $this->createStub(JsonFactory::class);
        $jsonResultFactory->method('create')->willReturn($result);

        $controller = $this->getMockBuilder(ValidateOrder::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'assignServices', 'validateSveaOrderId', 'loadSveaOrder', 'loadQuote', 'getRequest',
                'validateOrder', 'createNewPushObject',
            ])
            ->getMock();
        $controller->method('getRequest')->willReturn($request);
        $controller->method('loadSveaOrder')->willReturn($sveaOrder);
        $controller->method('loadQuote')->with(self::QUOTE_ID)->willReturn($quote);
        $controller->method('createNewPushObject')->willReturn($this->createStub(PushInterface::class));

        $this->setProperty($controller, 'sveaCheckout', $sveaCheckout);
        $this->setProperty($controller, 'sveaCheckoutContext', $this->createStub(CheckoutContext::class));
        $this->setProperty($controller, 'pushRepositoryFactory', $pushRepositoryFactory);
        $this->setProperty($controller, 'jsonResultFactory', $jsonResultFactory);
        $this->setProperty($controller, 'quoteFingerprint', $fingerprint);

        return $controller;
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
