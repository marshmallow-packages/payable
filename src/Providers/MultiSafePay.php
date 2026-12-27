<?php

namespace Marshmallow\Payable\Providers;

use Exception;
use Carbon\Carbon;
use Illuminate\Http\Request;
use GuzzleHttp\Client as GuzzleClient;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use MultiSafepay\Exception\ApiException;
use MultiSafepay\ValueObject\Money;
use MultiSafepay\ValueObject\UnitPrice;
use Marshmallow\Payable\Models\Payment;
use MultiSafepay\ValueObject\IpAddress;
use MultiSafepay\ValueObject\Customer\Address;
use MultiSafepay\ValueObject\Customer\Country;
use MultiSafepay\Api\Transactions\OrderRequest;
use MultiSafepay\ValueObject\Customer\PhoneNumber;
use MultiSafepay\ValueObject\Customer\EmailAddress;
use Marshmallow\Payable\Http\Responses\PaymentStatusResponse;
use Marshmallow\Payable\Providers\Contracts\PaymentProviderContract;
use MultiSafepay\Api\Transactions\OrderRequest\Arguments\ShoppingCart;
use MultiSafepay\Api\Transactions\OrderRequest\Arguments\PluginDetails;
use MultiSafepay\Api\Transactions\OrderRequest\Arguments\PaymentOptions;
use MultiSafepay\Api\Transactions\OrderRequest\Arguments\CustomerDetails;
use MultiSafepay\Api\Transactions\OrderRequest\Arguments\ShoppingCart\Item;

class MultiSafePay extends Provider implements PaymentProviderContract
{
    protected function getClient()
    {
        $test_payment = config('payable.test_payments');
        $is_production = (!$test_payment);
        return new \MultiSafepay\Sdk(config('payable.multisafepay.key'), $is_production, $this->httpClient());
    }

    /**
     * The PSR-18 client the SDK talks to MultiSafepay with. Left to discovery
     * the SDK got a client that waited out PHP's default_socket_timeout (60s)
     * whenever the MultiSafepay API stalled, holding the webhook that long.
     */
    protected function httpClient(): ?ClientInterface
    {
        return new GuzzleClient([
            'connect_timeout' => 5,
            'timeout' => 20,
        ]);
    }

    public function createPayment($api_key = null)
    {
        $multiSafepaySdk = $this->getClient();

        $description = $this->getPayableDescription();
        $amount = new \MultiSafepay\ValueObject\Money($this->getPayableAmount(), $this->getCurrencyIso4217Code());

        $paymentOptions = (new PaymentOptions)
            ->addNotificationUrl($this->webhookUrl())
            ->addRedirectUrl($this->redirectUrl())
            ->addCancelUrl($this->cancelUrl())
            ->addCloseWindow(true);

        $pluginDetails = (new PluginDetails)
            ->addApplicationName(config('app.name'))
            ->addApplicationVersion('1.0.0');

        $orderRequest = (new OrderRequest)
            ->addType('redirect')
            ->addOrderId($this->getPayableIdentifier())
            ->addDescriptionText($description)
            ->addMoney($amount)
            ->addPluginDetails($pluginDetails)
            ->addPaymentOptions($paymentOptions);

        if (config('payable.use_order_payments') === true) {

            $items = [];
            $this->payableModel->items->each(function ($item) use (&$items) {
                $items[] = (new Item())
                    ->addName($item->description)
                    ->addUnitPriceValue(new UnitPrice($item->price_including_vat / 100)) // Amount must be in whole units, not cents
                    ->addQuantity($item->quantity)
                    ->addDescription($item->description)
                    ->addMerchantItemId(
                        $item->product_id ?? $item->type
                    );
            });

            $payabel_model = $this->payableModel;

            $address = (new Address())
                ->addStreetName($payabel_model->getShippingStreetName())
                ->addHouseNumber($payabel_model->getShippingHouseNumber())
                ->addZipCode($payabel_model->getShippingZipCode())
                ->addCity($payabel_model->getShippingCity())
                ->addCountry(new Country($payabel_model->getShippingCountry()));

            $customer = (new CustomerDetails())
                ->addFirstName($payabel_model->getCustomerFirstName())
                ->addLastName($payabel_model->getCustomerLastName())
                ->addAddress($address)
                ->addEmailAddress(new EmailAddress($payabel_model->getCustomerEmail()))
                ->addPhoneNumber(new PhoneNumber($payabel_model->getCustomerPhoneNumber()))
                ->addLocale($payabel_model->getCustomerLocale())
                ->addUserAgent(request()->header('User-Agent') ?? 'Unknown-User-Agent')
                ->addForwardedIp(new IpAddress(request()->ip()));

            $orderRequest = $orderRequest->addCustomer($customer)
                ->addDelivery($customer)
                ->addShoppingCart(new ShoppingCart($items));
        }

        return $multiSafepaySdk->getTransactionManager()->create($orderRequest);
    }

    public function getPaymentId()
    {
        return $this->provider_payment_object->getOrderId();
    }

