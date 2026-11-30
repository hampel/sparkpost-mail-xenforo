<?php namespace Tests\Unit;

use GuzzleHttp\Psr7\Response;
use Hampel\SparkPostMail\Job\FetchMessageEventsJob;
use Hampel\SparkPostMail\Service\MessageEventService;
use Mockery as m;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\Fixture\StrictLogger;
use Tests\TestCase;

/**
 * Production logs at info, so a line written once per event belongs at debug unless the event
 * changed something. Each job logs its counts at info; the per-event trace is for a debug trial.
 * What stays at info per event is an action taken against a member's account, identified by
 * user_id alone.
 */
class EventLogLevelsTest extends TestCase
{
	protected StrictLogger $logger;

	public function setUp(): void
	{
		parent::setUp();

		$this->setOptions([
			'emailTransport' => ['emailTransport' => 'sparkpost', 'apiKey' => 'test-key'],
			'sparkpostmailMessageEventsBatchSize' => 5,
		]);
		$this->fakesSimpleCache();

		$this->logger = new StrictLogger();
		$logger = $this->logger;
		$this->swap('sparkpostmail.log', fn () => $logger);
	}

	/**
	 * @return array<string, string> message => level, for every message logged
	 */
	protected function levels(): array
	{
		$levels = [];

		foreach ($this->logger->records AS [$level, $message])
		{
			$levels[$message] = $level;
		}

		return $levels;
	}

	public function test_the_fetch_job_logs_each_event_at_debug_and_its_counts_at_info(): void
	{
		$body = json_encode([
			'results' => [
				['type' => 'bounce', 'event_id' => '1111', 'rcpt_to' => 'member@example.com'],
				['type' => 'bounce', 'event_id' => '2222'],
			],
			'total_count' => 2,
			'links' => [],
		]);

		$this->swap([$this->app()->container('sparkpostmail.api'), 'http'], new class($body) implements ClientInterface
		{
			public function __construct(protected string $body)
			{
			}

			public function sendRequest(RequestInterface $request): ResponseInterface
			{
				return new Response(200, ['Content-Type' => 'application/json'], $this->body);
			}
		});

		$this->mockRepository('Hampel\SparkPostMail:MessageEvent', function ($mock)
		{
			$mock->allows()->getLastRun()->andReturns(null);
			$mock->expects()->storeMessageEvent(m::any())->once();
			$mock->allows()->setMessageEventCache(m::any(), m::any(), m::any());
		});

		$result = $this->app()->job(FetchMessageEventsJob::class, 1, [])->run(10);

		// the event with no recipient is skipped, so it is not counted as stored
		$this->assertStringContainsString('1 events stored', $result->statusMessage);

		$levels = $this->levels();
		$this->assertSame('info', $levels['Message events found'] ?? null);
		$this->assertSame('debug', $levels['Storing message event'] ?? null);
		$this->assertSame('debug', $levels['No recipient found for event, ignoring'] ?? null);

		$ignored = array_values(array_filter($this->logger->records, fn ($r) => $r[1] === 'No recipient found for event, ignoring'));
		$this->assertSame('2222', $ignored[0][2]['event_id']);
	}

	public function test_an_event_for_no_member_is_traced_at_debug(): void
	{
		$this->mockRepository('Hampel\SparkPostMail:MessageEvent', function ($mock)
		{
			$mock->allows()->logBounceMessage(m::any(), m::any(), m::any(), m::any(), m::any(), m::any(), m::any(), m::any());
		});

		$event = $this->event('bounce');
		$event->user = null;

		$this->app()->service(MessageEventService::class)->processEvent($event);

		$this->assertSame('debug', $this->levels()['No user found for recipient - ignoring message event'] ?? null);
	}

	/**
	 * A spam complaint stops a member's mail, which is worth a line at info - with the member's
	 * id and not their username.
	 */
	public function test_an_action_against_a_member_stays_at_info_identified_by_user_id(): void
	{
		$this->mockRepository('Hampel\SparkPostMail:MessageEvent', function ($mock)
		{
			$mock->allows()->logBounceMessage(m::any(), m::any(), m::any(), m::any(), m::any(), m::any(), m::any(), m::any());
		});

		// resolved first: mockService() replaces the whole service factory
		$service = $this->app()->service(MessageEventService::class);

		$this->mockService('XF:User\EmailStopService', function ($mock)
		{
			$mock->allows()->stopMailingList();
		});

		$service->processEvent($this->event('spam_complaint'));

		$records = array_values(array_filter($this->logger->records, fn ($r) => $r[1] === 'Processing spam complaint'));
		$this->assertCount(1, $records);
		$this->assertSame('info', $records[0][0]);
		$this->assertSame(1, $records[0][2]['user_id']);
		$this->assertArrayNotHasKey('username', $records[0][2]);
	}

	protected function event(string $type): \Hampel\SparkPostMail\EmailBounce\ParsedMessage
	{
		$user = $this->app()->em()->create(\XF\Entity\User::class);
		$user->setTrusted('user_id', 1);
		$user->username = 'probe';

		$event = new \Hampel\SparkPostMail\EmailBounce\ParsedMessage();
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
