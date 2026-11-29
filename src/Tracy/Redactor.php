<?php declare(strict_types=1);

/**
 * This file is part of the Tracy (https://tracy.nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Tracy;


/**
 * Decides which data is sensitive and hides it.
 * @internal
 */
final class Redactor
{
	public const HiddenValue = '*****';

	public const DefaultKeys = [
		'password', 'passwd', 'pass', 'pwd', 'pw', 'secret', 'token', 'api key', 'apikey', 'private key', 'access key',
		'authorization', 'credential', 'credentials', 'dsn', 'creditcard', 'credit card', 'cc', 'pin', 'PHP_AUTH_DIGEST',
	];

	/** @var array<string, true>  whole keys and Class::$property entries, lowercase */
	private array $keys = [];

	/** finds words of any entry among the words of a key */
	private ?string $pattern;

	/** @var array<string, bool> */
	private array $matches = [];

	/** @var ?(\Closure(string, mixed, ?string): bool) */
	private ?\Closure $scrubber;


	/**
	 * @param  array<string|int>  $keysToHide
	 * @param  ?(callable(string $key, mixed $value, ?string $class): bool)  $scrubber
	 */
	public function __construct(array $keysToHide = [], ?callable $scrubber = null)
	{
		$words = [];
		foreach ($keysToHide as $key) {
			$key = (string) $key;
			$this->keys[strtolower($key)] = true;
			if (str_starts_with($key, 'HTTP_')) { // name of a header in $_SERVER
				$this->keys[strtolower(strtr(substr($key, 5), '_', '-'))] = true;
			}

			if (!str_contains($key, '::$') && ($entry = trim(self::splitWords($key))) !== '') {
				$words[$entry] = true;
			}
		}

		$this->pattern = $words ? '# (?:' . implode('|', array_keys($words)) . ') #' : null;
		$this->scrubber = $scrubber ? $scrubber(...) : null;
	}


	public function isSensitive(string $key, mixed $value = null, ?string $class = null): bool
	{
		return $value instanceof \SensitiveParameterValue
			|| ($this->scrubber !== null && ($this->scrubber)($key, $value, $class))
			|| ($this->matches[$key] ??= $this->matchKey($key))
			|| ($class !== null && isset($this->keys[strtolower($class . '::$' . $key)]));
	}


	/**
	 * Matches the whole key, or an entry whose words occur among the key's words as a consecutive run.
	 */
	private function matchKey(string $key): bool
	{
		return isset($this->keys[strtolower($key)])
			|| ($this->pattern !== null && preg_match($this->pattern, self::splitWords($key)));
	}


	/**
	 * Splits camelCase, snake_case, kebab-case etc. into lowercase words, digits apart, as ' word word '.
	 */
	private static function splitWords(string $s): string
	{
		preg_match_all('#[A-Z]+(?![a-z])|[A-Z]?[a-z]+|[0-9]+#', $s, $m);
		return ' ' . strtolower(implode(' ', $m[0])) . ' ';
	}


	/**
	 * Hides values of query parameters whose name or any [segment] of it is sensitive, in URL or query string.
	 */
	public function hideQuery(string $url): string
	{
		return preg_replace_callback('#(?<=^|[?&])([^&=?/]+)=([^&]*)#', function (array $m): string {
			$name = urldecode($m[1]);
			$value = urldecode($m[2]);
			foreach (array_unique([$name, ...preg_split('#[[\]]+#', $name, flags: PREG_SPLIT_NO_EMPTY)]) as $key) {
				if ($this->isSensitive($key, $value)) {
					return $m[1] . '=' . self::HiddenValue;
				}
			}

			return $m[0];
		}, $url);
	}
}
