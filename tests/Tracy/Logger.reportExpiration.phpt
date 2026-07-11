<?php declare(strict_types=1);

/**
 * Test: Tracy\Logger deletes expired exception reports
 */

use Tester\Assert;
use Tracy\Logger;

require __DIR__ . '/../bootstrap.php';


test('expired exception reports are deleted', function () {
	$dir = getTempDir() . '/expired';
	mkdir($dir);
	$logger = new Logger($dir);
	$logger->reportExpiration = '30 days';

	$old = $dir . '/exception--2020-01-01--12-00--abcdef1234.html';
	file_put_contents($old, 'old');
	touch($old, strtotime('-90 days'));
	file_put_contents(substr($old, 0, -5) . '.md', 'old');
	touch(substr($old, 0, -5) . '.md', strtotime('-90 days'));

	$logger->log(new RuntimeException('Fresh error'), Logger::EXCEPTION);

	Assert::false(is_file($old));
	Assert::false(is_file(substr($old, 0, -5) . '.md'));
	Assert::count(1, glob($dir . '/exception--*.html')); // the fresh report is kept
});


test('only exception reports are deleted', function () {
	$dir = getTempDir() . '/foreign';
	mkdir($dir);
	$logger = new Logger($dir);
	$logger->reportExpiration = '30 days';

	$files = [
		$dir . '/export--orders--backup.html',
		$dir . '/notes--2020-01-01--12-00--abcdef1234.txt',
		$dir . '/2021-12-errors--2020-01-01--12-00--abcdef1234.md',
	];
	foreach ($files as $file) {
		file_put_contents($file, 'old');
		touch($file, strtotime('-90 days'));
	}

	$logger->log(new RuntimeException('Error'), Logger::EXCEPTION);

	Assert::true(is_file($files[0]));
	Assert::true(is_file($files[1]));
	Assert::false(is_file($files[2]));
});


test('expiration counts from the last occurrence of the exception', function () {
	$dir = getTempDir() . '/recurring';
	mkdir($dir);
	$logger = new Logger($dir);
	$logger->reportExpiration = '30 days';

	$e = new RuntimeException('Recurring error');
	$report = $logger->log($e, Logger::EXCEPTION);
	$md = substr($report, 0, -5) . '.md';
	touch($report, strtotime('-60 days'));
	touch($md, strtotime('-60 days'));
	unlink($dir . '/.tracy-purge'); // let the next log() delete

	Assert::same($report, $logger->log($e, Logger::EXCEPTION));
	Assert::true(is_file($report));
	Assert::true(is_file($md));
	Assert::true(filemtime($report) > strtotime('-1 day'));
});


test('reports are deleted at most once a day', function () {
	$dir = getTempDir() . '/marker';
	mkdir($dir);
	$logger = new Logger($dir);
	$logger->reportExpiration = '30 days';

	file_put_contents($dir . '/.tracy-purge', ''); // fresh marker

	$old = $dir . '/exception--2020-01-01--12-00--abcdef1234.html';
	file_put_contents($old, 'old');
	touch($old, strtotime('-90 days'));

	$logger->log(new RuntimeException('Another error'), Logger::EXCEPTION);
	Assert::true(is_file($old)); // skipped, marker is fresh
});


test('invalid expiration is reported', function () {
	$dir = getTempDir() . '/invalid';
	mkdir($dir);
	$logger = new Logger($dir);
	$logger->reportExpiration = 'nonsense';

	Assert::exception(
		fn() => $logger->log(new RuntimeException('Boom'), Logger::EXCEPTION),
		InvalidArgumentException::class,
		"Invalid time interval 'nonsense'.",
	);

	$logger->reportExpiration = '-1 day';
	Assert::exception(
		fn() => $logger->log(new RuntimeException('Boom'), Logger::EXCEPTION),
		InvalidArgumentException::class,
		"Invalid time interval '-1 day'.",
	);

	$logger->reportExpiration = '0';
	Assert::exception(
		fn() => $logger->log(new RuntimeException('Boom'), Logger::EXCEPTION),
		InvalidArgumentException::class,
		"Report expiration must be a positive time interval, '0' given.",
	);
});


test('invalid expiration is reported after logging and before deleting', function () {
	$dir = getTempDir() . '/invalid-order';
	mkdir($dir);
	$logger = new Logger($dir);
	$logger->reportExpiration = '-30 days';
	$logger->email = 'admin@example.com';
	$sent = 0;
	$logger->mailer = function () use (&$sent) {
		$sent++;
	};

	$old = $dir . '/exception--2020-01-01--12-00--abcdef1234.html';
	file_put_contents($old, 'old');
	touch($old, strtotime('-90 days'));

	Assert::exception(
		fn() => $logger->log(new RuntimeException('Boom'), Logger::EXCEPTION),
		InvalidArgumentException::class,
	);
	Assert::match('%A%RuntimeException: Boom%A%', file_get_contents($dir . '/exception.log'));
	Assert::count(2, glob($dir . '/exception--*.html')); // the fresh report is written, the old one kept
	Assert::same(1, $sent);
	Assert::false(is_file($dir . '/.tracy-purge'));
});
