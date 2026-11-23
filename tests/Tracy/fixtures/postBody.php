<?php declare(strict_types=1);

require __DIR__ . '/../../../vendor/autoload.php';

(new Tracy\BlueScreen)->render(new Exception('Login failed'));
