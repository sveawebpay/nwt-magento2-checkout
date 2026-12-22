<?php declare(strict_types=1);

namespace Svea\Checkout\Test\Unit\Model\Svea;

use Magento\Catalog\Helper\Product\Configuration;
use Magento\Quote\Model\Quote\Item;
use Magento\Tax\Model\Calculation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Svea\Checkout\Helper\Data;
use Svea\Checkout\Helper\GiftCard;
use Svea\Checkout\Model\Svea\Items;

/**
 * With discounts per item, the row discount sent to Svea must include tax like the unit price, so the
 * rows add up to Magento's grand total for every tax setup.
 *
 * Example: 100 excl. tax, 25 % VAT, 10 % discount.
 */
class ItemsDiscountTaxTest extends TestCase
{
    public static function taxSetupProvider(): array
    {
        return [
            // Magento's defaults: prices and discount excl. tax, tax after discount. Grand total 90 * 1.25.
            'discount excl. tax, tax after discount' => [
                ['price_incl_tax' => 125, 'row_total' => 100, 'row_total_incl_tax' => 125, 'tax_amount' => 22.5,
                 'discount_amount' => 10, 'discount_tax_compensation_amount' => 0],
                112.5,
                1250,
            ],
            // Tax on the full price, the discount carries no VAT. Grand total 125 - 10.
            'tax before discount' => [
                ['price_incl_tax' => 125, 'row_total' => 100, 'row_total_incl_tax' => 125, 'tax_amount' => 25,
                 'discount_amount' => 10, 'discount_tax_compensation_amount' => 0],
                115.0,
                1000,
            ],
            // Prices and discount incl. tax: Magento's discount already includes the VAT. Grand total 125 - 12.5.
            'discount incl. tax' => [
                ['price_incl_tax' => 125, 'row_total' => 100, 'row_total_incl_tax' => 125, 'tax_amount' => 22.5,
                 'discount_amount' => 12.5, 'discount_tax_compensation_amount' => 2.5],
                112.5,
                1250,
            ],
        ];
    }

    #[DataProvider('taxSetupProvider')]
    public function testRowDiscountMatchesGrandTotal(array $amounts, float $grandTotal, int $expectedRowDiscount): void
    {
        $items = $this->makeItems();
        $items->addItems([$this->makeQuoteItem($amounts)]);

        $rows = $items->getCart();
        $row = reset($rows);
        $this->assertEquals($expectedRowDiscount, $row->getDiscountAmount());

        // Throws "The grand total price does not match…" when the rows don't add up.
        $this->assertSame($items, $items->validateTotals($grandTotal));
    }

    #[DataProvider('taxSetupProvider')]
    public function testDiscountRowMatchesGrandTotalWithoutDiscountsPerItem(
        array $amounts,
        float $grandTotal,
        int $expectedDiscount
    ): void {
        // "Discounts per Item: No": one discount row per VAT rate instead of a discount on each row
        $items = $this->makeItems(false);
        $items->addItems([$this->makeQuoteItem($amounts)]);
        $items->addDiscounts('SUMMER10');

        $discountRows = array_values(array_filter(
            $items->getCart(),
            fn ($row) => str_starts_with((string)$row->getArticleNumber(), 'discount')
        ));
        $this->assertCount(1, $discountRows);
        $this->assertEquals(-$expectedDiscount, $discountRows[0]->getUnitPrice());

        $this->assertSame($items, $items->validateTotals($grandTotal));
    }

    private function makeItems(bool $discountsPerItem = true): Items
    {
        $helper = $this->createStub(Data::class);
        $helper->method('getMaximumAmountDiff')->willReturn(0);

        $items = new Items(
            $helper,
            $this->createStub(Configuration::class),
            $this->createStub(Calculation::class),
            $this->createStub(GiftCard::class)
        );
        $property = new \ReflectionProperty(Items::class, 'discountsPerItem');
        $property->setValue($items, $discountsPerItem);

        return $items;
    }

    private function makeQuoteItem(array $amounts): Item
    {
        $item = $this->getMockBuilder(Item::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getProduct', 'getChildren', 'getParentItem', 'isDeleted'])
            ->getMock();
        $item->method('getChildren')->willReturn([]);
        $item->method('getParentItem')->willReturn(null);
        $item->method('isDeleted')->willReturn(false);
        $item->setData([
            'item_id' => 1,
            'sku' => 'TSHIRT',
            'name' => 'T-shirt',
            'product_type' => 'simple',
            'qty' => 1,
            'price' => 100,
            'tax_percent' => 25,
        ] + $amounts);

        return $item;
    }
}
