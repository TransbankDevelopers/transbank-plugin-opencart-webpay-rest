<?php

define('DIR_SYSTEM', dirname(__DIR__) . '/src/upload/system/');
define('DIR_STORAGE', sys_get_temp_dir() . '/webpay-rest-tests/');

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/OpenCartStubs.php';
require_once __DIR__ . '/Support/OpenCartFakes.php';
require_once dirname(__DIR__) . '/src/upload/catalog/controller/extension/payment/webpay_rest.php';
require_once __DIR__ . '/Support/TestableWebpayRestController.php';
