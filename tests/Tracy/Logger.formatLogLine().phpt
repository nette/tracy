<?php declare(strict_types=1);

/**
 * Test: Tracy\Logger::formatLogLine()
 * @phpIni pcre.jit=0
 */

use Tester\Assert;
use Tracy\Logger;

require __DIR__ . '/../bootstrap.php';


test('line breaks with surrounding whitespace are replaced with a space', function () {
	Assert::match('[%a%] a b  @  %a%', Logger::formatLogLine("a\nb"));
	Assert::match('[%a%] a b  @  %a%', Logger::formatLogLine("a \t\r\n \n\r\n  b"));
	Assert::contains("] a  \r b c  @  ", Logger::formatLogLine("\n a  \r b\n\nc \n"));
});


test('time is linear to the length of message, even without JIT', function () {
	$start = hrtime(true);
	$spaces = str_repeat(' ', 60_000);
	Assert::contains("] a{$spaces}b c  @  ", Logger::formatLogLine("a{$spaces}b\nc"));
	Assert::true((hrtime(true) - $start) / 1e9 < 1);
});
