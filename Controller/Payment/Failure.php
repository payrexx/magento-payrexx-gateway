<?php
/**
 * Payrexx Payment Gateway
 *
 * Copyright©2026 PAYREXX AG (https://www.payrexx.com)
 * See LICENSE.txt for license details.
 *
 * @copyright   2026 PAYREXX AG
 * @author      Payrexx <support@payrexx.com>
 * @package     magento2
 * @subpackage  payrexx_payment_gateway
 * @version     1.0.0
 */
namespace Payrexx\PaymentGateway\Controller\Payment;

use Magento\Sales\Model\Order;

/**
 * Class \Payrexx\PaymentGateway\Controller\Payment\Failure
 * The Failure controller is accessing from frontend
 */
class Failure extends \Payrexx\PaymentGateway\Controller\AbstractAction
{
    /**
     * Execute payment failure.
     */
    public function execute()
    {
        $order = $this->checkoutSession->getLastRealOrder();

        if (!$order->getId() || !$this->checkoutHelper->isPayrexxOrder($order)) {
            return $this->_redirect('checkout/cart');
        }
        if (in_array($order->getState(), [Order::STATE_PROCESSING, Order::STATE_COMPLETE], true)) {
            return $this->_redirect('checkout/onepage/success');
        }

        if ($order->isCanceled()
            || $this->checkoutHelper->cancelUnpaidOrder($order, 'Order cancelled by customer')
        ) {
            $this->checkoutHelper->restoreQuote();
            $this->messageManager->addWarningMessage('Your payrexx payment Failed.');
        } elseif ($this->checkoutHelper->isUnpaidPayrexxOrder($order)) {
            $this->messageManager->addNoticeMessage(
                __('Your order %1 has been kept, because its payment may still be processed.', $order->getIncrementId())
            );
        }
        return $this->_redirect('checkout/cart');
    }
}
