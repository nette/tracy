<?php declare(strict_types=1);

/**
 * Test: Tracy\BlueScreen panel is called once per exception in the chain and once with null.
 */

use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


function createBlueScreen(array &$calls): Tracy\BlueScreen
{
	$blueScreen = new Tracy\BlueScreen;
	$blueScreen->addPanel(function (?Throwable $e) use (&$calls): array {
		$calls[] = $e?->getMessage();
		return ['tab' => 'Tab', 'panel' => 'panel', 'agent' => 'agent'];
	});
	return $blueScreen;
}


$exception = new RuntimeException('outer', 0, new LogicException('inner'));


test('on-screen render', function () use ($exception) {
	$calls = [];
	ob_start();
	createBlueScreen($calls)->render($exception);
	$output = ob_get_clean();

	Assert::same(['outer', 'inner', null], $calls);
	Assert::contains('class="tracy-markdown-source"', $output);
});


test('render to file', function () use ($exception) {
	$calls = [];
	$file = getTempDir() . '/panels.html';
	createBlueScreen($calls)->renderToFile($exception, $file);

	Assert::same(['outer', 'inner', null], $calls);
	Assert::true(is_file(substr($file, 0, -5) . '.md'));
});
