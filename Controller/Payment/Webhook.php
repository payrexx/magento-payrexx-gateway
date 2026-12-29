<?php
/**
 * Payrexx Payment Gateway
 *
 * @author      Payrexx <support@payrexx.com>
 * @copyright   Payrexx AG
 * @package     magento2
 * @subpackage  payrexx_payment_gateway
 */
namespace Payrexx\PaymentGateway\Controller\Payment;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Sales\Model\Order;
use Payrexx\Models\Response\Transaction;

/**
 * class \Payrexx\PaymentGateway\Controller\Payment\Webhook
 * After completed the payment, This class to get the response which is sent
 * from payrexx payment call back.
 */
class Webhook extends \Payrexx\PaymentGateway\Controller\AbstractAction
{

    const STATE_PAYREXX_PARTIAL_REFUND = 'payrexx_partial_refund';

    /**
     * Seconds to wait for another webhook of the same order, Payrexx waits 20 seconds for an answer
     */
    const LOCK_TIMEOUT = 15;

    /**
     * Executes to receive post values from request.
     * The order status has been updated if the payment is successful
     */
    public function execute()
    {
        // Check payment getway response
        $post = $this->getRequest()->getPostValue();

        $requestTransaction = $post['transaction'] ?? null;
        $requestTransactionStatus = $requestTransaction['status'] ?? null;
        $orderId = $requestTransaction['invoice']['referenceId'] ?? null;

        if (!$requestTransaction || !$requestTransactionStatus || !$orderId) {
            throw new \Exception('Payrexx Webhook Data incomplete');
        }

        $order = $this->getOrderDetailByOrderId($orderId);
        if (!$order) {
            throw new \Exception('No order found with ID ' . $orderId);
        }

        if (!$this->isValidSignature($order->getStoreId())) {
            $this->logger->warning('Payrexx Webhook: invalid or missing signature for order ' . $orderId);
            return $this->createResponse(401);
        }

        // Payrexx can deliver the same event several times in parallel.
        $lockManager = ObjectManager::getInstance()->get(LockManagerInterface::class);
        $lockName = 'payrexx_webhook_' . $order->getId();
        if (!$lockManager->lock($lockName, self::LOCK_TIMEOUT)) {
            $this->logger->warning('Payrexx Webhook: order ' . $orderId . ' is locked by another request');
            return $this->createResponse(503);
        }
        try {
            // Another webhook may have changed the order while this one was waiting.
            $this->processTransaction($this->getOrderDetailByOrderId($orderId), $requestTransaction);
        } finally {
            $lockManager->unlock($lockName);
        }
    }

