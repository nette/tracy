<?php declare(strict_types=1);

/**
 * Test: Tracy\Bar::renderAgent()
 */

use Tester\Assert;
use Tracy\Debugger;

require __DIR__ . '/../bootstrap.php';


test('info line with time and memory', function () {
	Debugger::$productionMode = false;
	Debugger::$time = microtime(true) - 0.05; // simulate 50 ms
	$bar = Debugger::getBar();
	Assert::match(
		"Tracy Bar | %a% ms | %a% MB\n\n## System Info\n%A%",
		$bar->renderAgent(),
	);
});


test('warnings rendering', function () {
	$bar = new Tracy\Bar;
	$panel = new Tracy\DefaultBarPanel('warnings');
	$panel->data = [
		'/app/foo.php|10|Notice: Undefined variable $x' => 3,
		'/app/bar.php|25|Deprecated: implode()' => 1,
	];
	$bar->addPanel($panel, 'Tracy:warnings');

	Assert::match(
		"Tracy Bar | %a% ms | %a% MB\n\n## Warnings\n\n- Notice: Undefined variable \$x in /app/foo.php:10 (\u{00d7}3)\n- Deprecated: implode() in /app/bar.php:25\n\n",
		$bar->renderAgent(),
	);
});


test('no warnings section when empty', function () {
	$bar = new Tracy\Bar;
	$panel = new Tracy\DefaultBarPanel('warnings');
	$bar->addPanel($panel, 'Tracy:warnings');

	Assert::match(
		"Tracy Bar | %a% ms | %a% MB\n",
		$bar->renderAgent(),
	);
});


test('dumps rendering', function () {
	$bar = new Tracy\Bar;
	$panel = new Tracy\DefaultBarPanel('dumps');
	$panel->data = [
		['title' => 'My Variable', 'dump' => '<pre>irrelevant html</pre>', 'text' => "array (2)\n   0 => 1\n   1 => 2\n"],
		['title' => null, 'dump' => '<pre>html</pre>', 'text' => "'hello'\n"],
	];
	$bar->addPanel($panel, 'Tracy:dumps');

	Assert::match(
		"Tracy Bar | %a% ms | %a% MB\n\n## Dumps\n\n### My Variable\n\narray (2)\n   0 => 1\n   1 => 2\n\n'hello'\n\n\n",
		$bar->renderAgent(),
	);
});


test('dumps text respects depth limit', function () {
	$_COOKIE['tracy-webdriver'] = '1';

	Debugger::$productionMode = false;
	Debugger::$maxDepth = 15;
	$deep = ['a' => ['b' => ['c' => ['d' => 'deep']]]];
	Debugger::barDump($deep, 'Deep');

	// get the panel from Debugger's bar, which has the real data
	$realPanel = Debugger::getBar()->getPanel('Tracy:dumps');
	$last = end($realPanel->data);

	Assert::contains("'c'", $last['text']);
	Assert::contains('...', $last['text']);
	Assert::notContains("'deep'", $last['text']);

	unset($_COOKIE['tracy-webdriver']);
});


test('no dumps section when empty', function () {
	$bar = new Tracy\Bar;
	$panel = new Tracy\DefaultBarPanel('dumps');
	$panel->data = [];
	$bar->addPanel($panel, 'Tracy:dumps');

	Assert::match(
		"Tracy Bar | %a% ms | %a% MB\n",
		$bar->renderAgent(),
	);
});


class AgentAwarePanel implements Tracy\IBarPanel
{
	public function getTab(): string
	{
		return 'tab';
	}


	public function getPanel(): string
	{
		return 'panel';
	}


	public function getAgentInfo(): ?string
	{
		return "## Queries\n\n- SELECT 1";
	}
}

class BrokenAgentPanel implements Tracy\IBarPanel
{
	public function getTab(): string
	{
		return 'tab';
	}


	public function getPanel(): string
	{
		return 'panel';
	}


	public function getAgentInfo(): ?string
	{
		ob_start();
		throw new RuntimeException('boom');
	}
}


test('custom panel contributes, a broken panel does not kill the render', function () {
	$bar = new Tracy\Bar;
	$bar->addPanel(new BrokenAgentPanel, 'broken');
	$bar->addPanel(new AgentAwarePanel, 'agent');
	$obLevel = ob_get_level();

	Assert::match(
		"Tracy Bar | %a% ms | %a% MB\n\nError in panel broken: boom\n\n## Queries\n\n- SELECT 1\n",
		$bar->renderAgent(),
	);
	Assert::same($obLevel, ob_get_level());
});


test('info panel provides system info for agents', function () {
	$bar = new Tracy\Bar;
	$panel = new Tracy\DefaultBarPanel('info');
	$panel->time = 0.05;
	$bar->addPanel($panel, 'Tracy:info');

	Assert::match(
		"Tracy Bar | %a% ms | %a% MB\n\n## System Info\n\n- Execution time: %a%\n%A%- PHP: %a%\n%A%",
		$bar->renderAgent(),
	);
});
