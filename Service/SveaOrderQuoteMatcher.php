<?php declare(strict_types=1);

namespace Svea\Checkout\Service;

use Magento\Quote\Model\Quote;
use Svea\Checkout\Model\Client\DTO\GetOrderResponse;

/**
 * Checks that the quote still matches the Svea order the customer paid, right before the Magento order
 * is created from it. Svea's validation callback runs once, before the payment, and the cart can be
 * changed after that (another tab, currency switch) without the Svea order being updated.
 *
 * Three checks: the currency and the grand total against the Svea order, and the cart against the
 * fingerprint ValidateOrder stored when Svea's validation accepted it. The fingerprint catches changes
 * that keep the grand total (swapped item, changed quantity or price offset by a discount).
 *
 * The fingerprint is keyed by the Svea order, in its own table (svea_validated_cart), so a store switch,
 * which deletes the svea_checkout_session rows, does not drop it.
 *
 * Svea orders validated before the fingerprint existed have none stored: for them only the currency and
 * the grand total are checked, so orders in progress during the deploy are not refused.
 */
class SveaOrderQuoteMatcher
{
    /**
     * @var QuoteFingerprint
     */
    private $quoteFingerprint;

    /**
     * @param QuoteFingerprint $quoteFingerprint
     */
    public function __construct(QuoteFingerprint $quoteFingerprint)
    {
        $this->quoteFingerprint = $quoteFingerprint;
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

        $validatedFingerprint = $this->quoteFingerprint->getStored((string)$sveaOrder->getOrderId());
        if ($validatedFingerprint !== null
            && !hash_equals($validatedFingerprint, $this->quoteFingerprint->calculate($quote))
        ) {
            $mismatches[] = 'cart changed after Svea\'s validation (items, quantities, prices or currency)';
        }

        return $mismatches;
    }
}
