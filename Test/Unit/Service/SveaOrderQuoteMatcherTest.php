<?php declare(strict_types=1);

namespace Svea\Checkout\Test\Unit\Service;

use Magento\Catalog\Helper\Product\Configuration;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Tax\Model\Calculation;
use PHPUnit\Framework\TestCase;
use Svea\Checkout\Helper\Data;
use Svea\Checkout\Helper\GiftCard;
use Svea\Checkout\Model\Client\DTO\GetOrderResponse;
use Svea\Checkout\Model\Client\DTO\Order\OrderRow;
use Svea\Checkout\Model\Svea\Items;
use Svea\Checkout\Model\Svea\ItemsFactory;
use Svea\Checkout\Service\SveaOrderQuoteMatcher;

/**
 * SC-325: the push must not create a Magento order from a quote that was changed after Svea's
 * validation callback (items added in another tab, currency switched).
 */
class SveaOrderQuoteMatcherTest extends TestCase
{
    public function testMatchingQuoteHasNoMismatches(): void
    {
        $quote = $this->makeQuote('SEK', 1.00);
        $sveaOrder = $this->makeSveaOrder('SEK', 1.00, [['f9-cheap', 100, 100]]);

        $this->assertSame([], $this->makeMatcher([['f9-cheap', 100, 100]])->getMismatches($quote, $sveaOrder));
    }

    public function testItemsAddedAfterValidationAreCaught(): void
    {
        // The report: 1.00 SEK paid at Svea, 2 x 999.00 SEK added in another tab before the push
        $quote = $this->makeQuote('SEK', 1999.00);
        $sveaOrder = $this->makeSveaOrder('SEK', 1.00, [['f9-cheap', 100, 100]]);

        $mismatches = $this->makeMatcher([['f9-cheap', 100, 100], ['f9-expensive', 200, 99900]])
            ->getMismatches($quote, $sveaOrder);

        $this->assertSame(['grand total 1999, Svea order 1', 'f9-expensive quantity 2, Svea order 0'], $mismatches);
    }

    public function testSwappedItemWithSameTotalIsCaught(): void
    {
        $quote = $this->makeQuote('SEK', 100.00);
        $sveaOrder = $this->makeSveaOrder('SEK', 100.00, [['sku-a', 100, 10000]]);

        $mismatches = $this->makeMatcher([['sku-b', 100, 10000]])->getMismatches($quote, $sveaOrder);

        $this->assertSame(['sku-b quantity 1, Svea order 0'], $mismatches);
    }

    public function testChangedQuantityIsCaught(): void
    {
        $quote = $this->makeQuote('SEK', 100.00);
        $sveaOrder = $this->makeSveaOrder('SEK', 100.00, [['sku-a', 100, 10000]]);

        $mismatches = $this->makeMatcher([['sku-a', 300, 10000]])->getMismatches($quote, $sveaOrder);

        $this->assertSame(['sku-a quantity 3, Svea order 1'], $mismatches);
    }

    public function testSwitchedCurrencyIsCaught(): void
    {
        $quote = $this->makeQuote('EUR', 100.00);
        $sveaOrder = $this->makeSveaOrder('SEK', 100.00, [['sku-a', 100, 10000]]);

        $mismatches = $this->makeMatcher([['sku-a', 100, 10000]])->getMismatches($quote, $sveaOrder);

        $this->assertSame(['currency EUR, Svea order SEK'], $mismatches);
    }

    public function testMissingSveaTotalIsAMismatch(): void
    {
        $quote = $this->makeQuote('SEK', 100.00);
        $sveaOrder = $this->makeSveaOrder('SEK', null, [['sku-a', 100, 10000]]);

        $mismatches = $this->makeMatcher([['sku-a', 100, 10000]])->getMismatches($quote, $sveaOrder);

        $this->assertSame(['grand total 100, Svea order missing'], $mismatches);
    }

    public function testChangedUnitPriceIsCaught(): void
    {
        // A price change offset by a new discount keeps the grand total, but the rows no longer match
        $quote = $this->makeQuote('SEK', 100.00);
        $sveaOrder = $this->makeSveaOrder('SEK', 100.00, [['sku-a', 100, 10000]]);

        $mismatches = $this->makeMatcher([['sku-a', 100, 15000]])->getMismatches($quote, $sveaOrder);

        $this->assertSame(['sku-a unit price 150, Svea order 100'], $mismatches);
    }

    public function testNonProductSveaRowsAreIgnored(): void
    {
        // Shipping, discount and invoice fee rows are in the Svea order but are not quote product rows
        $quote = $this->makeQuote('SEK', 149.00);
        $sveaOrder = $this->makeSveaOrder('SEK', 149.00, [
            ['sku-a', 100, 10000],
            ['shipping_flatrate', 100, 4900],
            ['discount25', 100, -1000],
            ['invoice-fee', 100, 1000],
        ]);

        $this->assertSame([], $this->makeMatcher([['sku-a', 100, 10000]])->getMismatches($quote, $sveaOrder));
    }

    public function testRealItemsRowsMatchTheRowsSentToSvea(): void
    {
        // The rows are built like the rows sent to Svea: duplicate SKUs get the quote item id as suffix
        $quoteItems = [
            $this->makeQuoteItem(5, 'TSHIRT', 1, 125),
            $this->makeQuoteItem(6, 'TSHIRT', 2, 150),
            $this->makeQuoteItem(7, 'MUG', 3, 50),
        ];
        $quote = $this->makeQuote('SEK', 575.00, $quoteItems);
        $sveaOrder = $this->makeSveaOrder('SEK', 575.00, [
            ['TSHIRT-5', 100, 12500],
            ['TSHIRT-6', 200, 15000],
            ['MUG', 300, 5000],
        ]);

        $this->assertSame([], $this->makeMatcherWithRealItems()->getMismatches($quote, $sveaOrder));
    }

