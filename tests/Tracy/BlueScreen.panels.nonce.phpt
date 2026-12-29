<?php declare(strict_types=1);

/**
 * Test: Tracy\BlueScreen leaves the CSP nonce in panels to their author
 */

use Tester\Assert;
use Tracy\{BlueScreen, Helpers};

require __DIR__ . '/../bootstrap.php';

if (PHP_SAPI === 'cli') {
	Tester\Environment::skip('Requires CGI mode');
}

ob_start();
header("Content-Security-Policy: script-src 'nonce-abc123'");


test('script injected through unescaped data does not get the nonce', function () {
	$blueScreen = new BlueScreen;
	$blueScreen->addPanel(fn(): array => [
		'tab' => 'Test',
		'panel' => '<script' . Helpers::getNonce(attr: true) . '>author()</script><script>injected()</script>',
	]);
	$html = Helpers::capture(fn() => $blueScreen->render(new Exception));

	Assert::contains('<script nonce="abc123">author()</script>', $html);
	Assert::contains('<script>injected()</script>', $html);
});
