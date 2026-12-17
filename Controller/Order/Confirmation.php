<?php

namespace Svea\Checkout\Controller\Order;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Exception\LocalizedException;
use Svea\Checkout\Model\CheckoutException;
use Svea\Checkout\Model\QuoteMismatchException;

class Confirmation extends Push
{
    /**
     * @return \Magento\Framework\App\ResponseInterface|\Magento\Framework\Controller\ResultInterface
     */
    public function execute()
    {
        $checkout = $this->getSveaCheckout();
        $checkout->setCheckoutContext($this->sveaCheckoutContext);
        $sveaHash = $this->getRequest()->getParam('hash'); // for security!

        // needed by extended class (Push)
        $this->pushRepo = $this->pushRepositoryFactory->create();

        $sveaOrderId = $checkout->getRefHelper()->getSveaOrderId();
        $orderId = null;

        // Svea Order ID missing in session? Try to load quote
        if (!$sveaOrderId) {
            $quoteId = $this->getRequest()->getParam('quote_id');
            if (!$quoteId) {
                return $this->returnMissingIdError();
            }

            try {
                $quote = $this->loadQuote($quoteId);
            } catch (CheckoutException $e) {
                return $this->returnMissingIdError(null, $quoteId);
            }

            // Without a session, the quote hash is the only proof that the
            // requester is the customer Svea redirected here.
            if (!is_string($sveaHash) || $sveaHash === ''
                || !hash_equals((string)$quote->getSveaHash(), $sveaHash)
            ) {
                return $this->returnMissingIdError(null, $quoteId);
            }

            // Quotes hashed before getSveaHash() became random still carry
            // sha1(client order number), which can be guessed. Refuse them
            // whatever the state of their Svea session: an order with a live
            // session is still created by the push.
            if ($checkout->getRefHelper()->isLegacySveaHash($quote)) {
                return $this->returnMissingIdError(null, $quoteId);
            }

            $sveaOrderId = $quote->getSveaOrderId();
            $orderId = $quote->getReservedOrderId();
        }

        if (!$sveaOrderId) {
            return $this->returnMissingIdError($orderId, $quoteId);
        }

        $push = null;
        for ($i = 0; $i<4;$i++) {
            try {
                $push = $this->pushRepo->get($sveaOrderId);
                // stop waiting when the order is created, or was refused because the quote changed
                if ($push->getOrderId() || $push->getError()) {
                   break;
                }
            } catch (NoSuchEntityException $e) {
                // do nothing
                $push = null;
            }

            // sleep for 5 seconds, we wait for the push!
            sleep(5);
        }

        $jofabLastOrderId = $this->checkMagentoOrderBySveaId($sveaOrderId);

        // the push should have been created in validateOrder, should be long before we are here...
        if ((!$jofabLastOrderId && !$push) ) {
            $checkout->getLogger()->error(sprintf("Confirmation Error: Could not create order. No push found.Svea order id: %s.", $sveaOrderId));
            $this->messageManager->addErrorMessage(sprintf("Could not create order. Please contact the website admin. Svea Order ID: %s.", $sveaOrderId));
            return $this->_redirect('*');
        }

        // the order was refused because the quote changed after Svea's validation, but the payment went through
        if (!$jofabLastOrderId && !$push->getOrderId() && $push->getError()) {
            return $this->returnRefusedPayment($sveaOrderId, (string)$push->getErrorMsg());
        }

        // if the push hasn't created an order yet, (we have waited 20 seconds), we will try to create the order here!
        if ($push->getOrderId()) {
            $lastOrderId = $push->getOrderId();
        } elseif ($jofabLastOrderId) {
            $lastOrderId = $jofabLastOrderId;
        } else {
            try {
                $lastOrderId = $this->tryToCreateOrder($sveaOrderId, $sveaHash);
                if (!$lastOrderId) {
                    throw new LocalizedException(__('Could not create order'));
                }
            } catch (QuoteMismatchException $e) {
                return $this->returnRefusedPayment($sveaOrderId, $e->getMessage());
            } catch (\Exception $e) {
                $checkout->getLogger()->error(sprintf("Confirmation Error: Could not create order, push id: %s svea order id: %s. Error: %s", $push->getId(), $sveaOrderId, $e->getMessage()));
                $this->messageManager->addErrorMessage(sprintf("Could not create order. Please contact the website admin, with this push id: %s and this order id: %s.", $push->getId(), $sveaOrderId));
                return $this->_redirect('*');
            }
        }


        // try load order by id
        try {
            $order = $this->loadOrder($lastOrderId);
        } catch (\Exception $e) {
            // If there is an order, but we couldn't load it due to technical problems, this could in worst cases lead to the user places an new order...

            $checkout->getLogger()->error(sprintf("Confirmation Error: Could not load Order, push id: %s last order id: %s. Error: %s", $push->getId(), $lastOrderId, $e->getMessage()));
            $this->messageManager->addErrorMessage(sprintf("Could not continue. Please contact the website admin, with this push id: %s and this order id: %s.", $push->getId(), $lastOrderId));
            return $this->_redirect('*');
        }


        // unset our checkout sessions
        $this->getSveaCheckout()->getRefHelper()->unsetSessions(true, true);
        // clear old sessions
        $session = $this->getCheckoutSession();
        $session->clearHelperData();
        $session->clearQuote()->clearStorage();

        // add order information to the session
        $session
            ->setLastOrderId($order->getId())
            ->setLastRealOrderId($order->getIncrementId())
            ->setLastOrderStatus($order->getStatus());

        // we set new sessions
        $session
            ->setSveaOrderId($sveaOrderId) // we need this in the success page
            ->setLastQuoteId($order->getQuoteId()) // we need this in the success page
            ->setLastSuccessQuoteId($order->getQuoteId());

        if ($this->sveaCheckoutContext->getHelper()->isLegacySuccessPageEnabled()) {
            return $this->_redirect('*/*/success');
        }

        return $this->_redirect('checkout/onepage/success');
    }

