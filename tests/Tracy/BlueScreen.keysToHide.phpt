<?php declare(strict_types=1);

/**
 * Test: Tracy\BlueScreen hides sensitive data in the whole report
 */

use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


function login(string $user, string $password): never
{
	throw new ErrorException('Login failed', 0, E_WARNING);
}


test('argument hidden in the call stack is not readable in the dump of the exception', function () {
	$secret = bin2hex(random_bytes(8));
	try {
		login('john', $secret);
	} catch (ErrorException $e) {
	}

	$file = getTempDir() . '/' . bin2hex(random_bytes(4)) . '.html'; // renderToFile() does not overwrite a file
	(new Tracy\BlueScreen)->renderToFile(new RuntimeException('Wrapped', 0, $e), $file);

	Assert::contains('john', file_get_contents($file));
	Assert::notContains($secret, file_get_contents($file));
	Assert::notContains($secret, file_get_contents(substr($file, 0, -5) . '.md'));
});
