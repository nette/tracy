<?php declare(strict_types=1);

/**
 * This file is part of the Tracy (https://tracy.nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Tracy;

use function is_string;
use const DIRECTORY_SEPARATOR, FILE_APPEND, LOCK_EX;


/**
 * Logs messages and exceptions to files and sends email notifications on critical errors.
 */
class Logger implements ILogger
{
	/** @var ?string name of the directory where errors should be logged */
	public $directory;

	/** @var string|string[]|null email or emails to which send error notifications */
	public $email;

	/** @var ?string sender of email notifications */
	public $fromEmail;

	/** @var string|int  interval for sending email is 2 days */
	public $emailSnooze = '2 days';

	/** @var ?callable(mixed $message, string $email): void  handler for sending emails, null disables sending */
	public $mailer;

	/** @var ?BlueScreen */
	private $blueScreen;


	/**
	 * @param  string|string[]|null  $email
	 */
	public function __construct(?string $directory, string|array|null $email = null, ?BlueScreen $blueScreen = null)
	{
		$this->directory = $directory;
		$this->email = $email;
		$this->blueScreen = $blueScreen;
		$this->mailer = $this->defaultMailer(...);
	}


	/**
	 * Logs message or exception to file and sends email notification.
	 * For levels ERROR, EXCEPTION and CRITICAL it sends email.
	 * @return ?string  logged error filename
	 */
	public function log(mixed $message, string $level = self::INFO)
	{
		if (!$this->directory) {
			throw new \LogicException('Logging directory is not specified.');
		} elseif (!is_dir($this->directory)) {
			throw new \RuntimeException("Logging directory '$this->directory' is not found or is not directory.");
		}

		$exceptionFile = $message instanceof \Throwable
			? $this->getExceptionFile($message, $level)
			: null;
		$line = static::formatLogLine($message, $exceptionFile);
		$file = $this->directory . '/' . strtolower($level ?: self::INFO) . '.log';

		if (!@file_put_contents($file, $line . PHP_EOL, FILE_APPEND | LOCK_EX)) { // @ is escalated to exception
			throw new \RuntimeException("Unable to write to log file '$file'. Is directory writable?");
		}

		if ($exceptionFile) {
			$this->logException($message, $exceptionFile);
		}

		if (in_array($level, [self::ERROR, self::EXCEPTION, self::CRITICAL], true)) {
			$this->sendEmail($message);
		}

		return $exceptionFile;
	}


	/**
	 * @param  mixed  $message
	 */
	public static function formatMessage($message): string
	{
		if ($message instanceof \Throwable) {
			$tmp = [];
			foreach (Helpers::getExceptionChain($message) as $exception) {
				$tmp[] = ($exception instanceof \ErrorException
					? Helpers::errorTypeToString($exception->getSeverity()) . ': ' . $exception->getMessage()
					: get_debug_type($exception)
						. ': '
						. $exception->getMessage()
						. ($exception->getCode() ? ' #' . $exception->getCode() : '')
				) . ' in ' . $exception->getFile() . ':' . $exception->getLine();
			}

			$message = implode("\ncaused by ", $tmp);

		} elseif (!is_string($message)) {
			$blueScreen = Debugger::getBlueScreen();
			$message = Dumper::toText($message, [
				Dumper::SCRUBBER => $blueScreen->scrubber,
				Dumper::KEYS_TO_HIDE => $blueScreen->keysToHide,
			]);
		}

		return trim($message);
	}


	/**
	 * @param  mixed  $message
	 */
	public static function formatLogLine($message, ?string $exceptionFile = null): string
	{
		$line = implode(' ', [
			date('[Y-m-d H-i-s]'),
			static::formatMessage($message),
			' @  ' . Debugger::getBlueScreen()->getSource(),
			$exceptionFile ? ' @@  ' . basename($exceptionFile) : null,
		]);
		return preg_replace('#[^\S\n]*+(*SKIP)\n\s*+#', ' ', $line); // (*SKIP) prevents quadratic time on a long run of spaces
	}


	public function getExceptionFile(\Throwable $exception, string $level = self::EXCEPTION): string
	{
		$data = [];
		foreach (Helpers::getExceptionChain($exception) as $exception) {
			$data[] = [
				$exception::class, $exception->getMessage(), $exception->getCode(), $exception->getFile(), $exception->getLine(),
				array_map(function (array $item): array {
					unset($item['args']);
					return $item;
				}, $exception->getTrace()),
			];
		}

		$hash = substr(hash('xxh128', serialize($data)), 0, 10);
		assert($this->directory !== null);
		$dir = strtr($this->directory . '/', '\/', DIRECTORY_SEPARATOR . DIRECTORY_SEPARATOR);
		foreach (new \DirectoryIterator($this->directory) as $file) {
			if (str_ends_with($file->getBasename(), "$hash.html")) {
				return $dir . $file;
			}
		}

		return $dir . $level . '--' . date('Y-m-d--H-i') . "--$hash.html";
	}


	/**
	 * Logs exception to the file if file doesn't exist.
	 * @return string logged error filename
	 */
	protected function logException(\Throwable $exception, ?string $file = null): string
	{
		$file ??= $this->getExceptionFile($exception);
		$bs = $this->blueScreen ?? new BlueScreen;
		$bs->renderToFile($exception, $file, Helpers::findCallerLocation());
		return $file;
	}


	/**
	 * @param  mixed  $message
	 */
	protected function sendEmail($message): void
	{
		$mailer = $this->mailer;
		if (!$this->email || !$mailer) {
			return;
		}

		if (is_numeric($this->emailSnooze)) {
			$snooze = (int) $this->emailSnooze;
		} elseif (($time = strtotime($this->emailSnooze)) !== false) {
			$snooze = $time - time();
		} else {
			throw new \InvalidArgumentException("Invalid time interval '$this->emailSnooze'.");
		}

		$this->throttle(
			$this->directory . '/email-sent',
			$snooze,
			fn() => $mailer($message, implode(', ', (array) $this->email)),
		);
	}


	/**
	 * Executes the action at most once per given interval. The check is atomic across
	 * concurrent requests and the interval restarts only after the action succeeds.
	 * @param  \Closure(): void  $action
	 */
	private function throttle(string $lockFile, int $interval, \Closure $action): void
	{
		$handle = @fopen($lockFile, 'c+'); // @ - file may not be writable
		if (!$handle) {
			return;
		}

		try {
			if (!flock($handle, LOCK_EX)) {
				return;
			}

			$stat = fstat($handle);
			if (!$stat || $stat['size'] === 0 || $stat['mtime'] + $interval < time()) {
				$action();
				ftruncate($handle, 0);
				fwrite($handle, date('c'));
			}
		} finally {
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}


	/**
	 * Default mailer.
	 * @param  mixed  $message
	 * @internal
	 */
	public function defaultMailer($message, string $email): void
	{
		$host = preg_replace('#[^\w.-]+#', '', $_SERVER['SERVER_NAME'] ?? php_uname('n'));
		mail(
			$email,
			"PHP: An error occurred on the server $host",
			static::formatMessage($message) . "\n\nsource: " . ($this->blueScreen ?? Debugger::getBlueScreen())->getSource(),
			implode("\r\n", [
				'From: ' . ($this->fromEmail ?? "noreply@$host"),
				'X-Mailer: Tracy',
				'Content-Type: text/plain; charset=UTF-8',
				'Content-Transfer-Encoding: 8bit',
			]),
		);
	}
}
