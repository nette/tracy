<?php declare(strict_types=1);

/**
 * Test: Tracy\Logger hides values found under sensitive keys of the request in the log line
 */

use Tester\Assert;
use Tracy\Logger;

require __DIR__ . '/../bootstrap.php';


test('value from the request is hidden in the message', function () {
	$secret = bin2hex(random_bytes(8));
	$_POST = ['password' => $secret];

	$logger = new Logger(getTempDir());
	$logger->log(new RuntimeException("Invalid password '$secret'"), 'values');
	$line = file_get_contents(getTempDir() . '/values.log');

	Assert::contains("RuntimeException: Invalid password '*****'", $line);
	Assert::notContains($secret, $line);
});
