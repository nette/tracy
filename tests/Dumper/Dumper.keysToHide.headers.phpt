<?php declare(strict_types=1);

/**
 * Test: Tracy\Dumper hides an HTTP header under both of its names
 */

use Tester\Assert;
use Tracy\Dumper;

require __DIR__ . '/../bootstrap.php';


test('any notation of the name hides both the header and the item of $_SERVER', function () {
	foreach (['X-Api-Key', 'HTTP_X_API_KEY', 'x_api_key'] as $key) {
		Assert::match(
			<<<'XX'
				array (5)
				   'X-Api-Key' => ***** (string)
				   'x-api-key' => ***** (string)
				   'HTTP_X_API_KEY' => ***** (string)
				   'X-Api' => 'visible'
				   'HTTP_X_API' => 'visible'
				XX,
			Dumper::toText([
				'X-Api-Key' => 'secret',
				'x-api-key' => 'secret',
				'HTTP_X_API_KEY' => 'secret',
				'X-Api' => 'visible',
				'HTTP_X_API' => 'visible',
			], [Dumper::KEYS_TO_HIDE => [$key]]),
		);
	}
});


test('key limited to a class', function () {
	$obj = new class {
		public string $apiToken = 'secret';
	};
	Assert::contains('*****', Dumper::toText($obj, [Dumper::KEYS_TO_HIDE => [$obj::class . '::$apiToken']]));
	Assert::notContains('*****', Dumper::toText($obj, [Dumper::KEYS_TO_HIDE => ['stdClass::$apiToken']]));
});


test('numeric key', function () {
	Assert::contains('*****', Dumper::toText([123 => 'secret'], [Dumper::KEYS_TO_HIDE => [123]]));
});
