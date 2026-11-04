<?php

namespace Svea\Checkout\Model\Svea;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\AbstractModel;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Sales\Model\Order\Creditmemo\Item as CreditmemoItem;
use Magento\Sales\Model\Order\Invoice\Item as InvoiceItem;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item as OrderItem;
use Svea\Checkout\Model\CheckoutException;
use Svea\Checkout\Model\Client\DTO\Order\OrderRow;
use Svea\Checkout\Helper\GiftCard;

/**
 * Svea (Checkout) Order Items Model
 */

class Items
{
    const PAYMENT_INFO_KEY_DISCOUNTS_PER_ITEM = 'svea_discounts_per_item';

    /**
     * @var \Svea\Checkout\Helper\Data
     */
    protected $_helper;

    /** @var \Magento\Tax\Model\Calculation */
    protected $calculationTool;

    /**
     * GiftCard giftCardHelper
     */
    protected $giftCardHelper;

    /**
     * Catalog product configuration
     *
     * @var \Magento\Catalog\Helper\Product\Configuration
     */
    protected $_productConfig;

    /** @var OrderRow[] $_cart */
    protected $_cart     = [];

    protected $_discounts = [];
    protected $_maxvat = 0;
    protected $_toInvoice = false;
    protected $_itemsArray = [];

    private bool $discountsPerItem = false;

    /**
     * Items constructor.
     * @param \Svea\Checkout\Helper\Data $helper
     * @param \Magento\Catalog\Helper\Product\Configuration $productConfig
     * @param \Magento\Tax\Model\Calculation $calculationTool
     */
    public function __construct(
        \Svea\Checkout\Helper\Data $helper,
        \Magento\Catalog\Helper\Product\Configuration $productConfig,
        \Magento\Tax\Model\Calculation $calculationTool,
        GiftCard $giftCardHelper
    ) {
        $this->_helper = $helper;
        $this->_productConfig = $productConfig;
        $this->calculationTool = $calculationTool;
        $this->giftCardHelper = $giftCardHelper;
    }

