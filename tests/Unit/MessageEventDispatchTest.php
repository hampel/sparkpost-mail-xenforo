<?php namespace Tests\Unit;

use Hampel\SparkPostMail\EmailBounce\ParsedMessage;
use Hampel\SparkPostMail\Entity\MessageEvent;
use Hampel\SparkPostMail\Service\MessageEventService;
use Mockery as m;
use Tests\Fixture\StrictLogger;
use Tests\TestCase;
use XF\EmailBounce\Processor;
use XF\SubContainer\Bounce;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Which SparkPost message type reaches which handler, and what gets written to the bounce log.
 *
 * processEvent() returns whatever logBounceMessage() returns, so the action string is only
 * observable through the repository call - these assert on that argument rather than on a
 * return value.
 */
class MessageEventDispatchTest extends TestCase
{
	#[DataProvider('ignoredTypes')]
	public function test_delivery_side_events_are_ignored_without_reaching_a_handler(string $type): void
	{
		$this->expectLoggedAction('ignore');

		// no bounce processor and no email stopper are mocked - if dispatch reached either
		// handler for these types the test would error rather than fail
		$this->app()->service(MessageEventService::class)->processEvent($this->event($type));
	}

	/**
	 * @return array<string, list<mixed>>
	 */
	public static function ignoredTypes(): array
	{
		return [
			'delivery'            => ['delivery'],
			'injection'           => ['injection'],
			'delay'               => ['delay'],
			'open'                => ['open'],
			'initial_open'        => ['initial_open'],
			'click'               => ['click'],
		];
	}

	/**
	 * A send SparkPost could not render is reported, and nothing is done to the member - the
	 * failure is in the content, not in their address. Until 5.1.1 this type was in the ignored
	 * list above and was not even fetched, so a failed send was visible only on SparkPost's
	 * dashboard.
	 */
	#[DataProvider('generationFailureRecipients')]
	public function test_a_generation_failure_warns_and_takes_no_action(bool $member): void
	{
		$logger = $this->recordingLogger();

		$this->expectLoggedAction('ignore');

		// no bounce processor and no email stopper are mocked - reaching either handler errors
		$event = $this->event('generation_failure');
		$event->user = $member ? $event->user : null;
		$event->campaign = 'activity_summary';
		$event->transactional = true;
		$event->transmissionId = '7208279462158093431';
		$event->reason = "554 5.3.3 [internal] Error while rendering part text: line 102: "
			. "substitution value 'contact' did not exist or was null";

		$this->app()->service(MessageEventService::class)->processEvent($event);

		$warnings = array_values(array_filter($logger->records, fn($r) => $r[0] === 'warning'));

		$this->assertCount(1, $warnings, 'a generation failure must not be silent');
		$this->assertSame('SparkPost could not generate a message - it was not sent', $warnings[0][1]);
		$this->assertSame($member ? 42 : null, $warnings[0][2]['user_id']);
		$this->assertSame('activity_summary', $warnings[0][2]['campaign']);
		$this->assertSame('7208279462158093431', $warnings[0][2]['transmission_id']);
		$this->assertStringContainsString("substitution value 'contact'", $this->digString($warnings, 0, 2, 'reason'));
		$this->assertNotContains('probe@example.com', $warnings[0][2], 'log the user_id, not the address');
	}

	/**
	 * @return array<string, list<mixed>>
	 */
	public static function generationFailureRecipients(): array
	{
		return [
			'a member'     => [true],
			'not a member' => [false],
		];
	}

	/**
	 * A type SparkPost adds later is logged rather than silently dropped, which is the only way
	 * anyone would find out it needs handling.
	 */
	public function test_an_unrecognised_message_type_is_logged_as_unknown(): void
	{
		$this->expectLoggedAction('unknown');

		$this->app()->service(MessageEventService::class)->processEvent($this->event('some_new_event_type'));
	}

