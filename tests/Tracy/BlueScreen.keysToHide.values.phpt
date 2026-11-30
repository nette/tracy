<?php declare(strict_types=1);

/**
 * Test: Tracy\BlueScreen hides values found under sensitive keys of the request wherever else they occur
 */

use Tester\{Assert, Environment};

require __DIR__ . '/../bootstrap.php';


function verify(): never
{
	throw new RuntimeException('Verification failed');
}


/** @return array{string, string} */
function render(Throwable $e, string $name): array
{
	$file = getTempDir() . "/$name-" . bin2hex(random_bytes(4)) . '.html'; // renderToFile() does not overwrite a file
	(new Tracy\BlueScreen)->renderToFile($e, $file);
	return [file_get_contents($file), file_get_contents(substr($file, 0, -5) . '.md')];
}


test('value is not readable as an argument without a name', function () {
	$secret = bin2hex(random_bytes(8));
	$_POST = ['password' => $secret];
	$check = function () {
		throw new RuntimeException('Check failed');
	};
	try {
		$check('john', $secret);
	} catch (RuntimeException $closure) {
	}

	try {
		verify('john', $secret, ['options' => ['nested' => $secret]]);
	} catch (RuntimeException $function) {
	}

	foreach (['closure' => $closure, 'function' => $function] as $name => $e) {
		[$html, $md] = render($e, "args-$name");
		Assert::contains('#1 = \'\*\*\*\*\*\'', $md);
		Assert::notContains($secret, $html);
		Assert::notContains($secret, $md);
	}
});


test('value is not readable in the exception message and the last muted error', function () {
	$secret = bin2hex(random_bytes(8));
	$_POST = ['password' => $secret];
	@trigger_error("Muted $secret", E_USER_NOTICE); // @ makes it the last muted error

	[$html, $md] = render(new LogicException('Wrapper', 0, new RuntimeException("Invalid password '$secret'")), 'message');
	Assert::match('~<h3>User Notice: Muted \*{5}</h3>~', $html);
	Assert::notContains($secret, $html);
	Assert::match("~^## Caused by: RuntimeException: Invalid password '(\\\\\\*){5}'\r?$~m", $md);
	Assert::notContains($secret, $md);
});


test('value is not readable inside other strings, also URL-encoded', function () {
	$hex = bin2hex(random_bytes(8));
	$secret = "$hex /&";
	$_POST = ['password' => $secret];
	$_SERVER['HTTP_COOKIE'] = 'lang=cs; sid=' . $secret;
	$_SERVER['HTTP_REFERER'] = 'http://example.com/?q=' . urlencode($secret);

	[$html] = render(new Exception, 'strings');
	Assert::match('~<th>HTTP_COOKIE</th>\s*<td><pre[^>]*>\s*<span[^>]*><span>\'</span>lang=cs; sid=\*{5}<span>~', $html);
	Assert::match('~<th>HTTP_REFERER</th>\s*<td><pre[^>]*>\s*<span[^>]*><span>\'</span>http://example\.com/\?q=\*{5}<span>~', $html);
	Assert::notContains($hex, $html);
	unset($_SERVER['HTTP_COOKIE'], $_SERVER['HTTP_REFERER']);
});


test('value shorter than the limit is left alone where it has no name', function () {
	$short = substr(bin2hex(random_bytes(4)), 0, Tracy\Redactor::MinValueLength - 1);
	$_POST = ['password' => $short];

	[, $md] = render(new RuntimeException("Invalid password '$short'"), 'short');
	Assert::contains("Invalid password '$short'", $md);
});


if (PHP_SAPI === 'cli') {
	Environment::skip('HTTP section is not rendered in CLI');
}


test('value is not readable in the URL of the request', function () {
	$hex = bin2hex(random_bytes(8));
	$secret = "$hex /&";
	$_POST = ['password' => $secret];
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_SERVER['HTTP_HOST'] = 'example.com';
	$_SERVER['REQUEST_URI'] = '/page?q=' . urlencode($secret);

	[$html, $md] = render(new Exception, 'url');
	Assert::contains('<!-- http://example.com/page?q=***** -->', $html);
	Assert::notContains($hex, $html);
	Assert::match('~^POST http://example\.com/page\?q=(\\\\\*){5}\r?$~m', $md);
	Assert::notContains($hex, $md);
});
