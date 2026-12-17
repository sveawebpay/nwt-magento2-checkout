<?php declare(strict_types=1);

namespace Svea\Checkout\Test\Unit\Service;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use PHPUnit\Framework\TestCase;
use Svea\Checkout\Model\ResourceModel\ValidatedCart as ValidatedCartResource;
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
        $this->fingerprint = new QuoteFingerprint($this->createStub(ValidatedCartResource::class));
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

    public function testStoreUpsertsTheFingerprintBySveaOrderId(): void
    {
        $quote = $this->makeQuote('SEK', 249.00, $this->makeItems());
        $expected = $this->fingerprint->calculate($quote);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->once())
            ->method('insertOnDuplicate')
            ->with(
                'svea_validated_cart',
                ['svea_order_id' => '9001', 'quote_id' => 12, 'fingerprint' => $expected],
                ['quote_id', 'fingerprint']
            )
            ->willReturn(1);

        (new QuoteFingerprint($this->makeResource($connection)))->store($quote, '9001');
    }

    public function testRepeatedValidationOverwritesTheRowOfTheSveaOrder(): void
    {
        // Svea can call the validation more than once for the same order: same key, latest cart wins
        $before = $this->makeQuote('SEK', 249.00, [$this->makeItem(1, 'SKU-A', 1, 249.00)]);
        $after = $this->makeQuote('SEK', 498.00, [$this->makeItem(1, 'SKU-A', 2, 498.00)]);

        $rows = [];
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->exactly(2))
            ->method('insertOnDuplicate')
            ->willReturnCallback(function (string $table, array $data, array $fields) use (&$rows) {
                $this->assertSame('svea_validated_cart', $table);
                $this->assertSame(['quote_id', 'fingerprint'], $fields);
                $rows[$data['svea_order_id']] = $data;
                return 1;
            });
        $fingerprint = new QuoteFingerprint($this->makeResource($connection));

        $fingerprint->store($before, '9001');
        $fingerprint->store($after, '9001');

        $this->assertSame(['9001'], array_map('strval', array_keys($rows)));
        $this->assertSame(
            ['svea_order_id' => '9001', 'quote_id' => 12, 'fingerprint' => $fingerprint->calculate($after)],
            $rows['9001']
        );
    }

    public function testGetStoredReadsTheFingerprintOfTheSveaOrder(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects($this->once())
            ->method('from')
            ->with('svea_validated_cart', ['fingerprint'])
            ->willReturnSelf();
        $select->expects($this->once())
            ->method('where')
            ->with('svea_order_id = ?', '9001')
            ->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects($this->once())->method('fetchOne')->with($select)->willReturn(str_repeat('a', 64));

        $this->assertSame(
            str_repeat('a', 64),
            (new QuoteFingerprint($this->makeResource($connection)))->getStored('9001')
        );
    }

    public function testGetStoredIsNullWhenTheSveaOrderHasNoFingerprint(): void
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturn(false);

        $this->assertNull((new QuoteFingerprint($this->makeResource($connection)))->getStored('9001'));
    }

    private function makeResource(AdapterInterface $connection): ValidatedCartResource
    {
        $resource = $this->createStub(ValidatedCartResource::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getMainTable')->willReturn('svea_validated_cart');

        return $resource;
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
