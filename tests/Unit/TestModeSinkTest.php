<?php namespace Tests\Unit;

use Hampel\SparkPost\Transport\EventListener\SinkEnvelopeListener;
use Hampel\SparkPost\Transport\EmailConverter;
use Hampel\SparkPost\Transport\SparkPostTransport;
use Hampel\SparkPostMail\SubContainer\SparkPost;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * Test mode delivers to SparkPost's sink domain. Since 5.0.0 that is done by rewriting the SMTP
 * envelope rather than the To: header, so the message still reads as addressed to the real
 * recipient - the sink suffix used to be visible to anyone who received one.
 */
class TestModeSinkTest extends TestCase
{
	protected function setTestMode(bool $on): void
	{
		$this->setOptions(['emailTransport' => [
			'emailTransport' => 'sparkpost',
			'apiKey' => 'test-key',
			'testMode' => $on,
			'clickTracking' => false,
			'openTracking' => false,
		]]);
	}

	/** The dispatcher is private on Symfony's AbstractTransport, so reach it by reflection. */
	protected function dispatcherFor(bool $testMode): \Symfony\Component\EventDispatcher\EventDispatcherInterface
	{
		$this->setTestMode($testMode);

		// a fresh sub-container re-runs initialize(), so the closures read the options just set
		$sub = new SparkPost($this->app()->container(), $this->app());
		$transport = $sub->transport();

		$property = (new \ReflectionClass(\Symfony\Component\Mailer\Transport\AbstractTransport::class))
			->getProperty('dispatcher');
		$property->setAccessible(true);

		$dispatcher = $property->getValue($transport);
		$this->assertInstanceOf(\Symfony\Component\EventDispatcher\EventDispatcherInterface::class, $dispatcher);

		return $dispatcher;
	}

	/** @return string[] the classes subscribed to MessageEvent */
	protected function listenersFor(bool $testMode): array
	{
		return array_map(
			fn($listener) => get_debug_type(is_array($listener) ? $listener[0] : $listener),
			$this->dispatcherFor($testMode)->getListeners(MessageEvent::class)
		);
	}

	public function test_no_envelope_rewriting_when_test_mode_is_off(): void
	{
		$this->assertNotContains(SinkEnvelopeListener::class, $this->listenersFor(false));
	}

	public function test_test_mode_installs_the_sink_listener(): void
	{
		$this->assertContains(SinkEnvelopeListener::class, $this->listenersFor(true));
	}

	/** Template syntax is escaped whatever the mode - it is about content, not delivery. */
	#[DataProvider('modes')]
	public function test_template_syntax_is_escaped_in_both_modes(bool $testMode): void
	{
		$this->setTestMode($testMode);
		$transport = (new SparkPost($this->app()->container(), $this->app()))->transport();

		$email = (new Email())->from('board@example.com')->to('member@example.com')->subject('{{x}}')->text('t');
		$envelope = new Envelope(new Address('board@example.com'), [new Address('member@example.com')]);

		$this->assertSame(
			'{{ opening_double_curly() }}x{{ closing_double_curly() }}',
			$this->digString(self::converterOf($transport)->convert($email, $envelope)->toArray(), 'content', 'subject')
		);
	}

	/** The converter is private on the transport, so reach it by reflection. */
	public static function converterOf(SparkPostTransport $transport): EmailConverter
	{
		$converter = (new \ReflectionProperty(SparkPostTransport::class, 'converter'))->getValue($transport);

		if (!$converter instanceof EmailConverter)
		{
			throw new \LogicException('the transport no longer holds an EmailConverter in $converter');
		}

		return $converter;
	}

	/**
	 * @return array<string, list<mixed>>
	 */
	public static function modes(): array
	{
		return ['test mode off' => [false], 'test mode on' => [true]];
	}

	public function test_the_sink_suffix_goes_on_the_envelope_not_the_headers(): void
	{
		$dispatcher = $this->dispatcherFor(true);

		$email = (new Email())->from('board@example.com')->to('member@example.com')->subject('s')->text('t');
		$envelope = new Envelope(new Address('board@example.com'), [new Address('member@example.com')]);

		$dispatcher->dispatch(new MessageEvent($email, $envelope, 'sparkpost+api://api.sparkpost.com'));

		// delivered to the sink ...
		$this->assertEquals(
			['member@example.com.sink.sparkpostmail.com'],
			array_map(fn(Address $a) => $a->getAddress(), $envelope->getRecipients())
		);

		// ... but the message still reads as addressed to the member
		$this->assertEquals(
			['member@example.com'],
			array_map(fn(Address $a) => $a->getAddress(), $email->getTo())
		);
	}
}
