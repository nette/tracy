<?php declare(strict_types=1);

/**
 * Test: Tracy\BlueScreen shows the POST body only as data the filter applies to
 */

use Tester\{Assert, Environment};

require __DIR__ . '/../bootstrap.php';


if (PHP_SAPI === 'cli') {
	Environment::skip('HTTP section is not rendered in CLI');
}


/** Renders the BlueScreen of a POST request with the given body in a php-cgi process of its own. */
function renderPost(string $body, string $contentType = 'application/json'): string
{
	$script = __DIR__ . '/fixtures/postBody.php';
	$process = proc_open(
		[PHP_BINARY, '-q', '-d', 'cgi.force_redirect=0', $script],
		[['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
		$pipes,
		env_vars: [
			...getenv(),
			'SCRIPT_FILENAME' => $script,
			'REQUEST_METHOD' => 'POST',
			'CONTENT_TYPE' => $contentType,
			'CONTENT_LENGTH' => (string) strlen($body),
		],
	);
	fwrite($pipes[0], $body);
	fclose($pipes[0]);
	$output = (string) stream_get_contents($pipes[1]);
	$error = (string) stream_get_contents($pipes[2]);
	if (proc_close($process) !== 0) {
		throw new RuntimeException("The fixture failed: $error$output");
	}

	return $output;
}


test('JSON body is dumped with sensitive keys hidden', function () {
	$secret = bin2hex(random_bytes(8));
	$html = renderPost(json_encode(['user' => 'john', 'password' => $secret, 'auth' => ['pwd' => $secret]]));

	Assert::contains('<h3>POST (JSON)</h3>', $html);
	Assert::contains('john', $html);
	Assert::notContains($secret, $html);
});


test('value under a sensitive key of a JSON body is hidden also in the exception message', function () {
	$secret = bin2hex(random_bytes(8));
	$html = renderPost(json_encode(['password' => $secret]));

	Assert::contains('Login failed: *****', $html);
	Assert::notContains($secret, $html);
});


test('other body is shown only as its length', function () {
	$secret = bin2hex(random_bytes(8));
	$body = "user=john&password=$secret";
	$html = renderPost($body, 'text/plain');

	Assert::match('~<h3>POST</h3>\s*<p><i>' . strlen($body) . ' bytes</i></p>~', $html);
	Assert::notContains($secret, $html);
});


test('JSON body longer than 10 kB is not decoded', function () {
	$secret = bin2hex(random_bytes(8));
	$body = json_encode(['pwd' => $secret, 'data' => str_repeat('x', 10_000)]);
	$html = renderPost($body);

	Assert::match('~<h3>POST</h3>\s*<p><i>' . strlen($body) . ' bytes</i></p>~', $html);
	Assert::notContains($secret, $html);
});


test('empty POST body is rendered as empty', function () {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = [];
	$file = getTempDir() . '/' . bin2hex(random_bytes(4)) . '.html'; // renderToFile() does not overwrite a file
	(new Tracy\BlueScreen)->renderToFile(new Exception, $file);

	Assert::match('~<h3>\$_POST</h3>\s*<p><i>empty</i></p>~', file_get_contents($file));
});
