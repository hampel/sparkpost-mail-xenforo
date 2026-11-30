<?php namespace Tests\Unit;

use Hampel\SparkPost\Transport\Mime\SparkPostEmail;
use Tests\TestCase;

/**
 * Which mail is transactional decides what an unsubscribe does. Mailer::applyMailDefaults()
 * marks every message transactional, and the extensions for mass email and the welcome email
 * mark theirs non-transactional, so an unsubscribe from either stops only optional mail. If an
 * opt-out stopped running - core renaming or re-signing getMail(), say - that mail would go out
 * transactional, and an unsubscribe from it would take the transactional branch, whose fallback
 * stops everything, password resets included.
 *
 * XenForo is the only caller of each of these, so each test drives XenForo's own code and reads
 * the flag off the message it built. MailMetadataTest sets the flag by hand; this is the half
 * that proves it is set at all.
 *
 * The What's New Digest opt-outs cannot be reached here: the suite loads this add-on alone.
 */
class TransactionalMarkingTest extends TestCase
{
	public function setUp(): void
	{
		parent::setUp();

		// The SMTP keys are there because XF\Mail\Mailer reads them unguarded; see
		// MailMetadataTest::setTransport().
		$this->setOptions(['emailTransport' => [
			'emailTransport' => 'sparkpost',
			'apiKey' => 'test-key',
			'testMode' => false,
			'clickTracking' => false,
			'openTracking' => false,
			'smtpHost' => 'localhost',
			'smtpPort' => 1025,
			'smtpAuth' => '',
			'smtpLoginUsername' => '',
			'smtpLoginPassword' => '',
			'smtpSsl' => false,
		]]);

		$this->fakesMail();
	}

	protected function member(): \XF\Entity\User
	{
		$user = $this->app()->em()->create(\XF\Entity\User::class);
		$user->setTrusted('user_id', 42);
		$user->username = 'Member';
		$user->email = 'member@example.com';
		$user->user_state = 'valid';

		return $user;
	}

	protected function sentMessage(): SparkPostEmail
	{
		$sent = $this->getSentMail();
		$this->assertCount(1, $sent, 'expected exactly one message to be sent');

		$email = $sent[0];
		$this->assertInstanceOf(SparkPostEmail::class, $email);

		return $email;
	}

	public function test_mail_is_transactional_by_default(): void
	{
		$email = $this->app()->mailer()->newMail()->getEmailObject();

		$this->assertInstanceOf(SparkPostEmail::class, $email);
		$this->assertTrue(
			$email->isTransactional(),
			'applyMailDefaults() marks every message transactional unless something opts it out'
		);
	}

	public function test_the_welcome_email_is_not_transactional(): void
	{
		/** @var \XF\Service\User\WelcomeService $welcome */
		$welcome = $this->app()->service(\XF\Service\User\WelcomeService::class, $this->member());
		$welcome->setOptions([
			'emailEnabled' => true,
			'emailTitle' => 'Welcome',
			'emailBody' => 'Welcome to the forum.',
			'messageEnabled' => false,
		]);

		$welcome->send();

		$this->assertFalse($this->sentMessage()->isTransactional());
	}

	/**
	 * executeAction() is what UserEmail::run() calls for each user its criteria select. Calling
	 * it directly keeps the user in memory rather than in the database, and still sends through
	 * XenForo's own code and the add-on's getMail().
	 */
	public function test_a_mass_email_is_not_transactional(): void
	{
		$job = $this->makeJob(\XF\Job\UserEmail::class, ['email' => [
			'from_name' => 'Forum',
			'from_email' => 'forum@example.com',
			'email_title' => 'News',
			'email_body' => 'Some news.',
		]]);

		(new \ReflectionMethod($job, 'executeAction'))->invoke($job, $this->member());

		$this->assertFalse($this->sentMessage()->isTransactional());
	}
}
