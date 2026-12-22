<?php

namespace Svea\Checkout\Model;

/**
 * The quote changed after Svea's validation, so the Magento order was refused on purpose (SC-325).
 * The Svea order is paid: the push is flagged and the shop is notified, see RefusedPaymentHandler.
 */
class QuoteMismatchException extends CheckoutException
{
}
