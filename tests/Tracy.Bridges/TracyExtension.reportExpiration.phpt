<?php declare(strict_types=1);

/**
 * Test: TracyExtension passes 'reportExpiration' to the logger.
 */

use Nette\DI;
use Tester\Assert;
use Tracy\Bridges\Nette\TracyExtension;

require __DIR__ . '/../bootstrap.php';


$compiler = new DI\Compiler;
$compiler->setClassName('Container1');
$compiler->addExtension('tracy', new TracyExtension);
$compiler->addConfig([
	'tracy' => [
		'reportExpiration' => '30 days',
	],
]);

eval($compiler->compile());

Tracy\Debugger::enable();

$container = new Container1;
$container->initialize();

$logger = Tracy\Debugger::getLogger();
assert($logger instanceof Tracy\Logger);
Assert::same('30 days', $logger->reportExpiration);