    /**
     * @param $items mixed
     * @return $this
     */
    public function addItems($items)
    {
        $isQuote = null;

        $duplicateSkus = $this->getDuplicateSkus($items);
        foreach ($items as $magentoItem) {
            /** @var QuoteItem|InvoiceItem|CreditMemoItem $magentoItem  */
            if (is_null($isQuote)) {
                $isQuote = ($magentoItem instanceof \Magento\Quote\Model\Quote\Item);
            }

            //invoice or creditmemo item
            $oid = $magentoItem->getData('order_item_id');
            if ($oid) {
                $mainItem = $magentoItem->getOrderItem();
            } else {
                //quote or order item
                $mainItem = $magentoItem;
            }

            /** @var QuoteItem|OrderItem $mainItem */
            // ignore these
            if ($mainItem->getParentItemId() || $mainItem->isDeleted()) {
                continue;
            }

            if ($magentoItem instanceof \Magento\Sales\Model\Order\Item) {
                $qty = $magentoItem->getQtyOrdered();
                if ($this->_toInvoice) {
                    $qty -= $magentoItem->getQtyInvoiced();
                }

                $magentoItem->setQty($qty);
            }

            $allItems             = [];
            $bundle               = false;
            $isChildrenCalculated = false;
            $parentQty            = 1;
            $parentComment = null;

            //for bundle product, want to add also the bundle, with price 0 if is children calculated
            if ($mainItem->getProductType() == 'bundle' || ($mainItem->getHasChildren() && $mainItem->isChildrenCalculated())) {
                $bundle               = true;
                $isChildrenCalculated = $mainItem->isChildrenCalculated();
                if ($isChildrenCalculated) {
                    if ($isQuote) {
                        // this is only required in the Quote object (children qty is not parent * children)
                        // its already multiplied in the Order Object
                        $parentQty = $magentoItem->getQty();
                    }
                } else {
                    $allItems[] = $magentoItem; //add bundle product
                    $parentComment         = "Bundle Product";
                }

                $children = $this->getChildrenItems($magentoItem);
                if ($children) {
                    foreach ($children as $child) {
                        if ($child->isDeleted()) {
                            continue;
                        }

                        $allItems[] = $child;
                    }
                }
            } else {
                //simple product
                $allItems[] = $magentoItem;
            }

            // Now we can loop through the items!
            foreach ($allItems as $item) {
                /** @var QuoteItem|InvoiceItem|CreditMemoItem $item */
                $oid = $item->getData('order_item_id');
                $isFullDelivery = null;
                if ($oid) { //invoice or creditmemo item
                    $mainItem = $item->getOrderItem();
                    $isFullDelivery = $mainItem->getQtyOrdered() == $item->getQty();
                } else { //quote or order item
                    $mainItem = $item;
                }

                /** @var QuoteItem|OrderItem $mainItem */
                if ($item instanceof \Magento\Sales\Model\Order\Item) {
                    $qty = $item->getQtyOrdered();
                    if ($this->_toInvoice) {
                        $qty -= $item->getQtyInvoiced();
                    }

                    if ($qty == 0) {
                        continue;
                    }

                    // we set the amount of quantity
                    $item->setQty($qty);
                }

                $addPrices = true;
                if ($bundle) {
                    if (!$mainItem->getParentItemId()) { //main product, add prices if not children calculated
                        $comment = $parentComment;
                        $addPrices = !$isChildrenCalculated;
                    } else { //children, add price only if children calculated
                        $comment = '';
                        $addPrices = $isChildrenCalculated;
                    }
                } else {
                    $comment = [];
                    //add configurable/children information, as comment
                    if ($isQuote) {
                        $options = $this->_productConfig->getOptions($item);
                    } else {
                        $options = null;
                    }

                    if ($options) {
                        foreach ($options as $option) {
                            if (isset($option['label']) && isset($option['value'])) {
                                $comment[] = $option['label'] . ' : ' . $option['value'];
                            }
                        }
                    }

                    $comment = implode('; ', $comment);
                }

                $vat = $this->getItemTaxPercent($mainItem, $addPrices);
                $vat = round($vat, 2);

                // We save the maximum vat rate used. We will use the maximum vat rate on invoice fee and shipping fee.
                if ($vat > $this->_maxvat) {
                    $this->_maxvat = $vat;
                }

                //$items with parent id are children of a bundle product;
                //if !$withPrice, add just bundle product (!$getParentId) with price,
                //the child will be without price (price = 0)

                $qty = $item->getQty();
                if ($isQuote && $item->getParentItemId()) {
                    $qty = $qty*$parentQty; //parentQty will be != 1 only for quote, when item qty need to be multiplied with parent qty (for bundle)
                }

                // If a duplicate SKU, add suffix (sku can be not unique when we have products with options)
                $sku  = $item->getSku();
                if (in_array($sku, $duplicateSkus)) {
                    $sku .= '-' . $this->getSkuSuffix($item);
                }

                $unitPriceInclTaxes = $addPrices ? $this->addZeroes($item->getPriceInclTax()) : 0;

                $orderItem = new OrderRow();
                $orderItem
                    ->setArticleNumber($sku)
                    ->setName($item->getName() . " " . ($comment ? "({$comment})" : ""))
                    ->setUnit("st") // TODO! We need to map these somehow!
                    ->setQuantity($this->addZeroes($qty, 0))
                    ->setVatPercent($this->addZeroes($vat)) // the tax rate i.e 25% (2500)
                    ->setUnitPrice($unitPriceInclTaxes); // incl. tax price per item

                if ($this->discountsPerItem && $item->getDiscountAmount()) {
                    $orderItem->setDiscountAmount($this->addZeroes($this->getItemDiscountInclTax($item, $vat)));
                }

                if (null !== $isFullDelivery) {
                    $orderItem->setFullDelivery($isFullDelivery);
                }

                // add to array
                $this->_cart[$sku] = $orderItem;

                if ($addPrices) {

                    //keep discounts grouped by VAT
                    //if catalog prices include tax, then discount INCLUDE TAX (tax coresponding to that discount is set onto discount_tax_compensation_amount)
                    //if catalog prices exclude tax, alto the discount excl. tax

                    $discountAmount = $item->getDiscountAmount();
                    if ($this->_toInvoice) {
                        $discountAmount -= $item->getDiscountInvoiced(); //remaining discount
                    }

                    if ($discountAmount != 0) {

                        //check if Taxes are applied BEFORE or AFTER the discount
                        //if taxes are applied BEFORE the discount we have row_total_incl_tax = row_total+tax_amount

                        if ($vat != 0 && abs($item->getRowTotalInclTax() - ($item->getRowTotal()+$item->getTaxAmount())) < .001) {
                            //add discount without VAT (is not OK for EU, but, it is customer setting/choice
                            $vat =0;
                        }

                        $discountKey = 'rate-' . $vat;
                        if (!isset($this->_discounts[$discountKey])) {
                            $this->_discounts[$discountKey] = ['rate' => $vat, 'amount' => 0];
                        }

                        if ($vat != 0 && $item->getDiscountTaxCompensationAmount() == 0) { //discount without taxes, we want discount INCL taxes
                            $discountAmount += $discountAmount*$vat/100;
                        }

                        $this->_discounts[$discountKey]['amount'] +=  $discountAmount; //keep products discount, per tax percent
                    }
                }
            }
        }

        return $this;
    }

