<?php declare(strict_types=1);

namespace Svea\Checkout\Service;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;

/**
 * A hash of the parts of the cart the shopper pays for: currency, grand total and every visible item
 * (id, SKU, quantity, row total incl. tax, discount). ValidateOrder stores it when Svea's validation
 * callback accepts the cart; the push compares it with the cart it creates the order from (SC-325).
 *
 * Built from the quote only, on purpose not from the rows sent to Svea, so order creation does not
 * depend on the Svea item collector.
 */
class QuoteFingerprint
{
    public const COLUMN = 'svea_validated_fingerprint';

    /**
     * Writes only the fingerprint column: saving the quote would recollect the totals first
     *
     * @var QuoteResource
     */
    private $quoteResource;

    /**
     * @param QuoteResource $quoteResource
     */
    public function __construct(QuoteResource $quoteResource)
    {
        $this->quoteResource = $quoteResource;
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
     * Stores the fingerprint of the quote as it is now
     *
     * @param Quote $quote
     * @return void
     */
    public function store(Quote $quote): void
    {
        $fingerprint = $this->calculate($quote);

        $this->quoteResource->getConnection()->update(
            $this->quoteResource->getMainTable(),
            [self::COLUMN => $fingerprint],
            ['entity_id = ?' => (int)$quote->getId()]
        );
        $quote->setData(self::COLUMN, $fingerprint);
    }

    /**
     * @param Quote $quote
     * @return string|null null when the quote was never validated with a fingerprint
     */
    public function getStored(Quote $quote): ?string
    {
        $fingerprint = (string)$quote->getData(self::COLUMN);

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
