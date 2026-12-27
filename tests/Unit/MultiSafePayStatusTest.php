<?php

namespace Marshmallow\Payable\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use Marshmallow\Payable\Models\Payment;
use PHPUnit\Framework\Attributes\Test;
use Marshmallow\Payable\Tests\TestCase;
use MultiSafepay\Exception\ApiException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Marshmallow\Payable\Providers\MultiSafePay;

class MultiSafePayStatusTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        config(['payable.multisafepay.key' => 'test-key']);
    }

    /**
     * A webhook read the order once for the status and once more for the
     * consumer details. That second call occasionally came back
     * "Unauthorized" and failed a webhook whose status had already been
     * stored. The mock holds exactly one response, so a second call fails.
     */
    #[Test]
    public function a_webhook_reads_the_order_from_multisafepay_once(): void
    {
        $mock = new MockHandler([$this->orderResponse('completed')]);
        $provider = $this->multiSafePayWith($mock);
        $payment = new Payment(['provider_id' => 'order-1']);

        $response = $provider->handleResponse($payment);

        $this->assertSame(Payment::STATUS_PAID, $response->getStatus());
        $this->assertSame('J. Jansen', $provider->getConsumerName($payment));
        $this->assertSame('NL02ABNA0123456789', $provider->getConsumerAccount($payment));
        $this->assertSame('IDEAL', $provider->getPaymentTypeName($payment));
        $this->assertSame(0, $mock->count());
    }

    /**
     * The MultiSafepay API sometimes stalls on a single request; the webhook
     * then failed with "Idle timeout reached" after a full minute.
     */
    #[Test]
    public function a_stalled_request_is_asked_once_more(): void
    {
        $mock = new MockHandler([
            $this->timeout(),
            $this->orderResponse('completed'),
        ]);

        $response = $this->multiSafePayWith($mock)->handleResponse(new Payment(['provider_id' => 'order-1']));

        $this->assertSame(Payment::STATUS_PAID, $response->getStatus());
        $this->assertSame(0, $mock->count());
    }

    #[Test]
    public function it_gives_up_after_the_second_stalled_request(): void
    {
        $mock = new MockHandler([$this->timeout(), $this->timeout()]);

        $this->expectException(NetworkExceptionInterface::class);

        $this->multiSafePayWith($mock)->handleResponse(new Payment(['provider_id' => 'order-1']));
    }

    /**
     * MultiSafepay occasionally refuses or drops a single request for an order
     * it does have; the webhook then answered 500.
     */
    #[Test]
    #[DataProvider('temporaryFailures')]
    public function a_temporary_api_failure_is_asked_once_more(Response $failure): void
    {
        $mock = new MockHandler([$failure, $this->orderResponse('completed')]);

        $response = $this->multiSafePayWith($mock)->handleResponse(new Payment(['provider_id' => 'order-1']));

        $this->assertSame(Payment::STATUS_PAID, $response->getStatus());
        $this->assertSame(0, $mock->count());
    }

    public static function temporaryFailures(): array
    {
        return [
            'unauthorized without client info' => [self::errorResponse(401, "Unauthorized - Client info: ERR_OTHER - result of function 'clientinfo' not found")],
            'plain text gateway timeout' => [new Response(504, [], 'Gateway Timeout')],
            'service unavailable' => [new Response(503, [], 'Service Unavailable')],
        ];
    }

    /**
     * The webhook has to fail then: that is what makes MultiSafepay send the
     * notification again.
     */
    #[Test]
    public function it_gives_up_after_the_second_temporary_api_failure(): void
    {
        $mock = new MockHandler([
            new Response(504, [], 'Gateway Timeout'),
            new Response(504, [], 'Gateway Timeout'),
            $this->orderResponse('completed'),
        ]);

        try {
            $this->multiSafePayWith($mock)->handleResponse(new Payment(['provider_id' => 'order-1']));
            $this->fail('The second failure should be thrown.');
        } catch (ApiException $exception) {
            $this->assertSame(504, $exception->getContextValue('http_response_code'));
        }

        $this->assertSame(1, $mock->count());
    }

    #[Test]
    public function an_order_multisafepay_does_not_know_is_not_asked_again(): void
    {
        $mock = new MockHandler([
            self::errorResponse(404, 'Order not found'),
            $this->orderResponse('completed'),
        ]);

        try {
            $this->multiSafePayWith($mock)->handleResponse(new Payment(['provider_id' => 'order-1']));
            $this->fail('An unknown order should be thrown.');
        } catch (ApiException $exception) {
            $this->assertSame('Order not found', $exception->getMessage());
        }

        $this->assertSame(1, $mock->count());
    }

    #[Test]
    public function the_http_client_does_not_wait_out_the_socket_timeout(): void
    {
        $client = (fn () => $this->httpClient())->call(new MultiSafePay);

        $this->assertInstanceOf(Client::class, $client);
        $this->assertSame(20, $client->getConfig('timeout'));
        $this->assertSame(5, $client->getConfig('connect_timeout'));
    }

    protected function timeout(): ConnectException
    {
        return new ConnectException(
            'cURL error 28: Operation timed out',
            new Request('GET', 'https://api.multisafepay.com/v1/json/orders/order-1')
        );
    }

    protected function multiSafePayWith(MockHandler $mock): MultiSafePay
    {
        return new class(new Client(['handler' => HandlerStack::create($mock)])) extends MultiSafePay
        {
            public function __construct(private ClientInterface $client) {}

            protected function httpClient(): ClientInterface
            {
                return $this->client;
            }
        };
    }

    protected static function errorResponse(int $status, string $message): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode([
            'success' => false,
            'data' => [],
            'error_code' => $status,
            'error_info' => $message,
        ]));
    }

    protected function orderResponse(string $status): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'success' => true,
            'data' => [
                'order_id' => 'order-1',
                'status' => $status,
                'amount' => 1000,
                'currency' => 'EUR',
                'modified' => '2026-11-03T10:37:09',
                'payment_details' => [
                    'account_holder_name' => 'J. Jansen',
                    'account_iban' => 'NL02ABNA0123456789',
                    'account_bic' => 'ABNANL2A',
                    'type' => 'IDEAL',
                ],
            ],
        ]));
    }
}