    /**
     * The row discount as Svea expects it: including tax, like the unit price.
     *
     * Magento stores the discount excluding tax when discounts apply to prices excluding tax, so add the VAT
     * the same way as for the shipping row and the grouped discount rows. When tax is applied before the
     * discount, the discount carries no VAT and is used as it is.
     *
     * @param \Magento\Quote\Model\Quote\Item\AbstractItem|\Magento\Framework\DataObject $item
     * @param float $vat
     * @return float
     */
    private function getItemDiscountInclTax($item, $vat): float
    {
        $discountAmount = (float)$item->getDiscountAmount();
        if ($vat == 0) {
            return $discountAmount;
        }

        $taxAppliedBeforeDiscount =
            abs($item->getRowTotalInclTax() - ($item->getRowTotal() + $item->getTaxAmount())) < .001;
        if ($taxAppliedBeforeDiscount || $item->getDiscountTaxCompensationAmount() != 0) {
            return $discountAmount;
        }

        return $discountAmount + $discountAmount * $vat / 100;
    }

    /**
     * @param $address
     * @return $this
     */
    public function addShipping($address)
    {
        if ($this->_toInvoice && $address->getBaseShippingAmount() <= $address->getBaseShippingInvoiced()) {
            return $this;
        }


        $inclTax = $address->getShippingInclTax();
        $shippingTaxAmount = $address->getShippingTaxAmount();
        $appliedTaxes = $address->getAppliedTaxes();
        $vatPercent = 0;
        if ($shippingTaxAmount > 0 && !empty($appliedTaxes)) {
            foreach ($appliedTaxes as $tax) {
                if ($tax['item_type'] == 'shipping') {
                    $vatPercent = $tax['percent'];
                    break;
                }
            }
            if($vatPercent == 0) {
                $vatPercent = reset($appliedTaxes)['percent'];
            }
        }
        if ($vatPercent > $this->_maxvat) {
            $this->_maxvat = $vatPercent;
        }

        //
        $orderItem = new OrderRow();
        $orderItem
            ->setArticleNumber('shipping_fee')
            ->setName((string)__('Shipping Fee (%1)', $address->getShippingDescription()))
            ->setUnit("st") // TODO! We need to map these somehow!
            ->setQuantity($this->addZeroes(1))
            ->setVatPercent($this->addZeroes($vatPercent)) // the tax rate i.e 25% (2500)
            ->setUnitPrice($this->addZeroes($inclTax)) // incl. tax price per item
            ->setRowTypeIsShippingFee();

        //keep discounts grouped by VAT

        //if catalog prices include tax, then discount INCLUDE TAX (tax coresponding to that discount is set onto shipping_discount_tax_compensation_amount)
        //if catalog prices exclude tax, alto the discount excl. tax

        $discountAmount = $address->getShippingDiscountAmount();

        if ($discountAmount != 0) {

            //check if Taxes are applied BEFORE or AFTER the discount
            //if taxes are applied BEFORE the discount we have shipping_incl_tax = shipping_amount + shipping_tax_amount
            if ($vatPercent != 0 && abs($address->getShippingInclTax() - ($address->getShippingAmount()+$address->getShippingTaxAmount())) < .001) {
                //the taxes are applied BEFORE discount; add discount without VAT (is not OK for EU, but, is customer settings
                $vatPercent =0;
            }

            $discountKey = 'rate-' . $vatPercent;
            if (!isset($this->_discounts[$discountKey])) {
                $this->_discounts[$discountKey] = ['rate' => $vatPercent, 'amount' => 0];
            }

            if ($vatPercent != 0 && $address->getShippingDiscountTaxCompensationAmount() == 0) {   //prices (and discount) EXCL taxes,
                $discountAmount += $discountAmount*$vatPercent/100;
            }

            // set for later
            $this->_discounts[$discountKey]['amount'] += $discountAmount;

            if ($this->discountsPerItem) {
                $orderItem->setDiscountAmount($this->addZeroes($discountAmount));
            }
        }
        // add to array!
        $this->_cart['shipping_fee'] = $orderItem;
        return $this;
    }

