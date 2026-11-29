<?php declare(strict_types=1);

/**
 * Test: Tracy\Debugger::dump() and barDump() hide the same keys as BlueScreen by default
 */

use Tester\Assert;
use Tracy\{Debugger, Redactor};

require __DIR__ . '/../bootstrap.php';


test('default keysToHide are shared with BlueScreen', function () {
	Assert::same(Redactor::DefaultKeys, Debugger::$keysToHide);
	Assert::same(Redactor::DefaultKeys, array_intersect((new Tracy\BlueScreen)->keysToHide, Redactor::DefaultKeys));
});


test('dump() hides sensitive keys by default', function () {
	Debugger::$productionMode = false;
	$secret = bin2hex(random_bytes(8));
	$output = Debugger::dump(['user' => 'john', 'password' => $secret, 'DB_PASSWORD' => $secret, 'apiKey' => $secret], return: true);
	Assert::contains('john', $output);
	Assert::notContains($secret, $output);
});


test('barDump() hides sensitive keys by default', function () {
	Debugger::$productionMode = false;
	$secret = bin2hex(random_bytes(8));
	Debugger::barDump(['user' => 'john', 'password' => $secret, 'X-Api-Key' => $secret]);
	$data = Debugger::getBar()->getPanel('Tracy:dumps')->data;
	Assert::contains('john', $data[0]['dump']);
	Assert::notContains($secret, $data[0]['dump']);
});
