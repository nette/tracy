<?php declare(strict_types=1);

/**
 * Test: Tracy\Bridges\Nette\Bridge::renderNeonError()
 * @phpIni zend.exception_ignore_args=0
 */

use Nette\Neon\Neon;
use Tester\Assert;
use Tracy\Bridges\Nette\Bridge;

require __DIR__ . '/../bootstrap.php';


test('error in a string shows the highlighted source', function () {
	$e = Assert::exception(fn() => Neon::decode("a: 1\nb: c: d: e"), Nette\Neon\Exception::class, '%a% line 2 %a%');
	$res = Bridge::renderNeonError($e);
	Assert::same('NEON', $res['tab']);
	Assert::notContains('File:', $res['panel']);
	Assert::contains("<span class='tracy-line-highlight'>2:    b:", $res['panel']);
});


test('error in a file shows the file and its source', function () {
	$file = getTempDir() . '/invalid.neon';
	file_put_contents($file, "a: 1\nb: c: d: e");
	$e = Assert::exception(fn() => Neon::decodeFile($file), Nette\Neon\Exception::class, '%a% line 2 %a%');
	$res = Bridge::renderNeonError($e);
	Assert::same('NEON', $res['tab']);
	Assert::match('<p><b>File:</b> %A%invalid.neon%A%', $res['panel']);
	Assert::contains("<span class='tracy-line-highlight'>2:    b:", $res['panel']);
});


test('other exceptions are ignored', function () {
	Assert::null(Bridge::renderNeonError(new Exception('on line 2')));
	Assert::null(Bridge::renderNeonError(null));
});
