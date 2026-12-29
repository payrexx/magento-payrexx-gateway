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
 * The Checkout helper cancels unpaid orders and gives the ordered items back to the cart
 */
class Checkout
{
    /**
     * Minutes a gateway can be paid after its creation
     */
    const GATEWAY_VALIDITY = 15;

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
     * Check whether the order uses a Payrexx payment method
     *
     * @param  Order $order
     * @return bool
     */
    public function isPayrexxOrder(Order $order): bool
    {
        $payment = $order->getPayment();
        return $payment && stripos((string) $payment->getMethod(), 'payrexx') !== false;
    }

    /**
     * Check whether the order is unpaid and uses a Payrexx payment method
     *
     * @param  Order $order
     * @return bool
     */
    public function isUnpaidPayrexxOrder(Order $order): bool
    {
        return $this->isPayrexxOrder($order) && in_array(
            $order->getState(),
            [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT],
            true
        );
    }

    /**
     * Cancel an unpaid Payrexx order, if its gateway has no payment and can not be paid anymore
     *
     * @param  Order  $order
     * @param  string $comment Comment text
     * @return bool True if the order was canceled, false if it was left unchanged
     */
    public function cancelUnpaidOrder(Order $order, string $comment): bool
    {
        if (!$this->isUnpaidPayrexxOrder($order) || !$order->canCancel()) {
            return false;
        }

        if (!$this->releaseGateway($order)) {
            return false;
        }

        $order->registerCancellation($comment)->save();
        return true;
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
     * Get the grand total as it is charged by Payrexx, in the smallest unit of the order currency
     *
     * @param  Order $order
     * @return int
     */
    public function getOrderAmount(Order $order): int
    {
        return (int) (string) ($order->getGrandTotal() * 100);
    }

    /**
     * Get the amount paid on the gateway in the given currency, less the refunds
     *
     * @param  Gateway $gateway
     * @param  string  $currency
     * @return int
     */
    public function getPaidAmount(Gateway $gateway, string $currency): int
    {
        $amount = 0;
        foreach ($gateway->getInvoices() ?: [] as $invoice) {
            if (($invoice['currency'] ?? '') !== $currency) {
                continue;
            }
            foreach ($invoice['transactions'] ?? [] as $transaction) {
                $transactionAmount = abs((int) ($transaction['amount'] ?? 0));
                switch ($transaction['status'] ?? '') {
                    case Transaction::CONFIRMED:
                        $amount += $transactionAmount;
                        break;
                    case Transaction::REFUNDED:
                    case Transaction::PARTIALLY_REFUNDED:
                        // A refund is an own transaction next to the confirmed one.
                        $amount -= $transactionAmount;
                        break;
                }
            }
        }
        return $amount;
    }

    /**
     * Check whether the customer can no longer start a payment on the gateway
     *
     * @param  Gateway $gateway
     * @return bool
     */
    public function isGatewayExpired(Gateway $gateway): bool
    {
        $createdAt = (int) $gateway->getCreatedAt();
        return $createdAt > 0 && $createdAt + self::GATEWAY_VALIDITY * 60 < time();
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
