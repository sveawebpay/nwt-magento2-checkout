<?php declare(strict_types=1);

namespace Svea\Checkout\Test\Unit\Model\Svea;

use Magento\Catalog\Helper\Product\Configuration;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Tax\Model\Calculation;
use PHPUnit\Framework\TestCase;
use Svea\Checkout\Helper\Data;
use Svea\Checkout\Helper\GiftCard;
use Svea\Checkout\Model\Svea\Items;

/**
 * SC-325: the push compares the quote's product rows with the Svea order, so they must get the same
 * article numbers and quantities as the rows sent to Svea, without touching rows already collected.
 */
class ItemsQuoteProductRowsTest extends TestCase
{
    public function testRowsMatchTheRowsSentToSvea(): void
    {
        $quoteItems = [
            $this->makeQuoteItem(5, 'TSHIRT', 1, 125),
            $this->makeQuoteItem(6, 'TSHIRT', 2, 150),
            $this->makeQuoteItem(7, 'MUG', 3, 50),
        ];

        $sentToSvea = $this->makeItems();
        $sentToSvea->addItems($quoteItems);

        $this->assertEquals(
            $this->summarize($sentToSvea->getCart()),
            $this->summarize($this->makeItems()->getQuoteProductRows($this->makeQuote($quoteItems)))
        );
        // Duplicate SKUs get the quote item id as suffix
        $this->assertSame(
            [['TSHIRT-5', 100, 12500], ['TSHIRT-6', 200, 15000], ['MUG', 300, 5000]],
            $this->summarize($sentToSvea->getCart())
        );
    }

    public function testLeavesCollectedRowsAlone(): void
    {
        $items = $this->makeItems();
        $items->addItems([$this->makeQuoteItem(1, 'COLLECTED', 1, 10)]);

        $rows = $items->getQuoteProductRows($this->makeQuote([$this->makeQuoteItem(2, 'OTHER', 1, 20)]));

        $this->assertSame([['OTHER', 100, 2000]], $this->summarize($rows));
        $this->assertSame([['COLLECTED', 100, 1000]], $this->summarize($items->getCart()));
    }

    public function testEmptyQuoteHasNoRows(): void
    {
        $this->assertSame([], $this->makeItems()->getQuoteProductRows($this->makeQuote([])));
    }

    private function summarize(array $rows): array
    {
        return array_values(array_map(
            fn ($row) => [$row->getArticleNumber(), (int)$row->getQuantity(), (int)$row->getUnitPrice()],
            $rows
        ));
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

    private function makeQuote(array $quoteItems): Quote
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAllVisibleItems'])
            ->getMock();
        $quote->method('getAllVisibleItems')->willReturn($quoteItems);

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
}
