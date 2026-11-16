<?php declare(strict_types=1);

/**
 * Test: Tracy\BlueScreen::renderAgent() hides sensitive request headers
 */

use Tester\{Assert, Environment};

require __DIR__ . '/../bootstrap.php';

if (PHP_SAPI === 'cli') {
	Environment::skip('HTTP request is not rendered in CLI');
}

// php-cgi takes the request headers from the environment
putenv('HTTP_AUTHORIZATION=Bearer secret-token');
putenv('HTTP_X_API_KEY=secret-key');
putenv('HTTP_X_PLAIN=plain-value');

if (!isset(apache_request_headers()['X-Plain'])) {
	Environment::skip('Request headers cannot be changed at runtime');
}

$_SERVER['REQUEST_METHOD'] = 'GET';


test('keysToHide', function () {
	$blueScreen = new Tracy\BlueScreen;
	$blueScreen->keysToHide[] = 'X-Api-Key';
	$output = $blueScreen->renderAgent(new Exception);

	Assert::contains("'Authorization' => \\*\\*\\*\\*\\* (string)", $output);
	Assert::contains("'X-Api-Key' => \\*\\*\\*\\*\\* (string)", $output);
	Assert::contains("'X-Plain' => 'plain-value'", $output);
});


test('scrubber', function () {
	$blueScreen = new Tracy\BlueScreen;
	$blueScreen->scrubber = fn(string $key): bool => strcasecmp($key, 'x-plain') === 0;
	$output = $blueScreen->renderAgent(new Exception);

	Assert::contains("'X-Plain' => \\*\\*\\*\\*\\* (string)", $output);
});