    public function testEachCheckUsesANewItemsInstance(): void
    {
        $factory = $this->createMock(ItemsFactory::class);
        $factory->expects($this->exactly(2))->method('create')
            ->willReturnCallback(fn () => $this->makeItems());
        $matcher = new SveaOrderQuoteMatcher($factory);

        $first = $this->makeQuote('SEK', 10.00, [$this->makeQuoteItem(1, 'FIRST', 1, 10)]);
        $second = $this->makeQuote('SEK', 20.00, [$this->makeQuoteItem(2, 'SECOND', 1, 20)]);

        $this->assertSame([], $matcher->getMismatches($first, $this->makeSveaOrder('SEK', 10.00, [['FIRST', 100, 1000]])));
        // Rows of the first check must not leak into the second
        $this->assertSame([], $matcher->getMismatches($second, $this->makeSveaOrder('SEK', 20.00, [['SECOND', 100, 2000]])));
    }

    public function testEmptyQuoteBuildsNoRows(): void
    {
        $factory = $this->createMock(ItemsFactory::class);
        $factory->expects($this->never())->method('create');

        $quote = $this->makeQuote('SEK', 0.00, []);
        $sveaOrder = $this->makeSveaOrder('SEK', 100.00, [['sku-a', 100, 10000]]);

        // Only the grand total differs: a product missing from the quote is caught there
        $this->assertSame(['grand total 0, Svea order 100'], (new SveaOrderQuoteMatcher($factory))->getMismatches($quote, $sveaOrder));
    }

    /**
     * @param array<array{0: string, 1: int, 2: int}> $quoteRows article number, quantity (x100), unit price (x100)
     */
    private function makeMatcher(array $quoteRows): SveaOrderQuoteMatcher
    {
        $rows = array_map(
            fn (array $row) => (new OrderRow())->setArticleNumber($row[0])->setQuantity($row[1])->setUnitPrice($row[2]),
            $quoteRows
        );
        $items = $this->createStub(Items::class);
        $items->method('addItems')->willReturnSelf();
        $items->method('getCart')->willReturn($rows);
        $factory = $this->createStub(ItemsFactory::class);
        $factory->method('create')->willReturn($items);

        return new SveaOrderQuoteMatcher($factory);
    }

    private function makeMatcherWithRealItems(): SveaOrderQuoteMatcher
    {
        $factory = $this->createStub(ItemsFactory::class);
        $factory->method('create')->willReturnCallback(fn () => $this->makeItems());

        return new SveaOrderQuoteMatcher($factory);
    }

    private function makeItems(): Items
    {
        return new Items(
            $this->createStub(Data::class),
            $this->createStub(Configuration::class),
            $this->createStub(Calculation::class),
            $this->createStub(GiftCard::class)
        );
    }

    /**
     * @param Item[]|null $quoteItems null = one item (the rows come from the stubbed Items)
     */
    private function makeQuote(string $currency, float $grandTotal, ?array $quoteItems = null): Quote
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAllVisibleItems'])
            ->getMock();
        $quote->method('getAllVisibleItems')->willReturn($quoteItems ?? [$this->createStub(Item::class)]);
        $quote->setData(['quote_currency_code' => $currency, 'grand_total' => $grandTotal]);

        return $quote;
    }

    private function makeQuoteItem(int $id, string $sku, float $qty, float $priceInclTax): Item
    {
        $item = $this->getMockBuilder(Item::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getProduct', 'getChildren', 'getParentItem', 'isDeleted'])
            ->getMock();
        $item->method('getId')->willReturn($id);
        $item->method('getChildren')->willReturn([]);
        $item->method('getParentItem')->willReturn(null);
        $item->method('isDeleted')->willReturn(false);
        $item->setData([
            'sku' => $sku,
            'name' => $sku,
            'product_type' => 'simple',
            'qty' => $qty,
            'price_incl_tax' => $priceInclTax,
            'tax_percent' => 25,
        ]);

        return $item;
    }

    /**
     * @param array<array{0: string, 1: int, 2: int}> $rows article number, quantity (x100), unit price (x100)
     */
    private function makeSveaOrder(string $currency, ?float $total, array $rows): GetOrderResponse
    {
        $merchantData = ['quote_id' => 12, 'client_order_number' => '000000017'];
        if ($total !== null) {
            $merchantData['total'] = $total;
        }

        $items = [];
        foreach ($rows as $i => [$articleNumber, $quantity, $unitPrice]) {
            $items[] = [
                'ArticleNumber' => $articleNumber,
                'Name' => $articleNumber,
                'Quantity' => $quantity,
                'UnitPrice' => $unitPrice,
                'Unit' => 'st',
                'DiscountPercent' => 0,
                'VatPercent' => 2500,
                'TemporaryReference' => null,
                'RowNumber' => $i + 1,
                'MerchantData' => null,
            ];
        }

        return new GetOrderResponse((string)json_encode([
            'OrderId' => 9001,
            'Status' => 'Final',
            'Currency' => $currency,
            'MerchantData' => json_encode($merchantData),
            'Cart' => ['Items' => $items],
        ]));
    }
}
