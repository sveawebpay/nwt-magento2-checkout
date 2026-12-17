<?php declare(strict_types=1);

namespace Svea\Checkout\Model;

use Magento\Framework\Model\AbstractModel;

/**
 * The cart fingerprint stored when Svea's validation callback accepted a Svea order (SC-325)
 *
 * @method self setSveaOrderId(string $sveaOrderId)
 * @method string getSveaOrderId()
 * @method self setQuoteId(int $quoteId)
 * @method int getQuoteId()
 * @method self setFingerprint(string $fingerprint)
 * @method string getFingerprint()
 * @method string getCreatedAt()
 * @method string getUpdatedAt()
 */
class ValidatedCart extends AbstractModel
{
    /**
     * @inheritDoc
     */
    protected function _construct()
    {
        $this->_init(ResourceModel\ValidatedCart::class);
    }
}