    /**
     * Update the order by the transaction of the webhook
     *
     * @param Order $order
     * @param array $requestTransaction
     */
    private function processTransaction(Order $order, array $requestTransaction)
    {
        $orderId = $order->getIncrementId();
        $requestTransactionStatus = $requestTransaction['status'];
        $payment   = $order->getPayment();
        $gatewayId = $payment->getAdditionalInformation(
            static::PAYMENT_GATEWAY_ID
        );
        $paymentHash = $payment->getAdditionalInformation(
            static::PAYMENT_SECURITY_HASH
        );
        if (!$this->isValidHash($requestTransaction, $paymentHash, $order->getStoreId())) {
            // The order is looked up by request data, so a mismatch must not change it.
            $this->logger->warning('Payrexx Webhook: payment hash does not match order ' . $orderId);
            throw new \Exception('Payment hash incorrect');
        }

        try {
            $payrexx = $this->getPayrexxInstance($order->getStoreId());
            $gateway = ObjectManager::getInstance()->create(
                '\Payrexx\Models\Request\Gateway'
            );
            $gateway->setId($gatewayId);

            $payrexxGateway = $payrexx->getOne($gateway);
        } catch (\Payrexx\PayrexxException $e) {
            throw new \Exception('No Payrexx Gateway found with ID: ' . $gatewayId);
        }

        // A gateway can have several payment attempts, the webhook belongs to one of them.
        $transaction = null;
        foreach ($this->checkoutHelper->getTransactions($payrexxGateway) as $gatewayTransaction) {
            if ((string) ($gatewayTransaction['id'] ?? '') === (string) ($requestTransaction['id'] ?? '')) {
                $transaction = $gatewayTransaction;
            }
        }

        $status = $transaction['status'] ?? null;
        if ($status !== $requestTransactionStatus) {
            throw new \Exception('Corrupt webhook status');
        }

        $state = '';
        switch ($status) {
            case Transaction::CONFIRMED:
                $state = Order::STATE_PROCESSING;
                break;
            case Transaction::CANCELLED:
            case Transaction::DECLINED:
            case Transaction::ERROR:
            case Transaction::EXPIRED:
                $state = Order::STATE_CANCELED;
                break;
            case Transaction::REFUNDED:
                $state = Order::STATE_CLOSED;
                break;
            case Transaction::WAITING:
                $state = Order::STATE_PENDING_PAYMENT;
                break;
            case Transaction::PARTIALLY_REFUNDED:
                try {
                    $state = self::STATE_PAYREXX_PARTIAL_REFUND;
                    $orderStatusCollection = ObjectManager::getInstance()->create(
                        '\Magento\Sales\Model\ResourceModel\Order\Status\Collection'
                    );
                    $orderStatusCollection = $orderStatusCollection->toOptionArray();
                    $payrexxPartialRefund = array_search($state, array_column($orderStatusCollection, 'value'));
                    if (!$payrexxPartialRefund) { // if custom order status does not exit.
                        $state = Order::STATE_CLOSED;
                    }
                } catch (\Exception $e) {
                    $state = Order::STATE_CLOSED;
                }
                break;
        }
        if (empty($state)) {
            return;
        }
        // If the invoice could not be created, a later delivery catches up on it and the mails.
        $isInvoiceMissing = $state === Order::STATE_PROCESSING
            && $order->getState() === Order::STATE_PROCESSING
            && $order->canInvoice()
            && !$order->hasInvoices();
        if (!$isInvoiceMissing && !$this->isAllowedToChangeState($order->getState(), $state)) {
            return;
        }
        // A failed attempt does not cancel the order while the gateway is paid or can still be paid.
        if ($state === Order::STATE_CANCELED
            && ($this->checkoutHelper->hasLiveTransaction($payrexxGateway)
                || !$this->checkoutHelper->isGatewayExpired($payrexxGateway))
        ) {
            $this->addCommentOnce(
                $order,
                'Payrexx: payment attempt ' . $status . '. The order stays open.'
                . ' Transaction ID: ' . $transaction['id'] . '.'
            );
            return;
        }
        // Forcing a canceled order to processing lets Magento close it, which is terminal.
        if ($order->isCanceled()
            && in_array($state, [Order::STATE_PROCESSING, Order::STATE_PENDING_PAYMENT], true)
        ) {
            $transactionId = isset($transaction['id']) ? (string) $transaction['id'] : '';
            $noticeKey = $transactionId . '-' . $status;
            $knownNoticeKey = (string) $payment->getAdditionalInformation(
                static::PAYMENT_CANCELED_ORDER_NOTICE
            );
            if ($transactionId !== '' && $noticeKey === $knownNoticeKey) {
                return;
            }

            $this->logger->warning(
                'Payrexx Webhook: ' . $status . ' transaction received for the canceled order '
                . $order->getIncrementId() . '. Gateway ID: ' . $gatewayId
                . ', transaction ID: ' . $transactionId
            );

            if ($transactionId !== '') {
                $payment->setAdditionalInformation(
                    static::PAYMENT_TRANSACTION_ID,
                    $transactionId
                );
                $payment->setAdditionalInformation(
                    static::PAYMENT_CANCELED_ORDER_NOTICE,
                    $noticeKey
                );
            }
            if (!empty($transaction['uuid'])) {
                $payment->setAdditionalInformation(
                    static::PAYMENT_TRANSACTION_UUID,
                    $transaction['uuid']
                );
            }
            $payment->save();

            if ($state === Order::STATE_PROCESSING) {
                $comment = 'Payrexx: payment confirmed for an already canceled order. The order was '
                    . 'left canceled - please refund the payment in Payrexx or create a new order '
                    . 'manually.';
            } else {
                $comment = 'Payrexx: waiting payment update received for an already canceled order. '
                    . 'The order was left canceled.';
            }

            if ($transactionId !== '') {
                $comment .= ' Transaction ID: ' . $transactionId . '.';
            }

            $order->addCommentToStatusHistory($comment);
            $order->save();

            if ($state === Order::STATE_PROCESSING) {
                ObjectManager::getInstance()->get(NotifierInterface::class)->addMajor(
                    'Payrexx: payment received for canceled order ' . $order->getIncrementId(),
                    $comment
                );
            }
            return;
        }
        // A confirmed transaction can be a partial payment, only the sum settles the order.
        if ($state === Order::STATE_PROCESSING) {
            $currency = (string) $order->getOrderCurrencyCode();
            $paidAmount = $this->checkoutHelper->getPaidAmount($payrexxGateway, $currency);
            $orderAmount = $this->checkoutHelper->getOrderAmount($order);
            if ($paidAmount < $orderAmount) {
                $this->reportUnderpayment($order, $paidAmount, $orderAmount, $currency, (string) $transaction['id']);
                return;
            }
        }
        if ($state === Order::STATE_CANCELED && $order->canCancel()) {
            $order->registerCancellation('Order was canceled via Payrexx webhook')->save();
        } elseif (!$isInvoiceMissing) {
            $order->setState($state);
            $order->setStatus($state);
            $order->addCommentToStatusHistory('Order Status updated via Payrexx Webhook');
            $order->save();
        }

        // Create Invoice
        $magentoInvoice = null;
        if ($state === Order::STATE_PROCESSING && $order->canInvoice()) {
            $invoiceService = ObjectManager::getInstance()->create(
                '\Magento\Sales\Model\Service\InvoiceService'
            );
            $transaction = ObjectManager::getInstance()->create(
                '\Magento\Framework\DB\Transaction'
            );
            $invoice = $invoiceService->prepareInvoice($order);
            $invoice->register();
            $invoice->pay();

            // Saved together, so that no invoice is left without the paid amount of the order.
            $transactionSave = $transaction
                    ->addObject($invoice)
                    ->addObject($invoice->getOrder());
            $transactionSave->save();
            $magentoInvoice = $invoice;
        }

        // Send order confirmation mail
        if ($state === Order::STATE_PROCESSING && !$order->getEmailSent()) {
            $order->setCanSendNewEmailFlag(true);
            $order->save();
            $this->orderSender->send($order, true);
        }

        // Send invoice email
        if (
            $magentoInvoice
            && $state === Order::STATE_PROCESSING
            && !$magentoInvoice->getEmailSent()
        ) {
            $invoiceSender = ObjectManager::getInstance()->create(
                '\Magento\Sales\Model\Order\Email\Sender\InvoiceSender'
            );
            try {
                $invoiceSender->send($magentoInvoice);
                $magentoInvoice->setEmailSent(true);
                $magentoInvoice->save();
            } catch (\Exception $e) {
                $this->logger->error(
                    'Payrexx Webhook: invoice mail of order ' . $orderId . ' not sent: ' . $e->getMessage()
                );
            }
        }
    }

