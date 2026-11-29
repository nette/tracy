<?php declare(strict_types=1);

/**
 * Test: Tracy\BlueScreen in production mode hides also the session cookie, cookie headers and environment variables
 */

use Tester\{Assert, Environment};
use Tracy\Debugger;

// before the bootstrap starts the output
session_start(['save_path' => sys_get_temp_dir(), 'use_cookies' => false, 'cache_limiter' => '']);
$remember = bin2hex(random_bytes(8));
header("Set-Cookie: remember=$remember");

require __DIR__ . '/../bootstrap.php';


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


test('environment variables are hidden under their names, request variables stay even when getenv() returns them', function () {
	$host = bin2hex(random_bytes(8));
	$password = bin2hex(random_bytes(8));
	$_SERVER['APP_DATABASE_HOST'] = $host;
	$_SERVER['APP_DATABASE_PASSWORD'] = $password;
	foreach ([
		'REQUEST_URI' => '/visible/page',
		'SERVER_NAME' => 'visible.example.com',
		'HTTP_HOST' => 'visible-host.example.com',
	] as $name => $value) {
		$_SERVER[$name] = $value;
		putenv("$name=$value"); // CGI passes the request as environment variables
	}

	$e = new RuntimeException("Cannot connect to $host as $password");
	[$html, $md] = render($e, 'env-production', productionMode: true);
	Assert::match('~<th>APP_DATABASE_HOST</th>\s*<td><pre [^>]*\{"text":"\*{5} \(string\)"\}~', $html);
	Assert::contains("Cannot connect to $host as *****", $html);
	Assert::notContains($password, $html);
	Assert::match("~^# RuntimeException: Cannot connect to $host as (\\\\\\*){5}\r?$~m", $md);
	Assert::notContains($password, $md);
	foreach (['/visible/page', 'visible.example.com', 'visible-host.example.com'] as $value) {
		Assert::contains("'</span>$value<span>", $html);
	}

	[$html] = render($e, 'env-development', productionMode: false);
	Assert::match("~<th>APP_DATABASE_HOST</th>\\s*<td><pre[^>]*>\\s*<span[^>]*><span>'</span>$host<~", $html);

	unset(
		$_SERVER['APP_DATABASE_HOST'],
		$_SERVER['APP_DATABASE_PASSWORD'],
		$_SERVER['REQUEST_URI'],
		$_SERVER['SERVER_NAME'],
		$_SERVER['HTTP_HOST'],
	);
	putenv('REQUEST_URI');
	putenv('SERVER_NAME');
	putenv('HTTP_HOST');
});


test('session id is hidden wherever it appears', function () {
	$sid = bin2hex(random_bytes(8));
	$_COOKIE = [session_name() => $sid];

	$e = new RuntimeException("Session $sid has expired");
	[$html, $md] = render($e, 'session-production', productionMode: true);
	Assert::notContains($sid, $html);
	Assert::notContains($sid, $md);

	[, $md] = render($e, 'session-development', productionMode: false);
	Assert::contains($sid, $md);
	$_COOKIE = [];
});


test('id of the active session is hidden wherever it appears', function () {
	$e = new RuntimeException('Session ' . session_id() . ' is locked');
	try {
		[$html, $md] = render($e, 'session-id-production', productionMode: true);
		Assert::notContains(session_id(), $html);
		Assert::notContains(session_id(), $md);

		[, $md] = render($e, 'session-id-development', productionMode: false);
		Assert::contains(session_id(), $md);
	} finally {
		session_destroy();
	}
});


if (PHP_SAPI === 'cli') {
	Environment::skip('HTTP section is not rendered in CLI');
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
