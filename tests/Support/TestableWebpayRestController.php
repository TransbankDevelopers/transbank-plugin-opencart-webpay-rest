<?php

namespace Transbank\Opencart\Webpay\Tests\Support;

class TestableWebpayRestController extends \ControllerExtensionPaymentWebpayRest
{
    public $sdk;
    public $logHandler;

    protected function getTransbankSdkWebpay()
    {
        return $this->sdk;
    }

    protected function getLogHandler()
    {
        return $this->logHandler;
    }
}
