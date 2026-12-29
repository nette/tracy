<?php declare(strict_types=1);

/**
 * Test: Tracy works when loaded by tracy.php without Composer
 */

use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


$src = dirname(__DIR__, 2) . '/src';
$autoloaders = spl_autoload_functions();
array_map(spl_autoload_unregister(...), $autoloaders);
require "$src/tracy.php";
$file = (new Tracy\Logger(getTempDir()))->log(new Exception('Logged without enable()'));
array_map(spl_autoload_register(...), $autoloaders);

Assert::contains('Logged without enable()', file_get_contents($file));

$loader = file_get_contents("$src/tracy.php");
foreach (glob("$src/Tracy/*/*.php") as $file) {
	Assert::contains("'" . substr($file, strlen($src)) . "'", $loader);
}