    /**
     * @param $invoiceFeeRow OrderROw
     * @param $invoiceFee
     * @param $vatIncluded
     */
    public function addInvoiceFeeItem($invoiceFeeRow)
    {
        $this->_cart[$invoiceFeeRow->getArticleNumber()] = $invoiceFeeRow;
    }

    /**
     * @param array $totals
     */
    public function addTotalsDiscount(array $totals)
    {
        if (! isset($totals['reward'])) {
            return;
        }

        $rewardPoints = abs($totals['reward']->getValue());
        if (!$rewardPoints ) {
            return;
        }

        $reference  = 'reward-points';
        if ($this->_toInvoice) {
            $reference = 'discount-toinvoice';
        }

        $amountInclTax = $this->addZeroes($rewardPoints);

        $orderItem = new OrderRow();
        $orderItem
            ->setArticleNumber($reference)
            ->setName('Reward points')
            ->setUnit("st")
            ->setQuantity($this->addZeroes(1))
            ->setVatPercent($this->addZeroes(0)) // the tax rate i.e 25% (2500)
            ->setUnitPrice(-$amountInclTax); // incl. tax price per item

        $this->_cart[$reference] = $orderItem;

    }

    /**
     * @param $couponCode
     * @return $this
     */
    public function addDiscounts($couponCode)
    {
        // Separate discount rows are only for "Discounts per Item: No"; with "Yes" the rows carry the discount
        if ($this->discountsPerItem) {
            return $this;
        }

        foreach ($this->_discounts as $discount) {
            $vat = $discount['rate'];
            $amountInclTax = $discount['amount'];

            if ($amountInclTax == 0) {
                continue;
            }

            $reference  = 'discount' . $vat;
            if ($this->_toInvoice) {
                $reference = 'discount-toinvoice';
            }
            $amountInclTax = $this->addZeroes($amountInclTax);

            $orderItem = new OrderRow();
            $orderItem
                ->setArticleNumber($reference)
                ->setName($couponCode ? (string)__('Discount (%1)', $couponCode) : (string)__('Discount'))
                ->setUnit("st")
                ->setQuantity($this->addZeroes(1))
                ->setVatPercent($this->addZeroes($vat)) // the tax rate i.e 25% (2500)
                ->setUnitPrice(-$amountInclTax); // incl. tax price per item

            $this->_cart[$reference] = $orderItem;
        }

        return $this;
    }

    /**
     * @param mixed $giftCardDiscount
     * @return void
     */
    public function setGiftCardDiscount($giftCardDiscount)
    {
        if (!(float)$giftCardDiscount) {
            return;
        }

        $reference = 'gift-card-discount';
        $amountInclTax = $this->addZeroes($giftCardDiscount);
        $vat = 0;

        $orderItem = new OrderRow();
        $orderItem
            ->setArticleNumber($reference)
            ->setName('Gift Card Discount')
            ->setUnit("st")
            ->setQuantity($this->addZeroes(1))
            ->setVatPercent($this->addZeroes($vat)) // the tax rate i.e 25% (2500)
            ->setUnitPrice(-$amountInclTax); // incl. tax price per item

        $this->_cart[$reference] = $orderItem;
    }

