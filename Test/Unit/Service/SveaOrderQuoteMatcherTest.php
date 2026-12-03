<?php declare(strict_types=1);

namespace Svea\Checkout\Test\Unit\Service;

use Magento\Quote\Model\Quote;
use PHPUnit\Framework\TestCase;
use Svea\Checkout\Model\Client\DTO\GetOrderResponse;
use Svea\Checkout\Model\Client\DTO\Order\OrderRow;
use Svea\Checkout\Model\Svea\Items;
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
        $items->method('getQuoteProductRows')->willReturn($rows);

        return new SveaOrderQuoteMatcher($items);
    }

    private function makeQuote(string $currency, float $grandTotal): Quote
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $quote->setData(['quote_currency_code' => $currency, 'grand_total' => $grandTotal]);

        return $quote;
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
