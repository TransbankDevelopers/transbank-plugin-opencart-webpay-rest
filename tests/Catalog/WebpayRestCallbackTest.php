<?php

namespace Transbank\Opencart\Webpay\Tests\Catalog;

use PHPUnit\Framework\TestCase;
use Transbank\Opencart\Webpay\Tests\Support\FakeCart;
use Transbank\Opencart\Webpay\Tests\Support\FakeConfig;
use Transbank\Opencart\Webpay\Tests\Support\FakeLanguage;
use Transbank\Opencart\Webpay\Tests\Support\FakeLoader;
use Transbank\Opencart\Webpay\Tests\Support\FakeLogHandler;
use Transbank\Opencart\Webpay\Tests\Support\FakeOrderModel;
use Transbank\Opencart\Webpay\Tests\Support\FakeRequest;
use Transbank\Opencart\Webpay\Tests\Support\FakeResponse;
use Transbank\Opencart\Webpay\Tests\Support\FakeSession;
use Transbank\Opencart\Webpay\Tests\Support\FakeTransbankSdk;
use Transbank\Opencart\Webpay\Tests\Support\FakeUrl;
use Transbank\Opencart\Webpay\Tests\Support\TestableWebpayRestController;
use Transbank\Webpay\WebpayPlus\Responses\TransactionCommitResponse;

class WebpayRestCallbackTest extends TestCase
{
    const PENDING_STATUS = 1;
    const CANCELED_STATUS = 7;
    const COMPLETED_STATUS = 5;
    const REJECTED_STATUS = 10;
    const SESSION_ORDER_ID = 4242;
    const SESSION_ORDER_TOTAL = 1000000;
    const SESSION_TOKEN = 'token-order-4242';
    const OTHER_ORDER_ID = 1111;
    const OTHER_ORDER_TOTAL = 1;
    const OTHER_ORDER_TOKEN = 'token-order-1111';
    const PRODUCT_IDS = [30, 42];

    private $controller;
    private $session;
    private $request;
    private $orders;
    private $response;
    private $sdk;
    private $log;
    private $loader;

    protected function setUp(): void
    {
        $_GET = [];
        $_POST = [];

        $this->session = new FakeSession();
        $this->request = new FakeRequest();
        $this->orders = new FakeOrderModel();
        $this->response = new FakeResponse();
        $this->sdk = new FakeTransbankSdk();
        $this->log = new FakeLogHandler();
        $this->loader = new FakeLoader();

        $this->orders->orders[self::SESSION_ORDER_ID] = [
            'order_id' => self::SESSION_ORDER_ID,
            'total' => self::SESSION_ORDER_TOTAL,
            'order_status_id' => self::PENDING_STATUS,
        ];
        $this->orders->orders[self::OTHER_ORDER_ID] = [
            'order_id' => self::OTHER_ORDER_ID,
            'total' => self::OTHER_ORDER_TOTAL,
            'order_status_id' => self::COMPLETED_STATUS,
        ];

        $registry = new \Registry();
        $registry->set('session', $this->session);
        $registry->set('request', $this->request);
        $registry->set('config', new FakeConfig([
            'payment_webpay_rest_completed_order_status' => self::COMPLETED_STATUS,
            'payment_webpay_rest_rejected_order_status' => self::REJECTED_STATUS,
            'payment_webpay_rest_canceled_order_status' => self::CANCELED_STATUS,
            'config_language' => 'es-cl',
            'config_name' => 'Tienda',
        ]));
        $registry->set('load', $this->loader);
        $registry->set('language', new FakeLanguage());
        $registry->set('url', new FakeUrl());
        $registry->set('response', $this->response);
        $registry->set('cart', new FakeCart(self::PRODUCT_IDS));
        $registry->set('model_checkout_order', $this->orders);

        $this->controller = new TestableWebpayRestController($registry);
        $this->controller->sdk = $this->sdk;
        $this->controller->logHandler = $this->log;
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
    }

