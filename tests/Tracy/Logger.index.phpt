<?php declare(strict_types=1);

/**
 * Test: Tracy\Logger exceptions.jsonl index & retention
 */

use Tester\Assert;
use Tracy\Logger;

require __DIR__ . '/../bootstrap.php';


test('exception is recorded in exceptions.jsonl', function () {
	$dir = getTempDir() . '/index';
	mkdir($dir);
	$logger = new Logger($dir);

	$logger->log(new RuntimeException('First error'), Logger::EXCEPTION);
	$logger->log(new LogicException('Second error'), Logger::ERROR);

	$lines = file($dir . '/exceptions.jsonl', FILE_IGNORE_NEW_LINES);
	Assert::count(2, $lines);

	$record = json_decode($lines[0], associative: true);
	Assert::same(Logger::EXCEPTION, $record['level']);
	Assert::contains('RuntimeException: First error', $record['message']);
	Assert::match('%h%', $record['hash']);
	Assert::match('exception--%a%--' . $record['hash'] . '.html', $record['file']);
	Assert::true(is_file($dir . '/' . $record['file']));

	$record = json_decode($lines[1], associative: true);
	Assert::same(Logger::ERROR, $record['level']);
	Assert::contains('LogicException: Second error', $record['message']);
});