    /**
     * @param Quote $quote
     *
     * @return $this
     * @throws CheckoutException
     */
    public function validateTotals($grandTotal)
    {
        $calculatedTotal = 0;
        foreach ($this->_cart as $item) {
            $total_price_including_tax = $item->getUnitPrice() * ($item->getQuantity() / 100);
            $calculatedTotal += $total_price_including_tax - $item->getDiscountAmount();
        }

        //quote/order/invoice/creditmemo total taxes
        $grandTotal = $this->addZeroes($grandTotal);
        $difference    = $grandTotal-$calculatedTotal;

        // from our settings
        $allowedDifference = $this->_helper->getMaximumAmountDiff();

        //no correction required
        if ($difference == 0 && $allowedDifference === 0) {
            return $this;
        }

        if ($allowedDifference > 0) {

            // 50 * 10 = 500 (i.e 0.5 cent allowed)
            // 5 * 10 = 50 (i.e 0.05 difference)
            if (($allowedDifference * 10) >= abs($difference)) {
                return $this;
            }
        }

        throw new CheckoutException(__("The grand total price does not match the price being sent to Svea. Please contact an admin or use another checkout method."), 'checkout/cart');
    }

    /**
     * Getting all available children for Invoice, Shipment or CreditMemo item
     *
     * @param \Magento\Framework\DataObject $item
     * @return array
     */
    public function getChildrenItems($item)
    {
        $items = null;
        if ($item instanceof \Magento\Sales\Model\Order\Invoice\Item) {
            $parentId = 'INV' . $item->getInvoice()->getId();
            if (!isset($this->_itemsArray[$parentId])) {
                $this->_itemsArray[$parentId] = [];
                $items = $item->getInvoice()->getAllItems();
            }
        } elseif ($item instanceof \Magento\Sales\Model\Order\Shipment\Item) {
            $parentId = 'SHIP' . $item->getShipment()->getId();
            if (!isset($this->_itemsArray[$parentId])) {
                $this->_itemsArray[$parentId] = [];
                $items = $item->getShipment()->getAllItems();
            }
        } elseif ($item instanceof \Magento\Sales\Model\Order\Creditmemo\Item) {
            $parentId = 'CRDM' . $item->getCreditmemo()->getId();
            if (!isset($this->_itemsArray[$parentId])) {
                $this->_itemsArray[$parentId] = [];
                $items = $item->getCreditmemo()->getAllItems();
            }
        } elseif ($item instanceof \Magento\Sales\Model\Order\Item) {
            return $item->getChildrenItems();
        } else { //quote
            return  $item->getChildren();
        }

        if ($items) {
            foreach ($items as $value) {
                $parentItem = $value->getOrderItem()->getParentItem();

                //we want only children (parent is already added), this is why this is commented
                if ($parentItem) {
                    $this->_itemsArray[$parentId][$parentItem->getId()][$value->getOrderItemId()] = $value;
                }
            }
        }

        if (isset($this->_itemsArray[$parentId][$item->getOrderItem()->getId()])) {
            return $this->_itemsArray[$parentId][$item->getOrderItem()->getId()];
        } else {
            return [];
        }
    }

    /**
     * @param Quote $quote
     * @return array
     * @throws \Exception
     */
    public function generateOrderItemsFromQuote(Quote $quote)
    {
        $billingAddress = $quote->getBillingAddress();
        if ($quote->isVirtual()) {
            $shippingAddress = $billingAddress;
        } else {
            $shippingAddress = $quote->getShippingAddress();
        }

        /*Get all cart items*/
        $cartItems = $quote->getAllVisibleItems(); //getItemParentId is null and !isDeleted

        $this->discountsPerItem = $this->getDiscountsPerItemConfig($quote->getStoreId());
        $quote->getPayment()->setAdditionalInformation(
            self::PAYMENT_INFO_KEY_DISCOUNTS_PER_ITEM,
            $this->discountsPerItem
        );
        $this->addItems($cartItems);
        if (!$quote->isVirtual()) {
            $this->addShipping($shippingAddress);
        }

        $this->addTotalsDiscount($quote->getTotals());
        if (!$this->discountsPerItem) {
            $this->addDiscounts($quote->getCouponCode());
        }
        $this->setGiftCardDiscount($quote->getGiftCardsAmountUsed());

        try {
            $quote->collectTotals();
            $this->validateTotals($quote->getGrandTotal());
        } catch (\Exception $e) {
            throw $e;
        }

        return array_values($this->_cart);
    }