    /**
     * @param $sveaOrderId
     *
     * @return bool
     */
    private function checkMagentoOrderBySveaId($sveaOrderId)
    {
        $orderCollection = $this->sveaCheckoutContext->getOrderCollectionFactory()->create();
        $orderCollection
            ->addFieldToFilter('svea_order_id', ['eq' => $sveaOrderId])
            ->load();

        return $orderCollection->count() ? $orderCollection->getFirstItem()->getId() : null;
    }

    /**
     * The shopper has paid, but the Magento order was refused because the cart changed during the payment.
     * Never send the shopper back to the checkout: that would invite a second payment for the changed cart.
     *
     * @param int|string $sveaOrderId
     * @param string $reason
     * @return ResponseInterface
     */
    private function returnRefusedPayment($sveaOrderId, string $reason)
    {
        $this->getSveaCheckout()->getLogger()->error(sprintf(
            'Confirmation: Svea order %s is paid, but the Magento order was refused: %s',
            $sveaOrderId,
            $reason
        ));

        // unset our checkout sessions and drop the changed quote, like after a successful order
        $this->getSveaCheckout()->getRefHelper()->unsetSessions(true, true);
        $session = $this->getCheckoutSession();
        $session->clearHelperData();
        $session->clearQuote()->clearStorage();

        $this->messageManager->addWarningMessage(__(
            'We have received your payment (Svea order %1), but your cart was changed during the payment, so we could not complete the order automatically. Our customer service will contact you. Please do not pay again.',
            $sveaOrderId
        ));

        return $this->_redirect('checkout/cart');
    }

    /**
     * @param string|null $orderId
     * @param int|null $quoteId
     * @return ResponseInterface
     */
    private function returnMissingIdError($orderId = null, $quoteId = null)
    {
        $checkout = $this->getSveaCheckout();
        $logMessage = 'Confirmation Error: Svea Order ID not found.';

        if (null !== $orderId) {
            $logMessage .= sprintf(' Order ID: %s', $orderId);
        }

        if (null !== $quoteId) {
            $logMessage .= sprintf(' Quote ID: %s', $quoteId);
        }

        $checkout->getLogger()->error($logMessage);
        $customerMessage =
            'We are sorry, there may have been a problem with your order. Please contact our customer support.';

        if (null !== $orderId) {
            $customerMessage = rtrim($customerMessage, '.');
            $customerMessage .= sprintf(' with this order id: %s', $orderId);
        }

        $this->messageManager->addErrorMessage($customerMessage);
        return $this->_redirect('*');
    }

    /**
     * Only works for >= 2.3.0
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
    */
}
