<?php declare(strict_types=1);

namespace Svea\Checkout\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

class ValidatedCart extends AbstractDb
{
    /**
     * @inheritDoc
     */
    protected function _construct()
    {
        $this->_init('svea_validated_cart', 'entity_id');
    }
}