    /**
     * @param Order\Invoice $invoice
     * @return void
     */
    public function addSveaItemsByInvoice(Order\Invoice $invoice)
    {
        $order  = $invoice->getOrder();
        $paymentAdditionalInfo = $order->getPayment()->getAdditionalInformation();

        $this->discountsPerItem =
            $paymentAdditionalInfo[self::PAYMENT_INFO_KEY_DISCOUNTS_PER_ITEM] ?? false;
        $this->addItems($invoice->getAllItems());

        if ($invoice->getShippingAmount() != 0 && $order->getShippingDiscountAmount() !=0 && $invoice->getShippingDiscountAmount() == 0) {
            //copy discount shipping discount amount from order (because is not copied to the invoice)
            $oShippingDiscount = $order->getShippingDiscountAmount();
            $iShipping = $invoice->getShippingAmount();
            $oShipping = $order->getShippingAmount();

            //this should never happen but if it does , we will adjust shipping discount amoutn
            if ($iShipping != $oShipping && $oShipping>0) {
                $oShippingDiscount = round($iShipping*$oShippingDiscount/$oShipping, 4);
            }

            $invoice->setShippingDiscountAmount($oShippingDiscount);
        }

        if ($invoice->getShippingAmount() != 0) {
            $this->addShipping($invoice);
        }

        if ($this->discountsPerItem) {
            return;
        }

        $this->addDiscounts($order->getCouponCode());
    }

    /**
     * This will help us generate Svea Order Items for which will be sent as a refund or partial refund.
     * We don't add discounts or shipping here even though the invoice has discounts, we only add items to be refunded.
     * Shipping amount is added IF it should be refunded as well.
     * @param Order\Creditmemo $creditMemo
     * @return void
     */
    public function addSveaItemsByCreditMemo(Order\Creditmemo $creditMemo)
    {
        $order = $creditMemo->getOrder();

        // no support at svea for adjustments
        // $creditMemo->getAdjustmentPositive();
        // $creditMemo->getAdjustmentNegative();
        $paymentAdditionalInfo = $order->getPayment()->getAdditionalInformation();
        $this->discountsPerItem =
            $paymentAdditionalInfo[self::PAYMENT_INFO_KEY_DISCOUNTS_PER_ITEM] ?? false;
        $this->addItems($creditMemo->getAllItems());

        if ($creditMemo->getShippingAmount() != 0) {
            $this->addShipping($creditMemo);
        }

        if ($this->discountsPerItem) {
            return;
        }

        $this->addDiscounts($order->getCouponCode()); //coupon code is not copied to invoice
    }

    /**
     * @param OrderRow[] $items
     * @param bool $addNegative
     * @return int[]
     */
    public function getOrderRowNumbers($items, $addNegative = true)
    {
        $rowNumbers = [];
        foreach ($items as $item) {
            if (!$addNegative && $item->getUnitPrice() < 0) {
                continue;
            }

            $rowNumbers[] = $item->getRowNumber();
        }

        return $rowNumbers;
    }

    /**
     * @param OrderRow[] $items
     * @return ?array
     */
    public function getOrderRowDeliveryOptions($items): ?array
    {
        $result = [];

        foreach ($items as $item) {
            if ($item->getFullDelivery()) {
                continue;
            }

            $result[] = [
                'OrderRowId' => $item->getRowNumber(),
                'Quantity' => $item->getQuantity()
            ];
        }

        return (count($result)) ? $result : null;
    }

