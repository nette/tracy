<?php declare(strict_types=1);

use Tester\Assert;
use Tracy\Dumper;

require __DIR__ . '/../bootstrap.php';


$obj = (object) [
	'a' => 456,
	'password' => 'secret1',
	'PASSWORD' => 'secret2',
	'Pin' => 'secret3',
	'inner' => [
		'a' => 123,
		'password' => 'secret4',
		'PASSWORD' => 'secret5',
		'Pin' => 'secret6',
	],
];


Assert::match(
	<<<'XX'
		stdClass #%d%
		   a: ***** (int)
		   password: ***** (string)
		   PASSWORD: ***** (string)
		   Pin: ***** (string)
		   inner: array (4)
		   |  'a' => 123
		   |  'password' => ***** (string)
		   |  'PASSWORD' => ***** (string)
		   |  'Pin' => ***** (string)
		XX,
	Dumper::toText($obj, [Dumper::KEYS_TO_HIDE => ['password', 'PIN', 'stdClass::$a']]),
);


$snapshot = [];
Assert::match(
	'<pre class="tracy-dump tracy-light" data-tracy-dump=\'{"ref":%d%}\'></pre>',
	Dumper::toHtml($obj, [Dumper::KEYS_TO_HIDE => ['password', 'pin'], Dumper::SNAPSHOT => &$snapshot]),
);

Assert::equal([
	[
		'object' => 'stdClass',
		'items' => [
			['a', 456, 3],
			['password', ['text' => '***** (string)'], 3],
			['PASSWORD', ['text' => '***** (string)'], 3],
			['Pin', ['text' => '***** (string)'], 3],
			[
				'inner',
				[
					['a', 123],
					['password', ['text' => '***** (string)']],
					['PASSWORD', ['text' => '***** (string)']],
					['Pin', ['text' => '***** (string)']],
				],
				3,
			],
		],
	],
], array_values(json_decode(explode("'", Dumper::formatSnapshotAttribute($snapshot))[1], associative: true)));


test('keys are matched by words', function () {
	Assert::match(
		<<<'XX'
			array (6)
			   'DB_PASSWORD' => ***** (string)
			   'userPassword' => ***** (string)
			   'X-Api-Key' => ***** (string)
			   'shipping' => 'a'
			   'account' => 'b'
			   'passenger' => 'c'
			XX,
		Dumper::toText(
			['DB_PASSWORD' => 'x', 'userPassword' => 'y', 'X-Api-Key' => 'z', 'shipping' => 'a', 'account' => 'b', 'passenger' => 'c'],
			[Dumper::KEYS_TO_HIDE => ['password', 'api key', 'pin', 'cc', 'pass']],
		),
	);
});


test('closure variables are hidden by name', function () {
	$user = 'john';
	$password = 'secret';
	Assert::match(
		<<<'XX'
			Closure() #%d%
			   use: $user, $password
			   |  $user: 'john'
			   |  $password: ***** (string)
			XX,
		Dumper::toText(function () use ($user, $password) {}, [Dumper::KEYS_TO_HIDE => ['password', 'use']]),
	);
});


test('Uri components are hidden by name, the password also in the address', function () {
	if (!class_exists(Uri\Rfc3986\Uri::class)) {
		Tester\Environment::skip('Requires PHP 8.5 uri extension');
	}

	Assert::match(
		<<<'XX'
			Uri\Rfc3986\Uri #%d%
			   uri: 'https://john:*****@example.com/p'
			   scheme: 'https'
			   username: 'john'
			   password: ***** (string)
			   host: 'example.com'
			   path: '/p'
			XX,
		Dumper::toText(Uri\Rfc3986\Uri::parse('https://john:secret@example.com/p'), [Dumper::KEYS_TO_HIDE => ['password', 'uri']]),
	);

	Assert::match(
		<<<'XX'
			Uri\WhatWg\Url #%d%
			   uri: 'https://john:*****@example.com/p'
			   scheme: 'https'
			   username: 'john'
			   password: ***** (string)
			   host: 'example.com'
			   path: '/p'
			XX,
		Dumper::toText(Uri\WhatWg\Url::parse('https://john:secret@example.com/p'), [Dumper::KEYS_TO_HIDE => ['password', 'uri']]),
	);
});
