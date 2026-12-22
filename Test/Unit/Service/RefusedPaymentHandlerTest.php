<?php declare(strict_types=1);

namespace Svea\Checkout\Test\Unit\Service;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Svea\Checkout\Api\PushRepositoryInterface;
use Svea\Checkout\Model\Client\DTO\GetOrderResponse;
use Svea\Checkout\Model\Client\DTO\MerchantDataResponse;
use Svea\Checkout\Model\Client\DTO\Order\OrderRow;
use Svea\Checkout\Model\Push;
use Svea\Checkout\Service\RefusedPaymentHandler;

/**
 * SC-325: a paid Svea order whose Magento order was refused must not be known only to the log,
 * and the changed cart must not be paid again.
 */
class RefusedPaymentHandlerTest extends TestCase
{
    private const SVEA_ORDER_ID = 9001;
    private const REASON = 'grand total 1999, Svea order 1';

    private PushRepositoryInterface&MockObject $pushRepository;
    private NotifierInterface&MockObject $notifier;
    private QuoteResource&MockObject $quoteResource;
    private Quote&MockObject $quote;
    private RefusedPaymentHandler $handler;

    protected function setUp(): void
    {
        $this->pushRepository = $this->createMock(PushRepositoryInterface::class);
        $this->notifier = $this->createMock(NotifierInterface::class);
        $this->quoteResource = $this->createMock(QuoteResource::class);

        $this->quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $this->quote->method('getId')->willReturn(12);
        $this->quote->setData('is_active', 1);

        $this->handler = new RefusedPaymentHandler(
            $this->pushRepository,
            $this->notifier,
            $this->quoteResource,
            $this->createStub(LoggerInterface::class)
        );
    }

    public function testFlagsPushWithDetails(): void
    {
        $push = $this->createPartialMock(Push::class, []);
        $this->pushRepository->method('get')->with(self::SVEA_ORDER_ID)->willReturn($push);
        $this->pushRepository->expects($this->once())->method('save')->with($push);

        $this->handler->handle($this->makeSveaOrder(1999.5), $this->quote, self::REASON);

        $this->assertSame(1, $push->getError());
        $this->assertSame(
            'Svea order 9001 (client order number 100000123) was paid with 1999.50 SEK, but quote 12 was changed'
            . ' after Svea\'s validation and no longer matches it: grand total 1999, Svea order 1.'
            . ' No Magento order was created.',
            $push->getErrorMsg()
        );
    }

    public function testNotifiesAdmin(): void
    {
        $this->pushRepository->method('get')->willReturn($this->createPartialMock(Push::class, []));
        $this->notifier->expects($this->once())
            ->method('addCritical')
            ->with(
                'Svea payment received without a Magento order (Svea order 9001)',
                $this->logicalAnd(
                    $this->stringContains('Svea order 9001 (client order number 100000123) was paid with 1999.50 SEK'),
                    $this->stringContains('quote 12'),
                    $this->stringContains(self::REASON),
                    $this->stringContains('Check the order in Svea and contact the customer')
                )
            );

        $this->handler->handle($this->makeSveaOrder(1999.5), $this->quote, self::REASON);
    }

    public function testDeactivatesQuote(): void
    {
        $this->pushRepository->method('get')->willReturn($this->createPartialMock(Push::class, []));
        $this->quoteResource->expects($this->once())->method('save')->with($this->quote);

        $this->handler->handle($this->makeSveaOrder(1999.5), $this->quote, self::REASON);

        $this->assertFalse($this->quote->getIsActive());
    }

    public function testStillNotifiesAndDeactivatesWithoutPush(): void
    {
        $this->pushRepository->method('get')->willThrowException(new NoSuchEntityException());
        $this->pushRepository->expects($this->never())->method('save');
        $this->notifier->expects($this->once())->method('addCritical');
        $this->quoteResource->expects($this->once())->method('save')->with($this->quote);

        $this->handler->handle($this->makeSveaOrder(1999.5), $this->quote, self::REASON);
    }

    public function testUsesOrderRowsWithoutMerchantDataTotal(): void
    {
        $push = $this->createPartialMock(Push::class, []);
        $this->pushRepository->method('get')->willReturn($push);

        // 2 x 100.00 with 10% off, and 1 x 50.00 with 5.00 off: 225.00
        $rows = [$this->makeRow(10000, 200, 1000, 0), $this->makeRow(5000, 100, 0, 500)];
        $this->handler->handle($this->makeSveaOrder(null, $rows), $this->quote, self::REASON);

        $this->assertStringContainsString('was paid with 225.00 SEK', $push->getErrorMsg());
    }

    private function makeSveaOrder(?float $total, array $rows = []): GetOrderResponse
    {
        $merchantData = new MerchantDataResponse();
        $merchantData->setDataFromResponse(json_encode(array_filter(['quote_id' => 12, 'total' => $total])));

        $sveaOrder = $this->createStub(GetOrderResponse::class);
        $sveaOrder->method('getOrderId')->willReturn(self::SVEA_ORDER_ID);
        $sveaOrder->method('getClientOrderNumber')->willReturn('100000123');
        $sveaOrder->method('getCurrency')->willReturn('SEK');
        $sveaOrder->method('getMerchantData')->willReturn($merchantData);
        $sveaOrder->method('getCartItems')->willReturn($rows);

        return $sveaOrder;
    }

    private function makeRow(int $unitPrice, int $quantity, int $discountPercent, int $discountAmount): OrderRow
    {
        $row = $this->createStub(OrderRow::class);
        $row->method('getUnitPrice')->willReturn($unitPrice);
        $row->method('getQuantity')->willReturn($quantity);
        $row->method('getDiscountPercent')->willReturn($discountPercent);
        $row->method('getDiscountAmount')->willReturn($discountAmount);

        return $row;
    }
}
