<?php namespace Hampel\SparkPostMail\XF\Mail;

use Hampel\SparkPostMail\Option\EmailTransport;
use Hampel\SparkPost\Transport\Mime\SparkPostEmail;
use XF\Entity\User;
use XF\Mail\Mail as XFMail;

class Mail extends XFCP_Mail
{
	public function __construct(\XF\Mail\Mailer $mailer, $templateName = null, ?array $templateParams = null)
	{
		parent::__construct($mailer, $templateName, $templateParams);

		if (EmailTransport::isSparkPostEnabled())
		{
			// replace the message with our SparkPostEmail class instead
			$this->email = new SparkPostEmail();
		}
	}

	// Every setter below guards on the message rather than on the option: the constructor is the
	// one place the option decides, and a SparkPost method called on anything else is a fatal.

	public function setToUser(User $user): XFMail
	{
		parent::setToUser($user);

		if ($this->email instanceof SparkPostEmail)
		{
			$username = $user->username;
			$user_id = $user->user_id;

			// add the username and user_id as metadata we can search on
			$this->email->setMetadata(compact('username', 'user_id'));
		}
		return $this;
	}

	public function setTemplate($name, array $params = []): XFMail
	{
		parent::setTemplate($name, $params);

		if ($this->email instanceof SparkPostEmail)
		{
			// set the template as the campaign_id so we can associate message event data with original message type
			$this->email->setCampaignId($name);
		}

		return $this;
	}

	/**
	 * @param bool $transactional
	 */
	public function setTransactional($transactional): XFMail
	{
		if ($this->email instanceof SparkPostEmail)
		{
			$this->email->setTransactional($transactional);
		}

		return $this;
	}

	/**
	 * @param bool $openTracking
	 */
	public function setOpenTracking($openTracking): XFMail
	{
		if ($this->email instanceof SparkPostEmail)
		{
			$this->email->setOpenTracking($openTracking);
		}

		return $this;
	}

	/**
	 * @param bool $clickTracking
	 */
	public function setClickTracking($clickTracking): XFMail
	{
		if ($this->email instanceof SparkPostEmail)
		{
			$this->email->setClickTracking($clickTracking);
		}

		return $this;
	}
}
