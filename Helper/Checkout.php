<?php
/**
 * Payrexx Payment Gateway
 *
 * Copyright © 2018 PAYREXX AG (https://www.payrexx.com)
 * See LICENSE.txt for license details.
 *
 * @copyright   2018 PAYREXX AG
 * @author      Payrexx <support@payrexx.com>
 * @package     magento2
 * @subpackage  payrexx_payment_gateway
 * @version     1.0.0
 */
namespace Payrexx\PaymentGateway\Helper;

use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use Payrexx\Models\Request\Gateway as GatewayRequest;
use Payrexx\Models\Response\Gateway;
use Payrexx\Models\Response\Transaction;
use Payrexx\PaymentGateway\Controller\AbstractAction;

/**
 * The Checkout helper help to give the current selected cart item detail
 */
class Checkout
{
    /**
     * Transactions with these statuses can not lead to a payment anymore.
     * "insecure" is not one of them: its result is unknown, so it may be paid.
     */
    const FAILED_STATUSES = [
        Transaction::CANCELLED,
        Transaction::DECLINED,
        Transaction::ERROR,
        Transaction::EXPIRED,
    ];

    /**
     * @var \Magento\Checkout\Model\Session
     */
    public $checkoutSession;

    /**
     * @var \Magento\Framework\App\Config\ScopeConfigInterface
     */
    private $configSettings;

    /**
     * @var \Payrexx\PayrexxFactory
     */
    private $payrexxFactory;

    /**
     * @var \Psr\Log\LoggerInterface
     */
    private $logger;

    /**
     * Constructor
     *
     * @param \Magento\Checkout\Model\Session                    $checkoutSession
     * @param \Magento\Framework\App\Config\ScopeConfigInterface $configSettings
     * @param \Payrexx\PayrexxFactory                            $payrexxFactory
     * @param \Psr\Log\LoggerInterface                           $logger
     */
    public function __construct(
        \Magento\Checkout\Model\Session $checkoutSession,
        \Magento\Framework\App\Config\ScopeConfigInterface $configSettings,
        \Payrexx\PayrexxFactory $payrexxFactory,
        \Psr\Log\LoggerInterface $logger
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->configSettings  = $configSettings;
        $this->payrexxFactory  = $payrexxFactory;
        $this->logger          = $logger;
    }

    /**
     * Get the Payrexx configuration of a store
     *
     * @param  int|null $storeId
     * @return array
     */
    public function getPayrexxConfig($storeId = null)
    {
        return $this->configSettings->getValue(
            'payment/payrexx_payment',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Creates Payrexx Instance from the given credentials
     *
     * @param  int|null $storeId
     * @return \Payrexx\Payrexx
     */
    public function getPayrexxInstance($storeId = null)
    {
        $config = $this->getPayrexxConfig($storeId);
        $platform = !empty($config['platform']) ? $config['platform'] : '';
        return $this->payrexxFactory->create([
            'instance'  => $config['instance_name'],
            'apiSecret' => $config['api_secret'],
            'apiBaseDomain' => $platform,
        ]);
    }

    /**
     * Cancel last order
     *
     * @param  string  $comment Comment text
     * @return boolean True if order canceled successfully, false otherwise
     */
    public function cancelCurrentOrder($comment)
    {
        $order = $this->checkoutSession->getLastRealOrder();
        if ($order->getId() &&
            $order->getState() !== \Magento\Sales\Model\Order::STATE_CANCELED
        ) {
            $order->registerCancellation($comment)->save();
            return true;
        }
        return false;
    }

    /**
     * Delete the stored gateway of an order, so that it can not be paid anymore
     *
     * @param  Order $order
     * @return bool False if there is a payment or the status is unknown
     */
    public function releaseGateway(Order $order): bool
    {
        $gatewayId = (int) $order->getPayment()->getAdditionalInformation(AbstractAction::PAYMENT_GATEWAY_ID);
        if (!$gatewayId) {
            return true;
        }

        try {
            $payrexx = $this->getPayrexxInstance($order->getStoreId());
            $request = new GatewayRequest();
            $request->setId($gatewayId);

            $gateway = $payrexx->getOne($request);
            if (!$gateway instanceof Gateway || $this->hasLiveTransaction($gateway)) {
                return false;
            }
            // Payrexx refuses to delete a gateway that has been paid in the meantime.
            $payrexx->delete($request);
            return true;
        } catch (\Throwable $e) {
            // A gateway that no longer exists can not be paid.
            if (stripos($e->getMessage(), 'No Gateway found') !== false) {
                return true;
            }
            $this->logger->warning(
                'Payrexx: gateway ' . $gatewayId . ' of order ' . $order->getIncrementId()
                . ' could not be checked or deleted: ' . $e->getMessage()
            );
            return false;
        }
    }

    /**
     * Check whether the gateway has a payment that is completed or can still be completed
     *
     * @param  Gateway $gateway
     * @return bool
     */
    public function hasLiveTransaction(Gateway $gateway): bool
    {
        foreach ($this->getTransactions($gateway) as $transaction) {
            if (!in_array($transaction['status'] ?? '', self::FAILED_STATUSES, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Get the transactions of all payment attempts on the gateway
     *
     * @param  Gateway $gateway
     * @return array
     */
    public function getTransactions(Gateway $gateway): array
    {
        $transactions = [];
        foreach ($gateway->getInvoices() ?: [] as $invoice) {
            foreach ($invoice['transactions'] ?? [] as $transaction) {
                $transactions[] = $transaction;
            }
        }
        return $transactions;
    }

    /**
     * Restore last active quote
     *
     * @return bool True if quote restored successfully, false otherwise
     */
    public function restoreQuote()
    {
        return $this->checkoutSession->restoreQuote();
    }
}
