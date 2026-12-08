<?php declare(strict_types=1);

namespace Svea\Checkout\Service;

use Magento\Quote\Model\Quote;
use Svea\Checkout\Model\Client\DTO\GetOrderResponse;
use Svea\Checkout\Model\Svea\ItemsFactory;

/**
 * Checks that the quote still matches the Svea order the customer paid, right before the Magento order
 * is created from it. Svea's validation callback runs once, before the payment, and the cart can be
 * changed after that (another tab, currency switch) without the Svea order being updated.
 *
 * The row check is one-way: every quote product must be in the Svea order with the same quantity and unit
 * price. A product removed from the cart (or left only in the Svea order) is caught by the grand total.
 */
class SveaOrderQuoteMatcher
{
    /**
     * @var ItemsFactory
     */
    private $itemsFactory;

    /**
     * @param ItemsFactory $itemsFactory A new Items per check: Items is a stateful shared service
     */
    public function __construct(ItemsFactory $itemsFactory)
    {
        $this->itemsFactory = $itemsFactory;
    }

    /**
     * @param Quote $quote
     * @param GetOrderResponse $sveaOrder
     * @return string[] What differs, empty when the quote matches the Svea order
     */
    public function getMismatches(Quote $quote, GetOrderResponse $sveaOrder): array
    {
        $mismatches = [];

        $quoteCurrency = strtoupper((string)$quote->getQuoteCurrencyCode());
        $sveaCurrency = strtoupper((string)$sveaOrder->getCurrency());
        if ($quoteCurrency !== $sveaCurrency) {
            $mismatches[] = sprintf('currency %s, Svea order %s', $quoteCurrency, $sveaCurrency);
        }

        // The total the Svea order was last created or updated with, the same value ValidateOrder checks
        $merchantData = $sveaOrder->getMerchantData();
        $sveaTotal = $merchantData ? $merchantData->getTotal() : null;
        $quoteTotal = round((float)$quote->getGrandTotal(), 2);
        if ($sveaTotal === null || abs($quoteTotal - round((float)$sveaTotal, 2)) > 0.001) {
            $mismatches[] = sprintf('grand total %s, Svea order %s', $quoteTotal, $sveaTotal ?? 'missing');
        }

        $sveaRows = [];
        foreach ($sveaOrder->getCartItems() ?? [] as $sveaRow) {
            $articleNumber = (string)$sveaRow->getArticleNumber();
            $sveaRows[$articleNumber] = [
                'qty' => ($sveaRows[$articleNumber]['qty'] ?? 0) + (int)$sveaRow->getQuantity(),
                'price' => (int)round((float)$sveaRow->getUnitPrice()),
            ];
        }

        // The rows the quote gives now, built like the rows sent to Svea (same article numbers and quantities).
        // Items fails on an empty item list (duplicate SKU check), so an empty cart has no rows.
        $quoteItems = $quote->getAllVisibleItems();
        $quoteRows = $quoteItems ? $this->itemsFactory->create()->addItems($quoteItems)->getCart() : [];

        foreach ($quoteRows as $quoteRow) {
            $articleNumber = (string)$quoteRow->getArticleNumber();
            $quoteQty = (int)$quoteRow->getQuantity();
            $sveaQty = $sveaRows[$articleNumber]['qty'] ?? 0;
            if ($quoteQty !== $sveaQty) {
                $mismatches[] = sprintf('%s quantity %s, Svea order %s', $articleNumber, $quoteQty / 100, $sveaQty / 100);
                continue;
            }

            $quotePrice = (int)round((float)$quoteRow->getUnitPrice());
            if ($quotePrice !== $sveaRows[$articleNumber]['price']) {
                $mismatches[] = sprintf(
                    '%s unit price %s, Svea order %s',
                    $articleNumber,
                    $quotePrice / 100,
                    $sveaRows[$articleNumber]['price'] / 100
                );
            }
        }

        return $mismatches;
    }
}
