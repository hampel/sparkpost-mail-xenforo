<?php namespace Hampel\SparkPostMail\Test;

use Hampel\SparkPostMail\Option\EmailTransport;
use Hampel\SparkPost\Transport\SparkPostTransport;

class TransportTest extends AbstractTest
{
	/**
	 * What the mailer returned, or false when the test could not run.
	 *
	 * @return \Symfony\Component\Mailer\SentMessage|int|false|null
	 */
	public function run()
	{
		if (!EmailTransport::isSparkPostEnabled())
		{
			$group = $this->app->finder('XF:OptionGroup')->whereId('emailOptions')->fetchOne();

			$this->errorMessage(\XF::phrase('sparkpostmail_sparkpost_not_enabled', [
				'optionurl' => $this->controller->buildLink('full:options/groups', $group) . "#emailTransport",
			]));
			return false;
		}

		$transport = $this->app->mailer()->getDefaultTransport();

		if (get_class($transport) != SparkPostTransport::class)
		{
			$this->errorMessage(\XF::phrase('sparkpostmail_wrong_transport'));
			return false;
		}

		$email = $this->data['email'] ?? '';
		$email = is_string($email) ? $email : '';
		$transactional = $this->getCheckbox('transactional');

		$validator = $this->app->validator('Email');
		$error = null;
		if (!$validator->isValid($email, $error))
		{
			$this->errorMessage(\XF::phrase('sparkpostmail_invalid_email_address'));
			return false;
		}

		/** @var \Hampel\SparkPostMail\XF\Mail\Mail $mail */
		$mail = $this->app->mailer()->newMail();
		$mail->setTemplate('sparkpostmail_outbound_email_test');
		$mail->setTo($email);
		$mail->setTransactional($transactional);

		try
		{
			$sent = $mail->send();
			if (!$sent)
			{
				// a transmission that reached SparkPost but was rejected for every recipient throws
				// with the counts in the message, and is reported by processException below - this
				// branch is only for a send that returned false without raising
				$this->errorMessage(\XF::phrase('sparkpostmail_no_emails_sent'));
				return false;
			}
		}
		catch (\Exception $e)
		{
			$this->processException($e);
			return false;
		}

		return $sent;
	}

}
