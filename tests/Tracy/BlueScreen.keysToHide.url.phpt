<?php declare(strict_types=1);

/**
 * Test: Tracy\BlueScreen hides values of sensitive query parameters in the URL
 */

use Tester\{Assert, Environment};
use Tracy\BlueScreen;

require __DIR__ . '/../bootstrap.php';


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
