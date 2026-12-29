<?php
/**
 * Payrexx Payment Gateway
 *
 * Copyright © 2022 PAYREXX AG (https://www.payrexx.com)
 * See LICENSE.txt for license details.
 *
 * @copyright   2022 PAYREXX AG
 * @author      Payrexx <support@payrexx.com>
 * @package     magento2
 * @subpackage  payrexx_payment_gateway
 * @version     1.0.1
 */
namespace Payrexx\PaymentGateway\Observer;

use Magento\Framework\Event\ObserverInterface;
use Payrexx\PaymentGateway\Helper\Checkout;
use Psr\Log\LoggerInterface;

class RestoreCartObserver implements ObserverInterface
{
    /**
     * @var \Magento\Checkout\Model\Session
     */
    protected $checkoutSession;

    /**
     * @var Checkout
     */
    private $checkoutHelper;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param \Magento\Checkout\Model\Session $checkoutSession
     * @param Checkout $checkoutHelper
     * @param LoggerInterface $logger
     * @codeCoverageIgnore
     */
    public function __construct(
        \Magento\Checkout\Model\Session $checkoutSession,
        Checkout $checkoutHelper,
        LoggerInterface $logger
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->checkoutHelper = $checkoutHelper;
        $this->logger = $logger;
    }

    /**
     * @param \Magento\Framework\Event\Observer $observer
     * @return void
     * @codeCoverageIgnore
     */
    public function execute(\Magento\Framework\Event\Observer $observer)
    {
        try {
            $order = $this->checkoutSession->getLastRealOrder();
            if ($this->checkoutHelper->cancelUnpaidOrder($order, 'Order cancelled by customer')) {
                $this->checkoutHelper->restoreQuote();
            }
        } catch (\Exception $e) {
            $this->logger->error('Payrexx: restoring the cart failed: ' . $e->getMessage());
        }
    }
}