    public function testIndexBindsCreatedTokenToSessionOrder()
    {
        $this->session->data['order_id'] = self::SESSION_ORDER_ID;
        $this->sdk->createdToken = self::SESSION_TOKEN;

        $this->controller->index();

        $this->assertSame(
            ['token' => self::SESSION_TOKEN, 'order_id' => self::SESSION_ORDER_ID],
            $this->session->data['webpay_rest_token']
        );
        $this->assertSame('WAITING', $this->session->data['paymentOk']);
    }

    public function testValidCommitCompletesOrderAndRedirectsToSuccess()
    {
        $this->givenPendingPaymentForSessionOrder();
        $this->sdk->commitResult = $this->commitResponse(self::SESSION_ORDER_ID, self::SESSION_ORDER_TOTAL, 0);

        $this->returnFromWebpay(self::SESSION_TOKEN);

        $this->assertSame([self::SESSION_TOKEN], $this->sdk->committedTokens);
        $this->assertOrderStatus(self::SESSION_ORDER_ID, self::COMPLETED_STATUS);
        $this->assertTrue($this->lastHistory()['notify']);
        $this->assertStringContainsString('checkout/success', $this->response->redirectedTo);
    }

    public function testCommitWithDifferentBuyOrderDoesNotChangeOrderStatus()
    {
        $this->givenPendingPaymentForSessionOrder();
        $this->sdk->commitResult = $this->commitResponse(self::OTHER_ORDER_ID, self::SESSION_ORDER_TOTAL, 0);

        $this->returnFromWebpay(self::SESSION_TOKEN);

        $this->assertMismatchRecorded(self::OTHER_ORDER_ID, self::SESSION_ORDER_TOTAL);
    }

    public function testCommitWithDifferentAmountDoesNotChangeOrderStatus()
    {
        $this->givenPendingPaymentForSessionOrder();
        $this->sdk->commitResult = $this->commitResponse(self::SESSION_ORDER_ID, self::OTHER_ORDER_TOTAL, 0);

        $this->returnFromWebpay(self::SESSION_TOKEN);

        $this->assertMismatchRecorded(self::SESSION_ORDER_ID, self::OTHER_ORDER_TOTAL);
    }

    public function testRejectedCommitForAnotherOrderDoesNotChangeOrderStatus()
    {
        $this->givenPendingPaymentForSessionOrder();
        $this->sdk->commitResult = $this->commitResponse(self::OTHER_ORDER_ID, self::OTHER_ORDER_TOTAL, -1);

        $this->returnFromWebpay(self::SESSION_TOKEN);

        $this->assertMismatchRecorded(self::OTHER_ORDER_ID, self::OTHER_ORDER_TOTAL);
    }

    public function testRejectedCommitForSessionOrderMarksOrderRejected()
    {
        $this->givenPendingPaymentForSessionOrder();
        $this->sdk->commitResult = $this->commitResponse(self::SESSION_ORDER_ID, self::SESSION_ORDER_TOTAL, -1);

        $this->returnFromWebpay(self::SESSION_TOKEN);

        $this->assertOrderStatus(self::SESSION_ORDER_ID, self::REJECTED_STATUS);
        $this->assertSame('FAIL', $this->session->data['paymentOk']);
        $this->assertSame(['extension/payment/webpay_rest_fail'], $this->loader->renderedViews);
    }

    public function testCommitErrorForSessionTokenKeepsRejectingOrder()
    {
        $this->givenPendingPaymentForSessionOrder();
        $this->sdk->commitResult = ['error' => 'Error al confirmar', 'detail' => 'Transaction already locked'];

        $this->returnFromWebpay(self::SESSION_TOKEN);

        $this->assertOrderStatus(self::SESSION_ORDER_ID, self::REJECTED_STATUS);
        $this->assertSame('Error al confirmar, Transaction already locked', $this->session->data['reject_text']);
    }

