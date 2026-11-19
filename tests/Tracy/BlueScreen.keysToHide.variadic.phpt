<?php declare(strict_types=1);

/**
 * Test: Tracy\BlueScreen hides arguments of a sensitive variadic parameter
 */

use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


function login(string $user, string ...$password): never
{
	throw new Exception('Login failed');
}


test('arguments of a variadic parameter are hidden under its name', function () {
	$first = bin2hex(random_bytes(8));
	$second = bin2hex(random_bytes(8));
	try {
		login('john', $first, $second);
	} catch (Throwable $e) {
	}

	$file = getTempDir() . '/' . bin2hex(random_bytes(4)) . '.html'; // renderToFile() does not overwrite a file
	(new Tracy\BlueScreen)->renderToFile($e, $file);
	$html = file_get_contents($file);
	$md = file_get_contents(substr($file, 0, -5) . '.md');

	Assert::contains('john', $html);
	Assert::contains('#2', $html);
	Assert::notContains($first, $html);
	Assert::notContains($second, $html);

	Assert::contains('john', $md);
	Assert::contains('#2', $md);
	Assert::notContains($first, $md);
	Assert::notContains($second, $md);
});