    /**
     * Inform the merchant about a payment that does not cover the order
     *
     * @param Order  $order
     * @param int    $paidAmount
     * @param int    $orderAmount
     * @param string $currency
     * @param string $transactionId
     */
    private function reportUnderpayment(
        Order $order,
        int $paidAmount,
        int $orderAmount,
        string $currency,
        string $transactionId
    ) {
        $comment = sprintf(
            'Payrexx: %1$s %2$s received, but the order total is %1$s %3$s. The order was not marked as paid - '
            . 'please check the payment in Payrexx. Transaction ID: %4$s.',
            $currency,
            number_format($paidAmount / 100, 2, '.', ''),
            number_format($orderAmount / 100, 2, '.', ''),
            $transactionId
        );
        if (!$this->addCommentOnce($order, $comment)) {
            return;
        }
        $this->logger->warning('Payrexx Webhook: order ' . $order->getIncrementId() . ': ' . $comment);
        ObjectManager::getInstance()->get(NotifierInterface::class)->addMajor(
            'Payrexx: payment does not cover order ' . $order->getIncrementId(),
            $comment
        );
    }

    /**
     * Add a comment to the order, unless a previous delivery of the same event already did
     *
     * @param  Order  $order
     * @param  string $comment
     * @return bool True if the comment is new
     */
    private function addCommentOnce(Order $order, string $comment): bool
    {
        foreach ($order->getAllStatusHistory() as $history) {
            if ($history->getComment() === $comment) {
                return false;
            }
        }
        // Only the comment is saved, the order itself is unchanged.
        $order->addCommentToStatusHistory($comment)->save();
        return true;
    }

