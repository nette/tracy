<?php declare(strict_types=1);

/**
 * Test: Tracy\Logger logging exceptions in log message.
 */

use Tester\Assert;
use Tracy\Logger;

require __DIR__ . '/../bootstrap.php';

Tester\Helpers::purge(getTempDir());

test('', function () {
	$e = new Exception('First');
	$logger = new Logger(getTempDir());
	$logger->log($e, 'a');
	Assert::match('[%a%] Exception: First in %a%:%d% %A%', file_get_contents($logger->directory . '/a.log'));
});

test('', function () {
	$e = new Exception('First');
	$e = new InvalidArgumentException('Second', 0, $e);
	$e = new RuntimeException('Third', 0, $e);
	$logger = new Logger(getTempDir());
	$logger->log($e, 'b');
	Assert::match(
		'[%a%] RuntimeException: Third in %a%:%d% caused by InvalidArgumentException: Second in %a%:%d% caused by Exception: First in %a%:%d% %A%',
		file_get_contents($logger->directory . '/b.log'),
	);
});

test('', function () {
	$logger = new Logger(getTempDir());
	$logger->log(new ErrorException('Msg', 0, E_ERROR, __FILE__, __LINE__), 'c');
	Assert::match(
		'[%a%] Fatal Error: Msg in %a%Logger.log().phpt:%d%  @  %a%  @@  c-%a%.html',
		file_get_contents($logger->directory . '/c.log'),
	);
});

test('', function () {
	$logger = new Logger(getTempDir());
	$logger->log(new ErrorException('Msg', 0, E_WARNING, __FILE__, __LINE__), 'd');
	Assert::match(
		'[%a%] Warning: Msg in %a%Logger.log().phpt:%d%  @  %a%  @@  d-%a%.html',
		file_get_contents($logger->directory . '/d.log'),
	);
});

test('', function () {
	$logger = new Logger(getTempDir());
	$logger->log(new ErrorException('Msg', 0, E_COMPILE_ERROR, __FILE__, __LINE__), 'e');
	Assert::match(
		'[%a%] Compile Error: Msg in %a%Logger.log().phpt:%d%  @  %a%  @@  e-%a%.html',
		file_get_contents($logger->directory . '/e.log'),
	);
});

test('', function () {
	$logger = new Logger(getTempDir());
	$logger->log(new ErrorException('Msg', 0, E_NOTICE, __FILE__, __LINE__), 'f');
	Assert::match(
		'[%a%] Notice: Msg in %a%Logger.log().phpt:%d%  @  %a%  @@  f-%a%.html',
		file_get_contents($logger->directory . '/f.log'),
	);
});


test('markdown file is created alongside HTML', function () {
	$logger = new Logger(getTempDir());
	$file = $logger->log(new Exception('MD test'), Logger::EXCEPTION);
	Assert::type('string', $file);
	Assert::true(str_ends_with($file, '.html'));
	Assert::true(is_file($file));

	$mdFile = substr($file, 0, -5) . '.md';
	Assert::true(is_file($mdFile));
	Assert::match('%A%# Exception: MD test%A%', file_get_contents($mdFile));
});


test('level with subdirectory', function () {
	$logger = new Logger(getTempDir());
	$logger->log('message', '2021-12/mails');
	Assert::match('[%a%] message  @  %A%', file_get_contents($logger->directory . '/2021-12/mails.log'));

	$e = new Exception('Subdirectory');
	$file = $logger->log($e, '2021-12/errors');
	Assert::match('2021-12-errors--%a%.html', basename($file));
	Assert::true(is_file($logger->directory . '/' . basename($file)));
	Assert::same($file, $logger->getExceptionFile($e, '2021-12/errors'));
});


test('empty level falls back to info', function () {
	$logger = new Logger(getTempDir());
	$logger->log('empty level', '');
	Assert::match('%A%empty level%A%', file_get_contents($logger->directory . '/info.log'));
});


test('level must not leave the logging directory', function () {
	$dir = getTempDir() . '/escape';
	mkdir($dir . '/inner', recursive: true);
	$logger = new Logger($dir . '/inner');
	$levels = ['..', '../outside', 'a/../../outside', 'a\..\outside', '..\outside', '/abs', '\abs', '\\\server\share', 'C:/abs', 'c:rel'];
	foreach ($levels as $level) {
		Assert::exception(
			fn() => $logger->log(new Exception('Escape'), $level),
			InvalidArgumentException::class,
			"Log level '%a%' must be a relative path inside the logging directory.",
		);
	}

	Assert::same(['inner'], array_values(array_diff(scandir($dir), ['.', '..'])));
	Assert::same([], array_values(array_diff(scandir($dir . '/inner'), ['.', '..'])));

	$logger->log('dots', 'a..b/..c/d..');
	Assert::true(is_file($dir . '/inner/a..b/..c/d...log'));
});


test('logged-from location appears in HTML footer', function () {
	$logger = new Logger(getTempDir());
	$line = __LINE__ + 1;
	$file = $logger->log(new Exception('Location test'), Logger::EXCEPTION);
	Assert::match('%A%Logged from %a%Logger.log().phpt:' . $line . '%A%', file_get_contents($file));
});


test('logged-from location appears at start of MD', function () {
	$logger = new Logger(getTempDir());
	$line = __LINE__ + 1;
	$file = $logger->log(new Exception('MD location test'), Logger::EXCEPTION);
	$md = file_get_contents(substr($file, 0, -5) . '.md');
	Assert::match('This is an error page%A%Logged from: %a%Logger.log().phpt:' . $line . '%A%', $md);
});
