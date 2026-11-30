<?php declare(strict_types=1);

/**
 * Test: Tracy\BlueScreen in production mode hides also the session cookie and cookie headers
 */

use Tester\{Assert, Environment};
use Tracy\Debugger;

// before the bootstrap starts the output
$remember = bin2hex(random_bytes(8));
header("Set-Cookie: remember=$remember");

require __DIR__ . '/../bootstrap.php';


if (PHP_SAPI === 'cli') {
	Environment::skip('HTTP section is not rendered in CLI');
}


/** @return array{string, string} */
function render(Throwable $e, string $name, bool $productionMode): array
{
	$file = getTempDir() . "/$name-" . bin2hex(random_bytes(4)) . '.html'; // renderToFile() does not overwrite a file
	$orig = Debugger::$productionMode;
	Debugger::$productionMode = $productionMode;
	try {
		Debugger::getBlueScreen()->renderToFile($e, $file);
	} finally {
		Debugger::$productionMode = $orig;
	}

	return [file_get_contents($file), file_get_contents(substr($file, 0, -5) . '.md')];
}


test('session cookie and cookie headers are hidden in the HTTP section', function () {
	$remember = $GLOBALS['remember']; // a variable passed via use() would be dumped with the closure in the stack trace
	$sid = bin2hex(random_bytes(8));
	$other = bin2hex(random_bytes(8));
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['HTTP_HOST'] = 'example.com';
	$_SERVER['REQUEST_URI'] = '/page';
	$_SERVER['HTTP_COOKIE'] = 'lang=cs; other=' . $other;
	$_COOKIE = [session_name() => $sid, 'lang' => 'cs'];

	[$html, $md] = render(new Exception, 'cookies-production', productionMode: true);
	Assert::contains('<th>HTTP_COOKIE</th>', $html);
	Assert::contains('<th>Set-Cookie</th>', $html);
	foreach ([$sid, $other, $remember] as $value) {
		Assert::notContains($value, $html);
	}

	Assert::notContains($sid, $md);

	[$html, $md] = render(new Exception, 'cookies-development', productionMode: false);
	foreach ([$sid, $other, $remember] as $value) {
		Assert::contains($value, $html);
	}

	Assert::contains($sid, $md);

	$_COOKIE = [];
	unset($_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'], $_SERVER['HTTP_COOKIE']);
});
