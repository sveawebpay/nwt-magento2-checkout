<?php declare(strict_types=1);

namespace Svea\Checkout\Test\Unit\Service;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Svea\Checkout\Model\Client\DTO\GetOrderResponse;
use Svea\Checkout\Service\QuoteFingerprint;
use Svea\Checkout\Service\SveaOrderQuoteMatcher;

/**
 * SC-325: the push must not create a Magento order from a quote that was changed after Svea's
 * validation callback (items added in another tab, currency switched).
 */
class SveaOrderQuoteMatcherTest extends TestCase
{
    private const CART_CHANGED = 'cart changed after Svea\'s validation (items, quantities, prices or currency)';

    private const SVEA_ORDER_ID = 9001;

    /**
     * Real calculate(), getStored() returns $storedFingerprint for the Svea order
     */
    private QuoteFingerprint&MockObject $fingerprint;

    private ?string $storedFingerprint = null;

    private SveaOrderQuoteMatcher $matcher;

    protected function setUp(): void
    {
        $this->fingerprint = $this->getMockBuilder(QuoteFingerprint::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getStored'])
            ->getMock();
        $this->fingerprint->method('getStored')->willReturnCallback(
            fn (string $sveaOrderId) => $sveaOrderId === (string)self::SVEA_ORDER_ID ? $this->storedFingerprint : null
        );
        $this->matcher = new SveaOrderQuoteMatcher($this->fingerprint);
    }

    public function testStoredFingerprintIsLookedUpByTheSveaOrderId(): void
    {
        $fingerprint = $this->getMockBuilder(QuoteFingerprint::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getStored'])
            ->getMock();
        $fingerprint->expects($this->once())
            ->method('getStored')
            ->with((string)self::SVEA_ORDER_ID)
            ->willReturn(null);

        $quote = $this->makeQuote('SEK', 1.00, [$this->makeItem(1, 'f9-cheap', 1, 1.00)], null);
        (new SveaOrderQuoteMatcher($fingerprint))->getMismatches($quote, $this->makeSveaOrder('SEK', 1.00));
    }

    public function testMatchingQuoteHasNoMismatches(): void
    {
        $items = [$this->makeItem(1, 'f9-cheap', 1, 1.00)];
        $quote = $this->makeQuote('SEK', 1.00, $items, $this->validatedFingerprint('SEK', 1.00, $items));

        $this->assertSame([], $this->matcher->getMismatches($quote, $this->makeSveaOrder('SEK', 1.00)));
    }

    public function testItemsAddedAfterValidationAreCaught(): void
    {
        // The report: 1.00 SEK paid at Svea, 2 x 999.00 SEK added in another tab before the push
        $validated = [$this->makeItem(1, 'f9-cheap', 1, 1.00)];
        $now = [$this->makeItem(1, 'f9-cheap', 1, 1.00), $this->makeItem(2, 'f9-expensive', 2, 1998.00)];
        $quote = $this->makeQuote('SEK', 1999.00, $now, $this->validatedFingerprint('SEK', 1.00, $validated));

        $mismatches = $this->matcher->getMismatches($quote, $this->makeSveaOrder('SEK', 1.00));

        $this->assertSame(['grand total 1999, Svea order 1', self::CART_CHANGED], $mismatches);
    }

    public function testChangedCartWithSameTotalIsCaught(): void
    {
        // Item swapped for another one with the same price: the grand total alone does not show it
        $validated = [$this->makeItem(1, 'sku-a', 1, 100.00)];
        $now = [$this->makeItem(2, 'sku-b', 1, 100.00)];
        $quote = $this->makeQuote('SEK', 100.00, $now, $this->validatedFingerprint('SEK', 100.00, $validated));

        $mismatches = $this->matcher->getMismatches($quote, $this->makeSveaOrder('SEK', 100.00));

        $this->assertSame([self::CART_CHANGED], $mismatches);
    }

    public function testSwitchedCurrencyIsCaught(): void
    {
        $items = [$this->makeItem(1, 'sku-a', 1, 100.00)];
        $quote = $this->makeQuote('EUR', 100.00, $items, $this->validatedFingerprint('SEK', 100.00, $items));

        $mismatches = $this->matcher->getMismatches($quote, $this->makeSveaOrder('SEK', 100.00));

        $this->assertSame(['currency EUR, Svea order SEK', self::CART_CHANGED], $mismatches);
    }

    public function testMissingSveaTotalIsAMismatch(): void
    {
        $items = [$this->makeItem(1, 'sku-a', 1, 100.00)];
        $quote = $this->makeQuote('SEK', 100.00, $items, $this->validatedFingerprint('SEK', 100.00, $items));

        $mismatches = $this->matcher->getMismatches($quote, $this->makeSveaOrder('SEK', null));

        $this->assertSame(['grand total 100, Svea order missing'], $mismatches);
    }

    public function testSveaOrderWithoutStoredFingerprintIsCheckedOnCurrencyAndTotal(): void
    {
        // Validated before the fingerprint was deployed: a changed cart with the same total passes
        $quote = $this->makeQuote('SEK', 100.00, [$this->makeItem(2, 'sku-b', 1, 100.00)], null);
        $this->assertSame([], $this->matcher->getMismatches($quote, $this->makeSveaOrder('SEK', 100.00)));

        // The currency and the grand total are still checked
        $quote = $this->makeQuote('EUR', 1999.00, [$this->makeItem(2, 'sku-b', 1, 1999.00)], null);
        $this->assertSame(
            ['currency EUR, Svea order SEK', 'grand total 1999, Svea order 1'],
            $this->matcher->getMismatches($quote, $this->makeSveaOrder('SEK', 1.00))
        );
    }

    /**
     * The fingerprint ValidateOrder would have stored for this cart
     *
     * @param Item[] $items
     */
    private function validatedFingerprint(string $currency, float $grandTotal, array $items): string
    {
        return $this->fingerprint->calculate($this->buildQuote($currency, $grandTotal, $items));
    }

    /**
     * @param Item[] $items
     */
    private function makeQuote(string $currency, float $grandTotal, array $items, ?string $storedFingerprint): Quote
    {
        // Stored for the Svea order, not on the quote
        $this->storedFingerprint = $storedFingerprint;

        return $this->buildQuote($currency, $grandTotal, $items);
    }

    /**
     * @param Item[] $items
     */
    private function buildQuote(string $currency, float $grandTotal, array $items): Quote
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAllVisibleItems', 'getId'])
            ->getMock();
        $quote->method('getAllVisibleItems')->willReturn($items);
        $quote->method('getId')->willReturn(12);
        $quote->setData([
            'quote_currency_code' => $currency,
            'grand_total' => $grandTotal,
        ]);

        return $quote;
    }

    private function makeItem(int $id, string $sku, float $qty, float $rowTotalInclTax): Item
    {
        $item = $this->getMockBuilder(Item::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'isDeleted'])
            ->getMock();
        $item->method('getId')->willReturn($id);
        $item->method('isDeleted')->willReturn(false);
        $item->setData([
            'sku' => $sku,
            'qty' => $qty,
            'row_total_incl_tax' => $rowTotalInclTax,
            'discount_amount' => 0.00,
        ]);

        return $item;
    }

    private function makeSveaOrder(string $currency, ?float $total): GetOrderResponse
    {
        $merchantData = ['quote_id' => 12, 'client_order_number' => '000000017'];
        if ($total !== null) {
            $merchantData['total'] = $total;
        }

        return new GetOrderResponse((string)json_encode([
            'OrderId' => self::SVEA_ORDER_ID,
            'Status' => 'Final',
            'Currency' => $currency,
            'MerchantData' => json_encode($merchantData),
            'Cart' => ['Items' => []],
        ]));
    }
}
