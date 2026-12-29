<?php declare(strict_types=1);

/**
 * Test: Tracy\Logger hides sensitive data in a logged array
 */

use Tester\Assert;
use Tracy\{Debugger, Logger};

require __DIR__ . '/../bootstrap.php';


test('default keysToHide', function () {
	$message = Logger::formatMessage(['user' => 'john', 'password' => 'secret', 'context' => ['pin' => '1234']]);

	Assert::contains("'user' => 'john'", $message);
	Assert::contains("'password' => ***** (string)", $message);
	Assert::notContains('1234', $message);
});


test('keysToHide and scrubber of the BlueScreen', function () {
	$blueScreen = Debugger::getBlueScreen();
	$blueScreen->keysToHide[] = 'token';
	$blueScreen->keysToHide[] = 'X-Api-Key';
	$blueScreen->scrubber = fn(string $key): bool => $key === 'apiKey';

	Assert::same(
		"array (3)\n   'token' => ***** (string)\n   'apiKey' => ***** (string)\n   'HTTP_X_API_KEY' => ***** (string)",
		Logger::formatMessage(['token' => 'abc', 'apiKey' => 'def', 'HTTP_X_API_KEY' => 'ghi']),
	);
});