    /**
     * @param $sveaOrderItems
     * @param $magentoOrderItems
     * @param bool $throwException
     * @return OrderRow[]
     * @throws LocalizedException
     */
    public function getMatchingRows($sveaOrderItems, $magentoOrderItems, $throwException = true)
    {
        /** @var OrderRow[] $rowRef */
        $rowRef = [];
        foreach ($sveaOrderItems as $sveaOrderItem) {
            /** @var $sveaOrderItem OrderRow */
            $rowRef[$sveaOrderItem->getArticleNumber()] = $sveaOrderItem;
        }

        /** @var OrderRow[] $matchingItems */
        $matchingItems = [];
        foreach ($magentoOrderItems as $skuKey => $magentoOrderItem) {
            /** @var $magentoOrderItem OrderRow */

            if (!array_key_exists($skuKey, $rowRef)) {
                if (!$throwException) {
                    continue;
                }
                throw new LocalizedException(__("Could not match Magento and Svea for article: %1", $magentoOrderItem->getArticleNumber()));
            }

            $matchingItem = $rowRef[$skuKey];

            // Get quantity and full delivery status from the Magento item,
            // since this might be a partial capture or refund
            $matchingItem->setQuantity($magentoOrderItem->getQuantity());
            $matchingItem->setFullDelivery($magentoOrderItem->getFullDelivery());
            $matchingItems[] = $matchingItem;
        }

        return $matchingItems;
    }

