<?php

namespace Transbank\Opencart\Webpay\Tests\Support;

class FakeSession
{
    public $data = [];

    public function getId()
    {
        return 'customer-session';
    }

    public function start($sessionId)
    {
        return $sessionId;
    }
}

class FakeRequest
{
    public $server = ['REQUEST_METHOD' => 'GET'];
    public $get = [];
    public $post = [];
}

class FakeConfig
{
    private $values;

    public function __construct(array $values)
    {
        $this->values = $values;
    }

    public function get($key)
    {
        return $this->values[$key] ?? null;
    }
}

class FakeLoader
{
    public $renderedViews = [];

    public function language($route)
    {
        return $route;
    }

    public function model($route)
    {
        return $route;
    }

    public function controller($route)
    {
        return '';
    }

    public function view($template, $data = [])
    {
        $this->renderedViews[] = $template;
        return $template;
    }
}

class FakeLanguage
{
    public function get($key)
    {
        return $key;
    }
}

class FakeUrl
{
    public function link($route, $args = '', $secure = false)
    {
        return 'https://shop.test/index.php?route=' . $route;
    }
}

class FakeResponse
{
    public $output;
    public $redirectedTo;

    public function setOutput($output)
    {
        $this->output = $output;
    }

    public function redirect($url)
    {
        $this->redirectedTo = $url;
    }
}

class FakeCart
{
    private $productIds;

    public function __construct(array $productIds)
    {
        $this->productIds = $productIds;
    }

    public function getProducts()
    {
        return array_map(function ($productId) {
            return ['product_id' => $productId];
        }, $this->productIds);
    }
}

class FakeOrderModel
{
    public $orders = [];
    public $history = [];

    public function getOrder($orderId)
    {
        return $this->orders[$orderId] ?? false;
    }

    public function addOrderHistory($orderId, $orderStatusId, $comment = '', $notify = false)
    {
        $this->history[] = [
            'order_id' => $orderId,
            'order_status_id' => $orderStatusId,
            'comment' => $comment,
            'notify' => $notify,
        ];
        if (isset($this->orders[$orderId])) {
            $this->orders[$orderId]['order_status_id'] = $orderStatusId;
        }
    }
}

class FakeTransbankSdk
{
    public $commitResult;
    public $committedTokens = [];
    public $createdToken = 'token-created';

    public function initTransaction($amount, $sessionId, $buyOrder, $returnUrl)
    {
        return ['url' => 'https://webpay.test/init', 'token_ws' => $this->createdToken];
    }

    public function commitTransaction($tokenWs)
    {
        $this->committedTokens[] = $tokenWs;
        return $this->commitResult;
    }
}

class FakeLogHandler
{
    public $errors = [];
    public $infos = [];

    public function logInfo($message)
    {
        $this->infos[] = $message;
    }

    public function logError($message)
    {
        $this->errors[] = $message;
    }
}