    public function testReportedScenarioDoesNotMarkExpensiveOrderAsPaid()
    {
        $this->givenPendingPaymentForSessionOrder();
        $this->sdk->commitResult = $this->commitResponse(self::OTHER_ORDER_ID, self::OTHER_ORDER_TOTAL, 0);

        $this->returnFromWebpay(self::OTHER_ORDER_TOKEN);

        $this->assertSame([], $this->sdk->committedTokens);
        $this->assertOrderStatus(self::SESSION_ORDER_ID, self::PENDING_STATUS);
        $this->assertOrderStatus(self::OTHER_ORDER_ID, self::COMPLETED_STATUS);
        $this->assertFalse($this->lastHistory()['notify']);
        $this->assertTokenOnlyMaskedInRecords(self::OTHER_ORDER_TOKEN);
    }

    public function testValidCommitForDecimalOrderTotalCompletesOrder()
    {
        $this->orders->orders[self::SESSION_ORDER_ID]['total'] = '1000000.0000';
        $this->givenPendingPaymentForSessionOrder();
        $this->sdk->commitResult = $this->commitResponse(self::SESSION_ORDER_ID, self::SESSION_ORDER_TOTAL, 0);

        $this->returnFromWebpay(self::SESSION_TOKEN);

        $this->assertOrderStatus(self::SESSION_ORDER_ID, self::COMPLETED_STATUS);
    }

    public function testTokenWithoutSessionBindingDoesNotChangeOrderStatus()
    {
        $this->session->data['order_id'] = self::SESSION_ORDER_ID;
        $this->session->data['paymentOk'] = 'WAITING';
        $this->sdk->commitResult = $this->commitResponse(self::SESSION_ORDER_ID, self::SESSION_ORDER_TOTAL, 0);

        $this->returnFromWebpay(self::SESSION_TOKEN);

        $this->assertSame([], $this->sdk->committedTokens);
        $this->assertOrderStatus(self::SESSION_ORDER_ID, self::PENDING_STATUS);
    }

    public function testCommittedTokenCannotChangeOrderStatusAgain()
    {
        $this->givenPendingPaymentForSessionOrder();
        $this->sdk->commitResult = $this->commitResponse(self::SESSION_ORDER_ID, self::SESSION_ORDER_TOTAL, -1);
        $this->returnFromWebpay(self::SESSION_TOKEN);
        $this->session->data['paymentOk'] = 'WAITING';
        $this->sdk->commitResult = $this->commitResponse(self::SESSION_ORDER_ID, self::SESSION_ORDER_TOTAL, 0);

        $this->returnFromWebpay(self::SESSION_TOKEN);

        $this->assertSame([self::SESSION_TOKEN], $this->sdk->committedTokens);
        $this->assertOrderStatus(self::SESSION_ORDER_ID, self::REJECTED_STATUS);
    }

    public function testAbortedPaymentForSessionOrderCancelsOrder()
    {
        $this->givenPendingPaymentForSessionOrder();

        $this->abortFromWebpay(self::SESSION_ORDER_ID, self::SESSION_TOKEN);

        $this->assertOrderStatus(self::SESSION_ORDER_ID, self::CANCELED_STATUS);
        $this->assertArrayNotHasKey('webpay_rest_token', $this->session->data);
        $this->assertSame(['extension/payment/webpay_rest_fail'], $this->loader->renderedViews);
    }

    public function testAbortedPaymentWithAnotherBuyOrderDoesNotChangeOrderStatus()
    {
        $this->givenPendingPaymentForSessionOrder();

        $this->abortFromWebpay(self::OTHER_ORDER_ID, self::SESSION_TOKEN);

        $this->assertOrderStatus(self::SESSION_ORDER_ID, self::PENDING_STATUS);
        $this->assertFalse($this->lastHistory()['notify']);
        $this->assertLoggedError((string) self::OTHER_ORDER_ID);
    }

    public function testAbortedPaymentWithAnotherTokenDoesNotChangeOrderStatus()
    {
        $this->givenPendingPaymentForSessionOrder();

        $this->abortFromWebpay(self::SESSION_ORDER_ID, self::OTHER_ORDER_TOKEN);

        $this->assertOrderStatus(self::SESSION_ORDER_ID, self::PENDING_STATUS);
        $this->assertTokenOnlyMaskedInRecords(self::OTHER_ORDER_TOKEN);
    }

