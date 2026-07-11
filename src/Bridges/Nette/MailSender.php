<?php declare(strict_types=1);

/**
 * This file is part of the Tracy (https://tracy.nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Tracy\Bridges\Nette;

use Nette;
use Tracy;


/**
 * Tracy logger bridge for Nette Mail.
 */
class MailSender
{
	public function __construct(
		private readonly Nette\Mail\Mailer $mailer,
		/** sender of email notifications */
		private readonly ?string $fromEmail = null,
		/** actual host on which notification occurred */
		private readonly ?string $host = null,
	) {
	}


	public function send(mixed $message, string $email, ?string $exceptionFile = null): void
	{
		$host = preg_replace('#[^\w.-]+#', '', $this->host ?? $_SERVER['SERVER_NAME'] ?? php_uname('n'));

		$mail = new Nette\Mail\Message;
		$mail->setHeader('X-Mailer', 'Tracy');
		if ($this->fromEmail || Nette\Utils\Validators::isEmail("noreply@$host")) {
			$mail->setFrom($this->fromEmail ?? "noreply@$host");
		}

		foreach (explode(',', $email) as $item) {
			$mail->addTo(trim($item));
		}

		$mail->setSubject('PHP: An error occurred on the server ' . $host);
		$blueScreen = Tracy\Debugger::getBlueScreen();
		$redactor = $blueScreen->createRedactor();
		$mail->setBody(
			$redactor->hideValues(Tracy\Logger::formatMessage($message))
			. "\n\nsource: " . $blueScreen->getSource($redactor)
			. ($exceptionFile ? "\nreport: " . basename($exceptionFile) : ''),
		);

		$this->mailer->send($mail);
	}
}