    /**
     * @param $items
     * @return bool
     */
    public function containsDiscount($items)
    {
        foreach ($items as $item) {
            /** @var $item OrderRow */
            $amount = $item->getUnitPrice();
            if ($amount < 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param $sveaOrderItems
     * @param $magentoOrderItems
     * @param $quantityOnly bool
     * @return bool
     */
    public function itemsMatching($sveaOrderItems, $magentoOrderItems, $quantityOnly = false)
    {
        // TODO we could just return count($sveaOrderItems) === count($magentoOrderItems);
        // but not sure about if that is important. The important thing is that all magento items exists in svea items,
        // not vice versa!

        /** @var OrderRow[] $rowRef */
        $rowRef = [];
        foreach ($sveaOrderItems as $sveaOrderItem) {
            /** @var $sveaOrderItem OrderRow */
            $rowRef[$sveaOrderItem->getArticleNumber()] = $sveaOrderItem;
        }

        foreach ($magentoOrderItems as $magentoOrderItem) {
            /** @var $magentoOrderItem OrderRow */
            if (!array_key_exists($magentoOrderItem->getArticleNumber(), $rowRef)) {
                if ($quantityOnly) {
                    continue;
                }
                return false;
            }

            $sveaItem = $rowRef[$magentoOrderItem->getArticleNumber()];
            if ($sveaItem->getQuantity() < $magentoOrderItem->getQuantity()) {
                return false;
            }
            if ($sveaItem->getUnitPrice() != $magentoOrderItem->getUnitPrice()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param $sveaOrderItems
     * @param $magentoOrderItems
     * @return array
     */
    public function getMissingItems($sveaOrderItems, $magentoOrderItems)
    {
        $missing = [];

        /** @var OrderRow[] $rowRef */
        $rowRef = [];
        foreach ($sveaOrderItems as $sveaOrderItem) {
            /** @var $sveaOrderItem OrderRow */
            $rowRef[$sveaOrderItem->getArticleNumber()] = $sveaOrderItem;
        }

        foreach ($magentoOrderItems as $magentoOrderItem) {
            /** @var $magentoOrderItem OrderRow */
            if (!array_key_exists($magentoOrderItem->getArticleNumber(), $rowRef)) {
                $missing[] = $magentoOrderItem;
            }
        }

        return $missing;
    }

    /**
     * @param OrderRow $sveaOrderItem
     * @param $magentoOrderItems
     * @return mixed|OrderRow
     * @throws LocalizedException
     */
    public function getMagentoRowBySveaItem(OrderRow $sveaOrderItem, $magentoOrderItems)
    {
        foreach ($magentoOrderItems as $magentoOrderItem) {
            /** @var $magentoOrderItem OrderRow */

            if ($magentoOrderItem->getArticleNumber() === $sveaOrderItem->getArticleNumber()) {
                return $magentoOrderItem;
            }
        }

        throw new LocalizedException(__("Could not match Magento and Svea for article: %1", $sveaOrderItem->getArticleNumber()));
    }

    /**
     * @param OrderRow[] $items
     * @param bool $addNegative
     * @return int
     */
    public function getAmountByItems($items, $addNegative = true)
    {
        $price = 0;
        foreach ($items as $item) {
            if (!$addNegative && $item->getUnitPrice() < 0) {
                continue;
            }

            $amount = $item->getUnitPrice() * ($item->getQuantity() / 100); // we fix quantity, since 300 = 3, and so on
            $price += $amount;
        }

        return $price;
    }

    /**
     * @return int
     */
    public function getMaxVat()
    {
        return $this->_maxvat;
    }

    /**
     * @return array
     */
    public function getCart()
    {
        return $this->_cart;
    }

    /**
     * @param $amount
     * @return float
     */
    public function addZeroes($amount)
    {
        return round($amount * 100, 0);
    }

    /**
     * Name may only be 40 characters long, we truncate it here to pass API.
     *
     * @param $cartItems
     * @return array
     */
    public function fixCartItems($cartItems)
    {
        $cart = [];
        foreach ($cartItems as $item) {

            /** @var $item OrderRow */
            $fixedName = mb_substr(rtrim($item->getName()), 0, 40);
            $item->setName($fixedName);
            $cart[] = $item;
        }

        return $cart;
    }

    /**
     * Finds all SKUs that are duplicated in Quote or Order
     * Can have multiple lines with same SKU if the product has customizable options
     *
     * @param array $items
     * @return array
     */
    private function getDuplicateSkus(array $items): array
    {
        $firstItem = reset($items);
        if (!!$firstItem->getData('order_item_id')) {
            /** @var CreditmemoItem|InvoiceItem $firstItem  */
            $items = $firstItem->getOrderItem()->getOrder()->getAllVisibleItems();
        }
        $skuCounts = array_reduce($items, function ($carry, $item) {
            /** @var QuoteItem|OrderItem $item */
            $sku = $item->getSku();

            // Start count at -1 to simplify use of array_filter after
            $currentCount = $carry[$sku] ?? -1;
            $carry[$sku] = ++$currentCount;

            if ($item->getProductType() === 'bundle' && $item->isChildrenCalculated()) {
                $childItems = $item->getChildren() ?? $item->getChildrenItems() ?? [];
                foreach ($childItems as $childItem) {
                    /** @var QuoteItem|OrderItem $childItem */
                    $childSku = $childItem->getSku() ?? $childItem->getProduct()->getSku() ?? '';
                    $childCurrentCount = $carry[$childSku] ?? -1;
                    $carry[$childSku] = ++$childCurrentCount;
                }
            }
            return $carry;
        }, []);

        return array_keys(array_filter($skuCounts));
    }

    /**
     * Get suffix for SKU, for when different items have same SKU but different product options
     *
     * @param AbstractModel|QuoteItem|InvoiceItem|CreditmemoItem $item
     * @return string
     */
    private function getSkuSuffix(AbstractModel $item): string
    {
        // Using quote item ID
        if ($item instanceof QuoteItem) {
            return (string)$item->getId();
        }

        // If not a quote item, find the quote item ID so that final SKU value will match
        if ($item instanceof InvoiceItem || $item instanceof CreditmemoItem) {
            return (string)$item->getOrderItem()->getQuoteItemId();
        }

        return '';
    }

    /**
     * @param QuoteItem|OrderItem $item
     * @param bool $addPrices
     * @return float
     */
    private function getItemTaxPercent($item, bool $addPrices = true): float
    {
        $vat = (float)$item->getTaxPercent();
        if ($vat || !$addPrices || !$item->getTaxAmount()) {
            return $vat;
        }

        $product = $item->getProduct();
        $taxClassId = ($product && $product->getId())
            ? $product->getTaxClassId()
            : 0;

        if (!$taxClassId) {
            return 0.0;
        }

        $rateDataSource = $item->getQuote() ? $item->getQuote() : $item->getOrder();
        /** @var Quote|Order $rateDataSource */
        $request = $this->calculationTool->getRateRequest(
            $rateDataSource->getShippingAddress(),
            $rateDataSource->getBillingAddress(),
            $rateDataSource->getCustomerTaxClassId(),
            $rateDataSource->getStore()
        );
        $request->setProductClassId($taxClassId);

        return (float)$this->calculationTool->getRate($request);
    }

    /**
     * @param int|null $storeId
     * @return boolean
     */
    private function getDiscountsPerItemConfig(?int $storeId = null): bool
    {
        return $this->_helper->isDiscountsPerItem($storeId);
    }
}
