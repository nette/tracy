<?php declare(strict_types=1);

/**
 * Test: Tracy\Debugger error page in production mode carries the CSP nonce.
 * @httpCode   500
 * @exitCode   255
 * @outputMatch %A%<style nonce="abc123">%A%<script nonce="abc123">%A%
 */

use Tracy\Debugger;

header("Content-Security-Policy: script-src 'nonce-abc123'; style-src 'nonce-abc123'");

require __DIR__ . '/../bootstrap.php';

if (PHP_SAPI === 'cli') {
	Tester\Environment::skip('Error page is not rendered in CLI mode');
}


Debugger::$productionMode = true;
setHtmlMode();

Debugger::enable();

throw new Exception('The my exception', 123);