	#[DataProvider('bounceTypes')]
	public function test_the_bounce_family_reaches_the_bounce_processor(string $type): void
	{
		$processor = m::mock(Processor::class);
		$processor->expects()->takeBounceAction(m::any(), 'hard', m::any())->andReturns('hard');

		$this->mock('bounce', Bounce::class, function ($mock) use ($processor)
		{
			$mock->allows()->processor()->andReturns($processor);
		});

		$this->expectLoggedAction('hard');

		$event = $this->event($type);
		$event->bounceClass = 10; // invalid recipient - a hard bounce

		$this->app()->service(MessageEventService::class)->processEvent($event);
	}

	/**
	 * @return array<string, list<mixed>>
	 */
	public static function bounceTypes(): array
	{
		return [
			'bounce'               => ['bounce'],
			'policy_rejection'     => ['policy_rejection'],
			'out_of_band'          => ['out_of_band'],
			'generation_rejection' => ['generation_rejection'],
		];
	}

	/**
	 * Driven from a captured SparkPost payload rather than a hand-built event, because the shape
	 * of the real payload is the whole defect this replaced. A complaint carries no bounce_class,
	 * so it parses as 0, and while spam_complaint was routed through processBounce() that meant
	 * 'unknown' and no action at all. The old test here set bounceClass = 10 first, a value no
	 * complaint has, and so proved the routing while hiding what actually happened.
	 *
	 * The database is mocked so parseEvent()'s user lookup finds nobody, rather than whoever the
	 * development forum happens to hold; the subclass then supplies the member, which is the one
	 * thing a fixture cannot.
	 */
	public function test_a_real_spam_complaint_stops_non_transactional_mail_only(): void
	{
		// before mockDatabase(): building a User reads its column defaults through the database
		$user = $this->event('spam_complaint')->user;
		$this->assertNotNull($user);

		$this->mockDatabase(function ($mock)
		{
			$noRow = m::mock(\XF\Db\AbstractStatement::class);
			$noRow->allows()->fetchAliasGrouped()->andReturns(false);

			$mock->allows()->query(m::any())->andReturns($noRow);
			$mock->shouldIgnoreMissing();
		});

		$payload = $this->complaintPayload();
		$this->assertArrayNotHasKey('bounce_class', $payload, 'the fixture no longer has the real shape');
		$this->assertSame('1', $payload['transactional'], 'the fixture no longer has the real shape');

		$this->mockRepository('Hampel\SparkPostMail:MessageEvent', function ($mock)
		{
			$mock->expects()->logBounceMessage(
				m::any(), 'spam_complaint', 'unsubscribe', 42, 'recipient@example.com', m::any(), 0, m::any()
			);
		});

		$service = new class($this->app(), $user) extends MessageEventService {
			public function __construct(\XF\App $app, protected \XF\Entity\User $member)
			{
				parent::__construct($app);
			}

			public function processEvent(ParsedMessage $event)
			{
				$event->user = $this->member;
				return parent::processEvent($event);
			}
		};

		$this->mockService('XF:User\EmailStopService', function ($mock)
		{
			$mock->expects()->stopMailingList()->once();
			$mock->shouldNotReceive('stop', 'stopAll');
		});

		$event = $this->app()->em()->create(MessageEvent::class);
		$event->setTrusted('event_id', str_repeat('0', 32));
		$event->setTrusted('type', 'spam_complaint');
		$event->setTrusted('recipient', $payload['rcpt_to']);
		$event->setTrusted('timestamp', \XF::$time);
		$event->setTrusted('payload', $payload);

		$service->parseEvent($event);
	}

	/**
	 * SparkPost marks a complaint about a digest the same way it marks one about a reply alert, so
	 * the transactional flag must not change the answer - and in particular must not reach
	 * processUnsubscribe()'s transactional branch, whose fallback is stopAll().
	 */
	#[DataProvider('transactionalFlags')]
	public function test_a_spam_complaint_ignores_the_transactional_flag(bool $transactional): void
	{
		$service = $this->app()->service(MessageEventService::class);

		$this->mockService('XF:User\EmailStopService', function ($mock)
		{
			$mock->expects()->stopMailingList()->once();
			$mock->shouldNotReceive('stop', 'stopAll');
		});

		$this->expectLoggedAction('unsubscribe');

		$event = $this->event('spam_complaint');
		$event->transactional = $transactional;
		$event->campaign = 'watched_thread_reply';

		$service->processEvent($event);
	}