    public function testTimedOutPaymentForSessionOrderCancelsOrder()
    {
        $this->givenPendingPaymentForSessionOrder();

        $this->abortFromWebpay(self::SESSION_ORDER_ID, null);

        $this->assertOrderStatus(self::SESSION_ORDER_ID, self::CANCELED_STATUS);
    }

    private function givenPendingPaymentForSessionOrder()
    {
        $this->session->data['order_id'] = self::SESSION_ORDER_ID;
        $this->session->data['paymentOk'] = 'WAITING';
        $this->session->data['webpay_rest_token'] = [
            'token' => self::SESSION_TOKEN,
            'order_id' => self::SESSION_ORDER_ID,
        ];
    }

    private function returnFromWebpay($token)
    {
        $_GET = [
            'session_id' => 'customer-session',
            'ph_' => hash('sha512', self::SESSION_ORDER_TOTAL . self::SESSION_ORDER_ID . json_encode(self::PRODUCT_IDS)),
            'token_ws' => $token,
        ];
        $this->request->get = $_GET;
        $this->loader->renderedViews = [];

        $this->controller->callback();
    }

    private function abortFromWebpay($buyOrder, $token)
    {
        $_POST = ['TBK_ID_SESION' => 'customer-session-id', 'TBK_ORDEN_COMPRA' => (string) $buyOrder];
        if ($token !== null) {
            $_POST['TBK_TOKEN'] = $token;
        }
        $_GET = ['session_id' => 'customer-session'];
        $this->request->server['REQUEST_METHOD'] = 'POST';
        $this->request->post = $_POST;
        $this->loader->renderedViews = [];

        $this->controller->callback();
    }

    private function commitResponse($buyOrder, $amount, $responseCode)
    {
        return new TransactionCommitResponse([
            'vci' => 'TSY',
            'amount' => $amount,
            'status' => $responseCode === 0 ? 'AUTHORIZED' : 'FAILED',
            'buy_order' => (string) $buyOrder,
            'session_id' => '4242' . '20261209120000',
            'card_detail' => ['card_number' => '6623'],
            'accounting_date' => '1209',
            'transaction_date' => '2026-12-09T12:00:00.000Z',
            'authorization_code' => '1213',
            'payment_type_code' => 'VN',
            'response_code' => $responseCode,
            'installments_number' => 0,
        ]);
    }

    private function assertMismatchRecorded($receivedBuyOrder, $receivedAmount)
    {
        $this->assertOrderStatus(self::SESSION_ORDER_ID, self::PENDING_STATUS);
        $history = $this->lastHistory();
        $this->assertSame(self::SESSION_ORDER_ID, $history['order_id']);
        $this->assertFalse($history['notify']);
        $this->assertStringContainsString((string) $receivedBuyOrder, $history['comment']);
        $this->assertStringContainsString((string) $receivedAmount, $history['comment']);
        $this->assertLoggedError((string) $receivedBuyOrder);
        $this->assertLoggedError((string) $receivedAmount);
        $this->assertNull($this->response->redirectedTo);
        $this->assertSame(['extension/payment/webpay_rest_fail'], $this->loader->renderedViews);
    }

    private function assertTokenOnlyMaskedInRecords($token)
    {
        $logs = implode("\n", $this->log->errors);
        $this->assertStringContainsString(substr($token, -6), $logs);
        $this->assertStringNotContainsString($token, $logs);
        foreach ($this->orders->history as $history) {
            $this->assertStringNotContainsString(substr($token, -6), $history['comment']);
        }
    }

    private function assertOrderStatus($orderId, $expectedStatus)
    {
        $this->assertSame($expectedStatus, $this->orders->orders[$orderId]['order_status_id']);
    }

    private function assertLoggedError($fragment)
    {
        $this->assertNotEmpty($this->log->errors);
        $this->assertStringContainsString($fragment, implode("\n", $this->log->errors));
    }

    private function lastHistory()
    {
        $this->assertNotEmpty($this->orders->history);
        return $this->orders->history[count($this->orders->history) - 1];
    }
}
