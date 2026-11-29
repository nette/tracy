<?php declare(strict_types=1);

/**
 * Test: Tracy\Logger hides values of sensitive query parameters in the log line
 */

use Tester\{Assert, Environment};
use Tracy\Logger;

require __DIR__ . '/../bootstrap.php';

if (PHP_SAPI === 'cli') {
	Environment::skip('URL is not the source in CLI');
}


test('URL in the log line', function () {
	$secret = bin2hex(random_bytes(8));
	$_SERVER['HTTP_HOST'] = 'example.com';
	$_SERVER['REQUEST_URI'] = "/page?user=john&password=$secret";

	$logger = new Logger(getTempDir());
	$logger->log('message', 'url');
	$line = file_get_contents(getTempDir() . '/url.log');

	Assert::contains('@  http://example.com/page?user=john&password=*****', $line);
	Assert::notContains($secret, $line);
});