	/**
	 * @return array<string, list<mixed>>
	 */
	public static function transactionalFlags(): array
	{
		return [
			'transactional'     => [true],
			'non-transactional' => [false],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	protected function complaintPayload(): array
	{
		$samples = json_decode($this->getMockData('message-event-samples.json'), true);
		$this->assertIsArray($samples);

		foreach (new \RecursiveIteratorIterator(new \RecursiveArrayIterator($samples), \RecursiveIteratorIterator::SELF_FIRST) AS $value)
		{
			if (is_array($value) && ($value['type'] ?? null) === 'spam_complaint')
			{
				$payload = [];
				foreach ($value AS $key => $field)
				{
					$payload[(string) $key] = $field;
				}

				return $payload;
			}
		}

		$this->fail('no spam_complaint in message-event-samples.json');
	}

	#[DataProvider('unsubscribeTypes')]
	public function test_both_unsubscribe_types_reach_the_email_stopper(string $type): void
	{
		$service = $this->app()->service(MessageEventService::class);

		$this->mockService('XF:User\EmailStopService', function ($mock)
		{
			$mock->expects()->stop('thread');
		});

		$this->expectLoggedAction('unsubscribe');

		$event = $this->event($type);
		$event->transactional = true;
		$event->campaign = 'watched_thread_reply';

		$service->processEvent($event);
	}

	/**
	 * @return array<string, list<mixed>>
	 */
	public static function unsubscribeTypes(): array
	{
		return [
			'list_unsubscribe' => ['list_unsubscribe'],
			'link_unsubscribe' => ['link_unsubscribe'],
		];
	}

	/**
	 * An event for an address that is not a member is still logged - the bounce log is the record
	 * of what SparkPost said, not only of what was done about it - but with a null user and an
	 * empty action.
	 */
	public function test_an_event_for_an_unknown_recipient_is_logged_with_no_user_and_no_action(): void
	{
		$this->mockRepository('Hampel\SparkPostMail:MessageEvent', function ($mock)
		{
			$mock->expects()->logBounceMessage(
				m::any(), 'bounce', '', null, 'stranger@example.com', m::any(), m::any(), m::any()
			);
		});

		$event = $this->event('bounce');
		$event->user = null;
		$event->recipient = 'stranger@example.com';

		$this->app()->service(MessageEventService::class)->processEvent($event);
	}

	protected function recordingLogger(): StrictLogger
	{
		// refuses what Monolog refuses, which a logger that records anything would not
		$logger = new StrictLogger();
		$this->swap('sparkpostmail.log', fn () => $logger);

		return $logger;
	}

	protected function expectLoggedAction(string $action): void
	{
		$this->mockRepository('Hampel\SparkPostMail:MessageEvent', function ($mock) use ($action)
		{
			$mock->expects()->logBounceMessage(
				m::any(), m::any(), $action, m::any(), m::any(), m::any(), m::any(), m::any()
			);
		});
	}

	protected function event(string $type): ParsedMessage
	{
		$user = $this->app()->em()->create(\XF\Entity\User::class);
		$user->setTrusted('user_id', 42);
		$user->username = 'probe';

		$event = new ParsedMessage();
		$event->user = $user;
		$event->date = \XF::$time;
		$event->messageDate = \XF::$time;
		$event->messageType = $type;
		$event->recipient = 'probe@example.com';
		$event->bounceClass = 0;
		$event->reason = '';
		$event->rawMessage = '{}';
		$event->transactional = false;
		$event->campaign = null;

		return $event;
	}
}