    public function getPaymentUrl(): string
    {
        return $this->provider_payment_object->getPaymentUrl();
    }

    public function handleReturnNotification(Payment $payment, Request $request): PaymentStatusResponse
    {
        return $this->handleResponse($payment);
    }

    public function handleWebhookNotification(Payment $payment, Request $request): PaymentStatusResponse
    {
        $paymentId = $request->input('transactionid');

        if ($paymentId != $payment->provider_id) {
            abort(403);
        }

        return $this->handleResponse($payment);
    }

    public function convertStatus($status): string
    {
        switch ($status) {
            case 'initialized':
            case 'void':
            case 'reserved':
                return Payment::STATUS_OPEN;
                break;

            case 'completed':
                return Payment::STATUS_PAID;
                break;

            case 'declined':
            case 'uncleared':
                return Payment::STATUS_FAILED;
                break;

            case 'cancelled':
                return Payment::STATUS_CANCELED;
                break;

            case 'expired':
                return Payment::STATUS_EXPIRED;
                break;

            case 'refunded':
            case 'partial_refunded':
            case 'chargeback':
                return Payment::STATUS_REFUNDED;
                break;

            case 'shipped':
                // Goods have been shipped and payment is being finalized
                return Payment::STATUS_COMPLETED;
                break;

            default:
                throw new Exception("Unknown payment status {$status}");
                break;
        }
    }

    public function getPaymentStatus(Payment $payment)
    {
        $multiSafepaySdk = $this->getClient();
        $transactionManager = $multiSafepaySdk->getTransactionManager();

        try {
            return $transactionManager->get($payment->provider_id);
        } catch (NetworkExceptionInterface|ApiException $exception) {
            if (!$this->isTemporaryFailure($exception)) {
                throw $exception;
            }

            /**
             * The MultiSafepay API now and then stalls on or refuses a single
             * request. Ask once more before failing the webhook or the return.
             */
            return $transactionManager->get($payment->provider_id);
        }
    }

    /**
     * Whether asking MultiSafepay again can help. Besides a network error that
     * is a 5xx and the 401 "Client info: ERR_OTHER" their API occasionally
     * answers a valid key with. The HTTP status is read from the context: the
     * exception code is MultiSafepay's own (a plain text 504 gets 412), except
     * for the 501 and 503 the SDK throws without a context.
     */
    protected function isTemporaryFailure(NetworkExceptionInterface|ApiException $exception): bool
    {
        if ($exception instanceof NetworkExceptionInterface) {
            return true;
        }

        $http_status = (int) ($exception->getContextValue('http_response_code') ?? $exception->getCode());

        return $http_status === 401 || $http_status >= 500;
    }

    public function handleResponse(Payment $payment): PaymentStatusResponse
    {
        $payment_status = $this->getPaymentStatus($payment);

        /**
         * handleStatusResponse() reads the timestamps, consumer details and
         * payment type from this same order right after. Keep it, so a
         * webhook asks MultiSafepay once instead of twice; the second call
         * occasionally came back "Unauthorized" and failed a webhook whose
         * status had already been stored.
         */
        $this->payment_info_result = $payment_status;
        $status = $this->convertStatus($payment_status->getStatus());
        $paid_amount = intval($payment_status->getAmount());
        return new PaymentStatusResponse($status, $paid_amount);
    }

    public function getCanceledAt(Payment $payment): ?Carbon
    {
        $info = $this->getPaymentInfoFromTheProvider($payment);
        if ($payment->isCanceled()) {
            return Carbon::parse($info->getModified());
        }
        return null;
    }

    public function getExpiresAt(Payment $payment): ?Carbon
    {
        $info = $this->getPaymentInfoFromTheProvider($payment);
        if ($payment->isExpired()) {
            return Carbon::parse($info->getModified());
        }
        return null;
    }

    public function getFailedAt(Payment $payment): ?Carbon
    {
        $info = $this->getPaymentInfoFromTheProvider($payment);
        if ($payment->isFailed()) {
            return Carbon::parse($info->getModified());
        }
        return null;
    }

    public function getPaidAt(Payment $payment): ?Carbon
    {
        $info = $this->getPaymentInfoFromTheProvider($payment);
        if ($payment->isPaid()) {
            return Carbon::parse($info->getModified());
        }
        return null;
    }

    public function getConsumerName(Payment $payment): ?string
    {
        $info = $this->getPaymentInfoFromTheProvider($payment);
        return $info->getPaymentDetails()->getAccountHolderName();
    }

    public function getConsumerAccount(Payment $payment): ?string
    {
        $info = $this->getPaymentInfoFromTheProvider($payment);
        return $info->getPaymentDetails()->getAccountIban();
    }

    public function getConsumerBic(Payment $payment): ?string
    {
        $info = $this->getPaymentInfoFromTheProvider($payment);
        return $info->getPaymentDetails()->getAccountBic();
    }

    public function getPaymentTypeName(Payment $payment): ?string
    {
        $info = $this->getPaymentInfoFromTheProvider($payment);
        return $info->getPaymentDetails()->getType();
    }
}
