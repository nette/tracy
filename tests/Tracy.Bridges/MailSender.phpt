<?php declare(strict_types=1);

/**
 * Test: Tracy\Bridges\Nette\MailSender
 */

use Nette\Mail\{Mailer, Message};
use Tester\{Assert, Environment};
use Tracy\Bridges\Nette\MailSender;

require __DIR__ . '/../bootstrap.php';

if (PHP_SAPI === 'cli') {
	Environment::skip('URL is not the source in CLI');
} elseif (!interface_exists(Mailer::class)) {
	Environment::skip('Requires nette/mail 3.1');
}


test('sensitive query parameters are hidden in the source URL', function () {
	$secret = bin2hex(random_bytes(8));
	$_SERVER['HTTP_HOST'] = 'example.com';
	$_SERVER['REQUEST_URI'] = "/page?user=john&password=$secret";

	$mailer = new class implements Mailer {
		public ?Message $mail = null;


		public function send(Message $mail): void
		{
			$this->mail = $mail;
		}
	};
	(new MailSender($mailer, 'tracy@example.com', 'example.com'))->send('message', 'admin@example.com');

	Assert::same("message\n\nsource: http://example.com/page?user=john&password=*****", $mailer->mail->getBody());
});


test('values from the request are hidden in the message and the source URL', function () {
	$secret = bin2hex(random_bytes(8));
	$_POST = ['password' => $secret];
	$_SERVER['HTTP_HOST'] = 'example.com';
	$_SERVER['REQUEST_URI'] = "/page?q=$secret";

	$mailer = new class implements Mailer {
		public ?Message $mail = null;


		public function send(Message $mail): void
		{
			$this->mail = $mail;
		}
	};
	(new MailSender($mailer, 'tracy@example.com', 'example.com'))->send("Invalid password $secret", 'admin@example.com');

	Assert::same("Invalid password *****\n\nsource: http://example.com/page?q=*****", $mailer->mail->getBody());
});