    /**
     * Create an empty response
     *
     * @param  int $code HTTP status code
     * @return \Magento\Framework\Controller\ResultInterface
     */
    private function createResponse(int $code)
    {
        return $this->resultFactory->create(ResultFactory::TYPE_RAW)->setHttpResponseCode($code)->setContents('');
    }

    /**
     * Check the signature of the webhook. Without a configured signing key every webhook is accepted.
     *
     * @param  int  $storeId
     * @return bool
     */
    private function isValidSignature($storeId): bool
    {
        $signingKey = trim((string) ($this->getPayrexxConfig($storeId)['webhook_signing_key'] ?? ''));
        if ($signingKey === '') {
            return true;
        }
        // The admin saves the key encrypted, "bin/magento config:set" as plain text.
        if (preg_match('/^\d+:\d+:/', $signingKey)) {
            $signingKey = trim(ObjectManager::getInstance()->get(EncryptorInterface::class)->decrypt($signingKey));
        }
        return $signingKey !== '' && hash_equals(
            hash_hmac('sha256', (string) $this->getRequest()->getContent(), $signingKey),
            (string) $this->getRequest()->getHeader('X-Webhook-Signature')
        );
    }

    /**
     * Check hash value is valid or not
     *
     * @param  array   $transaction Post Values
     * @param  string  $paymentHash Saved hash value
     * @param  int     $storeId
     * @return boolean True if the hash values is equal, false otherwise
     */
    private function isValidHash($transaction, $paymentHash, $storeId)
    {
        $postHash = (string) ($transaction['invoice']['paymentLink']['hash'] ?? '');
        $config   = $this->getPayrexxConfig($storeId);
        $hash     = hash_hmac('sha1', $postHash, $config['api_secret'], false);
        // Check hash value difference
        if (strcasecmp($hash, (string) $paymentHash) === 0) {
            return true;
        }
        return false;
    }

    /**
     * Check the transition is allowed or not
     *
     * @param string $oldState
     * @param string $newState
     * @return bool
     */
    private function isAllowedToChangeState($oldState, $newState)
    {
        switch ($oldState) {
            case Order::STATE_PENDING_PAYMENT:
                return in_array($newState, [
                    Order::STATE_PROCESSING,
                    Order::STATE_CLOSED,
                    Order::STATE_CANCELED,
                ]);
            case Order::STATE_PROCESSING:
            case Order::STATE_COMPLETE:
                return in_array($newState, [
                    Order::STATE_CLOSED,
                    self::STATE_PAYREXX_PARTIAL_REFUND,
                ]);
            case Order::STATE_CLOSED:
                return false;
            case Order::STATE_CANCELED:
                return in_array($newState, [
                    Order::STATE_PROCESSING,
                    Order::STATE_PENDING_PAYMENT
                ]);
            case self::STATE_PAYREXX_PARTIAL_REFUND:
                return in_array($newState, [
                    Order::STATE_CLOSED,
                ]);
        }
        return false;
    }
}
