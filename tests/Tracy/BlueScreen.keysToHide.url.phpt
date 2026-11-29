<?php declare(strict_types=1);

/**
 * Test: Tracy\BlueScreen hides values of sensitive query parameters in the URL
 */

use Tester\{Assert, Environment};
use Tracy\BlueScreen;

require __DIR__ . '/../bootstrap.php';


test('values of sensitive parameters are hidden, the rest of the URL is kept', function () {
	$bs = new BlueScreen;
	Assert::same('/a=b/?user=john&password=*****&x', $bs->hideSensitiveQuery('/a=b/?user=john&password=secret&x'));
	Assert::same('user=john&PassWord=*****&password', $bs->hideSensitiveQuery('user=john&PassWord=secret&password'));
	Assert::same('?pass%77ord=*****&a+b=%41', $bs->hideSensitiveQuery('?pass%77ord=secret&a+b=%41'));
	Assert::same('?password=*****&b=1', $bs->hideSensitiveQuery('?password=&b=1'));
	Assert::same('?password', $bs->hideSensitiveQuery('?password'));
	Assert::same('/password=secret', $bs->hideSensitiveQuery('/password=secret'));
});


test('name is judged as a whole and by its [segments]', function () {
	$bs = new BlueScreen;
	$bs->keysToHide[] = 'a[b]';
	Assert::same('?a[password]=*****&a%5Bx%5D%5Bpassword%5D=*****', $bs->hideSensitiveQuery('?a[password]=1&a%5Bx%5D%5Bpassword%5D=2'));
	Assert::same('?a[b]=*****&a[c]=3', $bs->hideSensitiveQuery('?a[b]=1&a[c]=3'));
	Assert::same('?password[]=*****', $bs->hideSensitiveQuery('?password[]=1'));
});


test('scrubber gets decoded name and value', function () {
	$bs = new BlueScreen;
	$args = [];
	$bs->scrubber = function (string $key, mixed $value, ?string $class) use (&$args): bool {
		$args[] = [$key, $value, $class];
		return $value === 'top secret';
	};
	Assert::same('?x%5Bk%5D=*****', $bs->hideSensitiveQuery('?x%5Bk%5D=top+secret'));
	Assert::same([['x[k]', 'top secret', null]], $args);
});


test('pathological input', function () {
	$bs = new BlueScreen;
	foreach (['&a=', '&a', '[[', '%', '?', '=', 'a'] as $fragment) {
		$s = str_repeat($fragment, (int) ceil(10000 / strlen($fragment)));
		Assert::same($s, $bs->hideSensitiveQuery($s));
	}

	$s = '?' . str_repeat('password=x&', 1000);
	Assert::same('?' . str_repeat('password=*****&', 1000), $bs->hideSensitiveQuery($s));
});


test('$_SERVER shows URLs and query strings with hidden values', function () {
	$secret = bin2hex(random_bytes(8));
	$_SERVER['QUERY_STRING'] = $_SERVER['REDIRECT_QUERY_STRING'] = "user=john&password=$secret&a%5Bpassword%5D=$secret";
	$_SERVER['REQUEST_URI'] = $_SERVER['REDIRECT_URL'] = '/page?' . $_SERVER['QUERY_STRING'];
	$_SERVER['HTTP_REFERER'] = 'http://example.com/page?' . $_SERVER['QUERY_STRING'];

	$file = getTempDir() . '/' . bin2hex(random_bytes(4)) . '.html'; // renderToFile() does not overwrite a file
	(new BlueScreen)->renderToFile(new Exception, $file);

	foreach (BlueScreen::UrlVariables as $name) {
		Assert::match("~<th>$name</th>\\s*<td>.*user=john.*password=\\*{5}~", file_get_contents($file));
	}

	Assert::notContains($secret, file_get_contents($file));
	Assert::notContains($secret, file_get_contents(substr($file, 0, -5) . '.md'));
});


if (PHP_SAPI === 'cli') {
	Environment::skip('HTTP section is not rendered in CLI');
}


test('URL of the request is shown with hidden values', function () {
	$secret = bin2hex(random_bytes(8));
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['HTTP_HOST'] = 'example.com';
	$_SERVER['REQUEST_URI'] = "/page?user=john&password=$secret";
	unset($_SERVER['QUERY_STRING']);

	$file = getTempDir() . '/' . bin2hex(random_bytes(4)) . '.html'; // renderToFile() does not overwrite a file
	(new BlueScreen)->renderToFile(new Exception, $file);
	$html = file_get_contents($file);
	$md = file_get_contents(substr($file, 0, -5) . '.md');

	Assert::contains('<!-- http://example.com/page?user=john&amp;password=***** -->', $html);
	Assert::contains('href="http://example.com/page?user=john&amp;password=*****"', $html);
	Assert::notContains($secret, $html);
	Assert::match('~^GET http://example\.com/page\?user=john&password=(\\\\\*){5}\r?$~m', $md);
	Assert::match('~^\| Source \| http://example\.com/page\?user=john&password=(\\\\\*){5} \|\r?$~m', $md);
	Assert::notContains($secret, $md);
});
