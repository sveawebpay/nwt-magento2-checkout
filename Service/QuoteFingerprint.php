<?php declare(strict_types=1);

namespace Svea\Checkout\Service;

use Magento\Quote\Model\Quote;
use Svea\Checkout\Model\ResourceModel\ValidatedCart as ValidatedCartResource;

/**
 * A hash of the parts of the cart the shopper pays for: currency, grand total and every visible item
 * (id, SKU, quantity, row total incl. tax, discount). ValidateOrder stores it when Svea's validation
 * callback accepts the cart; the push compares it with the cart it creates the order from (SC-325).
 *
 * Stored per Svea order in svea_validated_cart, not on the quote and not in svea_checkout_session: the
 * store switcher deletes the session rows, which would drop the fingerprint in a store/currency switch.
 *
 * Built from the quote only, on purpose not from the rows sent to Svea, so order creation does not
 * depend on the Svea item collector.
 */
class QuoteFingerprint
{
    /**
     * @var ValidatedCartResource
     */
    private $validatedCartResource;

    /**
     * @param ValidatedCartResource $validatedCartResource
     */
    public function __construct(ValidatedCartResource $validatedCartResource)
    {
        $this->validatedCartResource = $validatedCartResource;
    }

    /**
     * @param Quote $quote
     * @return string sha256, 64 hex characters
     */
    public function calculate(Quote $quote): string
    {
        $items = [];
        foreach ($quote->getAllVisibleItems() as $item) {
            if ($item->isDeleted()) {
                continue;
            }

            $items[] = [
                'id' => (int)$item->getId(),
                'sku' => (string)$item->getSku(),
                'qty' => $this->format((float)$item->getQty(), 4),
                'row_total_incl_tax' => $this->format((float)$item->getRowTotalInclTax(), 2),
                'discount_amount' => $this->format((float)$item->getDiscountAmount(), 2),
            ];
        }
        usort($items, fn (array $a, array $b) => $a['id'] <=> $b['id']);

        $canonical = [
            'currency' => strtoupper((string)$quote->getQuoteCurrencyCode()),
            'grand_total' => $this->format((float)$quote->getGrandTotal(), 2),
            'items' => $items,
        ];

        return hash(
            'sha256',
            (string)json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
        );
    }

    /**
     * Stores the fingerprint of the quote as it is now for the Svea order. Svea can call the validation
     * more than once for the same order: the row of that order is then overwritten.
     *
     * @param Quote $quote
     * @param string $sveaOrderId
     * @return void
     */
    public function store(Quote $quote, string $sveaOrderId): void
    {
        $this->validatedCartResource->getConnection()->insertOnDuplicate(
            $this->validatedCartResource->getMainTable(),
            [
                'svea_order_id' => $sveaOrderId,
                'quote_id' => (int)$quote->getId(),
                'fingerprint' => $this->calculate($quote),
            ],
            ['quote_id', 'fingerprint']
        );
    }

    /**
     * @param string $sveaOrderId
     * @return string|null null when the Svea order was never validated with a fingerprint
     */
    public function getStored(string $sveaOrderId): ?string
    {
        $connection = $this->validatedCartResource->getConnection();
        $select = $connection->select()
            ->from($this->validatedCartResource->getMainTable(), ['fingerprint'])
            ->where('svea_order_id = ?', $sveaOrderId);

        $fingerprint = (string)$connection->fetchOne($select);

        return $fingerprint !== '' ? $fingerprint : null;
    }

    /**
     * @param float $value
     * @param int $decimals
     * @return string
     */
    private function format(float $value, int $decimals): string
    {
        $formatted = number_format(round($value, $decimals), $decimals, '.', '');

        // -0.00 and 0.00 are the same amount
        return (float)$formatted == 0.0 ? number_format(0, $decimals, '.', '') : $formatted;
    }
}
