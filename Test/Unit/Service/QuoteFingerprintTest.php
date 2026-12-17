<?php declare(strict_types=1);

namespace Svea\Checkout\Test\Unit\Service;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use PHPUnit\Framework\TestCase;
use Svea\Checkout\Service\QuoteFingerprint;

/**
 * SC-325: the fingerprint ValidateOrder stores must change with every cart change the shopper pays for,
 * and only with those.
 */
class QuoteFingerprintTest extends TestCase
{
    private QuoteFingerprint $fingerprint;

    protected function setUp(): void
    {
        $this->fingerprint = new QuoteFingerprint($this->createStub(QuoteResource::class));
    }

    public function testSameCartGivesSameFingerprint(): void
    {
        $first = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, $this->makeItems()));
        $second = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, $this->makeItems()));

        $this->assertSame($first, $second);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
    }

    public function testAddedItemChangesFingerprint(): void
    {
        $items = $this->makeItems();
        $before = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, $items));

        $items[] = $this->makeItem(3, 'SKU-C', 1, 999.00);
        $after = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, $items));

        $this->assertNotSame($before, $after);
    }

    public function testChangedQuantityChangesFingerprint(): void
    {
        $before = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, [$this->makeItem(1, 'SKU-A', 1, 100.00)]));
        $after = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, [$this->makeItem(1, 'SKU-A', 2, 100.00)]));

        $this->assertNotSame($before, $after);
    }

    public function testChangedRowTotalChangesFingerprint(): void
    {
        $before = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, [$this->makeItem(1, 'SKU-A', 1, 100.00)]));
        $after = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, [$this->makeItem(1, 'SKU-A', 1, 150.00)]));

        $this->assertNotSame($before, $after);
    }

    public function testChangedDiscountChangesFingerprint(): void
    {
        $before = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, [$this->makeItem(1, 'SKU-A', 1, 100.00)]));
        $after = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, [$this->makeItem(1, 'SKU-A', 1, 100.00, 10.00)]));

        $this->assertNotSame($before, $after);
    }

    public function testChangedCurrencyChangesFingerprint(): void
    {
        $before = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, $this->makeItems()));
        $after = $this->fingerprint->calculate($this->makeQuote('EUR', 249.00, $this->makeItems()));

        $this->assertNotSame($before, $after);
    }

    public function testChangedGrandTotalChangesFingerprint(): void
    {
        $before = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, $this->makeItems()));
        $after = $this->fingerprint->calculate($this->makeQuote('SEK', 299.00, $this->makeItems()));

        $this->assertNotSame($before, $after);
    }

    public function testCurrencyCaseAndRoundingNoiseAreIgnored(): void
    {
        $before = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, [$this->makeItem(1, 'SKU-A', 1, 100.00)]));
        $after = $this->fingerprint->calculate($this->makeQuote('sek', 249.0000001, [$this->makeItem(1, 'SKU-A', 1.0, 100.0000001)]));

        $this->assertSame($before, $after);
    }

    public function testItemOrderIsIrrelevant(): void
    {
        $items = $this->makeItems();
        $before = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, $items));
        $after = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, array_reverse($items)));

        $this->assertSame($before, $after);
    }

    public function testDeletedItemsAreIgnored(): void
    {
        $items = $this->makeItems();
        $before = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, $items));

        $items[] = $this->makeItem(3, 'SKU-C', 1, 999.00, 0.00, true);
        $after = $this->fingerprint->calculate($this->makeQuote('SEK', 249.00, $items));

        $this->assertSame($before, $after);
    }

    public function testStoreWritesOnlyTheFingerprintColumn(): void
    {
        $quote = $this->makeQuote('SEK', 249.00, $this->makeItems());
        $expected = $this->fingerprint->calculate($quote);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->once())
            ->method('update')
            ->with('quote', ['svea_validated_fingerprint' => $expected], ['entity_id = ?' => 12])
            ->willReturn(1);
        $quoteResource = $this->createMock(QuoteResource::class);
        $quoteResource->method('getConnection')->willReturn($connection);
        $quoteResource->method('getMainTable')->willReturn('quote');
        $quoteResource->expects($this->never())->method('save');

        (new QuoteFingerprint($quoteResource))->store($quote);

        $this->assertSame($expected, $quote->getData('svea_validated_fingerprint'));
    }

    public function testGetStoredReadsTheQuoteColumn(): void
    {
        $quote = $this->makeQuote('SEK', 249.00, $this->makeItems());
        $this->assertNull($this->fingerprint->getStored($quote));

        $quote->setData('svea_validated_fingerprint', str_repeat('a', 64));
        $this->assertSame(str_repeat('a', 64), $this->fingerprint->getStored($quote));
    }

    /**
     * @return Item[]
     */
    private function makeItems(): array
    {
        return [
            $this->makeItem(1, 'SKU-A', 1, 100.00),
            $this->makeItem(2, 'SKU-B', 2, 149.00),
        ];
    }

    /**
     * @param Item[] $items
     */
    private function makeQuote(string $currency, float $grandTotal, array $items): Quote
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAllVisibleItems', 'getId'])
            ->getMock();
        $quote->method('getAllVisibleItems')->willReturn($items);
        $quote->method('getId')->willReturn(12);
        $quote->setData(['quote_currency_code' => $currency, 'grand_total' => $grandTotal]);

        return $quote;
    }

    private function makeItem(
        int $id,
        string $sku,
        float $qty,
        float $rowTotalInclTax,
        float $discountAmount = 0.00,
        bool $deleted = false
    ): Item {
        $item = $this->getMockBuilder(Item::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'isDeleted'])
            ->getMock();
        $item->method('getId')->willReturn($id);
        $item->method('isDeleted')->willReturn($deleted);
        $item->setData([
            'sku' => $sku,
            'qty' => $qty,
            'row_total_incl_tax' => $rowTotalInclTax,
            'discount_amount' => $discountAmount,
        ]);

        return $item;
    }
}
