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
	$blueScreen->scrubber = fn(string $key): bool => $key === 'apiKey';

	Assert::same(
		"array (2)\n   'token' => ***** (string)\n   'apiKey' => ***** (string)",
		Logger::formatMessage(['token' => 'abc', 'apiKey' => 'def']),
	);
});
