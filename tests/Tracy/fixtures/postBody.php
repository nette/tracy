<?php declare(strict_types=1);

require __DIR__ . '/../../../vendor/autoload.php';

$data = json_decode((string) file_get_contents('php://input'), true);
(new Tracy\BlueScreen)->render(new Exception('Login failed: ' . ($data['password'] ?? '')));
