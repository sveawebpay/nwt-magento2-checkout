<?php declare(strict_types=1);

namespace Svea\Checkout\Service;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Magento\Quote\Model\Quote;
use Psr\Log\LoggerInterface;
use Svea\Checkout\Api\PushRepositoryInterface;
use Svea\Checkout\Model\Client\DTO\GetOrderResponse;

/**
 * Runs once when the Magento order is refused because the quote no longer matches the paid Svea order
 * (SC-325). The shopper has paid, but there is no Magento order, so the shop must find out without
 * reading the log, and the changed cart must not be paid a second time.
 *
 * Every step is attempted on its own: one failing step must not stop the others.
 */
class RefusedPaymentHandler
{
    /**
     * @var PushRepositoryInterface
     */
    private $pushRepository;

    /**
     * @var NotifierInterface
     */
    private $notifier;

    /**
     * Saves only the quote row: the quote repository would recollect the totals of the changed cart first
     *
     * @var QuoteResource
     */
    private $quoteResource;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param PushRepositoryInterface $pushRepository
     * @param NotifierInterface $notifier
     * @param QuoteResource $quoteResource
     * @param LoggerInterface $logger
     */
    public function __construct(
        PushRepositoryInterface $pushRepository,
        NotifierInterface $notifier,
        QuoteResource $quoteResource,
        LoggerInterface $logger
    ) {
        $this->pushRepository = $pushRepository;
        $this->notifier = $notifier;
        $this->quoteResource = $quoteResource;
        $this->logger = $logger;
    }

    /**
     * @param GetOrderResponse $sveaOrder The paid Svea order
     * @param Quote $quote The quote that no longer matches it
     * @param string $reason What differs
     * @return void
     */
    public function handle(GetOrderResponse $sveaOrder, Quote $quote, string $reason): void
    {
        $details = $this->getDetails($sveaOrder, $quote, $reason);
        $this->logger->error('Refused payment: ' . $details);

        $this->flagPush($sveaOrder, $details);
        $this->notifyAdmin($sveaOrder, $details);
        $this->deactivateQuote($quote);
    }

    /**
     * @param GetOrderResponse $sveaOrder
     * @param Quote $quote
     * @param string $reason
     * @return string
     */
    private function getDetails(GetOrderResponse $sveaOrder, Quote $quote, string $reason): string
    {
        return sprintf(
            'Svea order %s (client order number %s) was paid with %s, but quote %s was changed after Svea\'s'
            . ' validation and no longer matches it: %s. No Magento order was created.',
            $sveaOrder->getOrderId(),
            $sveaOrder->getClientOrderNumber() ?: 'missing',
            $this->getPaidAmount($sveaOrder),
            $quote->getId(),
            $reason
        );
    }

    /**
     * The total the Svea order was last created or updated with, else the sum of its rows
     *
     * @param GetOrderResponse $sveaOrder
     * @return string
     */
    private function getPaidAmount(GetOrderResponse $sveaOrder): string
    {
        $merchantData = $sveaOrder->getMerchantData();
        $total = $merchantData ? $merchantData->getTotal() : null;

        if ($total === null) {
            $rows = $sveaOrder->getCartItems() ?? [];
            if (!$rows) {
                return 'an unknown amount (see the Svea order)';
            }

            // Svea amounts are in minor units, quantities and discount percents in hundredths
            $total = 0.0;
            foreach ($rows as $row) {
                $rowTotal = (float)$row->getUnitPrice() * (float)$row->getQuantity() / 100;
                $rowTotal *= 1 - (float)$row->getDiscountPercent() / 10000;
                $rowTotal -= (float)$row->getDiscountAmount();
                $total += $rowTotal / 100;
            }
        }

        return trim(sprintf('%s %s', number_format((float)$total, 2, '.', ''), (string)$sveaOrder->getCurrency()));
    }

    /**
     * Marks the push, so retries and the confirmation page know the order was refused
     *
     * @param GetOrderResponse $sveaOrder
     * @param string $details
     * @return void
     */
    private function flagPush(GetOrderResponse $sveaOrder, string $details): void
    {
        try {
            $push = $this->pushRepository->get($sveaOrder->getOrderId());
            $push->setError(1);
            $push->setErrorMsg($details);
            $this->pushRepository->save($push);
        } catch (NoSuchEntityException $e) {
            $this->logger->error(sprintf('Refused payment: no push to flag for Svea order %s.', $sveaOrder->getOrderId()));
        } catch (\Exception $e) {
            $this->logger->error(sprintf(
                'Refused payment: could not flag the push for Svea order %s: %s',
                $sveaOrder->getOrderId(),
                $e->getMessage()
            ));
        }
    }

    /**
     * @param GetOrderResponse $sveaOrder
     * @param string $details
     * @return void
     */
    private function notifyAdmin(GetOrderResponse $sveaOrder, string $details): void
    {
        try {
            $this->notifier->addCritical(
                (string)__('Svea payment received without a Magento order (Svea order %1)', $sveaOrder->getOrderId()),
                $details . ' ' . (string)__(
                    'Check the order in Svea and contact the customer: refund the payment or create the order manually.'
                )
            );
        } catch (\Exception $e) {
            $this->logger->error(sprintf(
                'Refused payment: could not add the admin notification for Svea order %s: %s',
                $sveaOrder->getOrderId(),
                $e->getMessage()
            ));
        }
    }

    /**
     * The changed cart must not be paid again
     *
     * @param Quote $quote
     * @return void
     */
    private function deactivateQuote(Quote $quote): void
    {
        try {
            $quote->setIsActive(false);
            $this->quoteResource->save($quote);
        } catch (\Exception $e) {
            $this->logger->error(sprintf(
                'Refused payment: could not deactivate quote %s: %s',
                $quote->getId(),
                $e->getMessage()
            ));
        }
    }
}
