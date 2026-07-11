<?php declare(strict_types=1);

/**
 * Test: Tracy\BlueScreen::renderAsText()
 */

use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


function createException(string $message, int $code = 0, ?Throwable $prev = null): Throwable
{
	return new Exception($message, $code, $prev);
}


function throwWithLargeArguments(array $items, string $text): never
{
	throw new RuntimeException('Large arguments');
}


function throwWithSensitiveArguments(#[SensitiveParameter] string $password, string $token): never
{
	throw new RuntimeException('Sensitive arguments');
}


$blueScreen = new Tracy\BlueScreen;


test('no error code when zero', function () use ($blueScreen) {
	$output = $blueScreen->renderAgent(createException('Oops'));
	Assert::match("%A%# Exception: Oops\n\nin %A%", $output);
});


test('stack trace section with arguments', function () use ($blueScreen) {
	$fn = function (string $name, int $count) {
		throw new RuntimeException('Deep error');
	};
	try {
		$fn('hello', 42);
	} catch (RuntimeException $e) {
		$output = $blueScreen->renderAgent($e);
	}

	Assert::match("%A%## Stack Trace%A%#0 = 'hello'%A%#1 = 42%A%", $output);
});


test('stack trace argument dumps are limited', function () {
	$blueScreen = new Tracy\BlueScreen;
	$blueScreen->maxItems = 3;
	$blueScreen->maxLength = 10;
	try {
		throwWithLargeArguments(range(1, 10), str_repeat('x', 50));
	} catch (RuntimeException $e) {
		$output = $blueScreen->renderAgent($e);
	}

	Assert::contains('$items = array (10)', $output);
	Assert::contains('   2 => 3', $output);
	Assert::contains('   ...', $output);
	Assert::notContains('   3 => 4', $output);
	Assert::contains('$text = \'xxxxxxxxxx ... xxxxxxxxxx\'', $output);
});


test('sensitive stack trace arguments are hidden', function () {
	$blueScreen = new Tracy\BlueScreen;
	$blueScreen->keysToHide = ['token'];
	try {
		throwWithSensitiveArguments('secret-password', 'secret-token');
	} catch (RuntimeException $e) {
		$output = $blueScreen->renderAgent($e);
	}

	Assert::contains('throwWithSensitiveArguments($password = \*\*\*\*\* (string), $token = \*\*\*\*\* (string))', $output);
});


test('caused by section for chained exceptions', function () use ($blueScreen) {
	$prev = new InvalidArgumentException('Root cause', 7);
	$exception = new RuntimeException('Wrapper', 5, $prev);
	$output = $blueScreen->renderAgent($exception);

	Assert::match('%A%# RuntimeException: Wrapper #5%A%## Caused by: InvalidArgumentException: Root cause #7%A%', $output);
});


test('custom panel agent key is included in agent output', function () {
	$blueScreen = new Tracy\BlueScreen;
	$blueScreen->addPanel(fn(?Throwable $e) => $e
		? [
			'tab' => 'Database',
			'panel' => '<pre>SELECT 1</pre>',
			'agent' => "SELECT 1\nSELECT 2",
		]
		: null);
	$blueScreen->addPanel(fn(?Throwable $e) => $e
		? [
			'tab' => 'HTML only',
			'panel' => '<b>no text key</b>',
		]
		: null);

	$output = $blueScreen->renderAgent(new Exception('Oops'));
	Assert::match("%A%## Database\n\nSELECT 1\nSELECT 2%A%", $output);
	// dresscode:ignore literals.concatenatedLiterals -- the needle is split to avoid matching this line in the stack trace
	Assert::notContains('## HTML' . ' only', $output); // panel without 'agent' key gets no section
});


test('panel section follows the exception of the chain it belongs to', function () {
	$inner = createException('Inner');
	$blueScreen = new Tracy\BlueScreen;
	$blueScreen->addPanel(fn(?Throwable $e) => $e === $inner
		? [
			'tab' => 'Inner panel',
			'panel' => '<b>inner</b>',
			'agent' => 'details of ' . $e->getMessage(),
		]
		: null);

	$output = $blueScreen->renderAgent(createException('Outer', 0, $inner));
	Assert::match("%A%# Exception: Outer%A%## Caused by: Exception: Inner%A%## Inner panel\n\ndetails of Inner%A%", $output);
	Assert::same(1, preg_match_all('#^details of Inner$#m', $output));
});


test('throwing panel is reported in agent output', function () {
	$blueScreen = new Tracy\BlueScreen;
	$blueScreen->addPanel(function (?Throwable $e): array {
		throw new LogicException('broken panel');
	});

	$output = $blueScreen->renderAgent(new Exception('Oops'));
	Assert::match("%A%# Exception: Oops%A%## Error in panel %a%\n\nLogicException: broken panel\nin %a%:%d%%A%", $output);
});


test('environment section hidden when disabled', function () {
	$bs = new Tracy\BlueScreen;
	$bs->showEnvironment = false;
	$output = $bs->renderAgent(createException('no-env-test'));
	$foo = '##'; // so that it does not appear in the code
	$stripped = preg_replace('/```.*?```/s', '', $output);
	Assert::notContains("$foo Environment", $stripped);
});


test('sensitive regions are hidden in source', function () use ($blueScreen) {
	$file = getTempDir() . '/sensitive.php';
	$secret = bin2hex(random_bytes(8));
	file_put_contents($file, "<?php\n\$password = /*sensitive{*/'$secret'/*}*/;\nreturn new Exception('Connection failed');\n");
	$output = $blueScreen->renderAgent(require $file);
	Assert::notContains($secret, $output);
	Assert::contains('$password = *****;', $output);
});


test('source does not depend on line endings', function () use ($blueScreen) {
	foreach (["\n", "\r\n"] as $eol) {
		$file = getTempDir() . '/line-endings.php';
		file_put_contents($file, implode($eol, ['<?php', '', '', '', '', '$line = 6;', 'return new Exception;', '']));
		$output = $blueScreen->renderAgent(require $file);
		Assert::contains("     6 | \$line = 6;\n►    7 | return new Exception;\n", str_replace("\r\n", "\n", $output));
	}
});


test('ErrorException uses severity name', function () use ($blueScreen) {
	$output = $blueScreen->renderAgent(new ErrorException('Bad value', 0, E_WARNING));
	Assert::match('%A%# Warning: Bad value%A%', $output);
});


test('exception with custom properties', function () use ($blueScreen) {
	$e = new class ('DB error') extends RuntimeException {
		public string $query = 'SELECT * FROM users';
	};
	$output = $blueScreen->renderAgent($e);
	$foo = '##'; // so that it does not appear in the code
	Assert::match("%A%$foo Exception Properties%A%SELECT * FROM users%A%", $output);
});


test('no properties section for standard exception', function () use ($blueScreen) {
	$output = $blueScreen->renderAgent(createException('plain'));
	$foo = '##'; // so that it does not appear in the code
	Assert::notContains("$foo Exception Properties", $output);
});
