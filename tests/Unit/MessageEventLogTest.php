<?php namespace Tests\Unit;

use Hampel\SparkPostMail\Entity\MessageEvent;
use Hampel\SparkPostMail\Service\MessageEventService;
use Mockery as m;
use Tests\Fixture\StrictLogger;
use Tests\TestCase;

/**
 * What the per-event "Message event" line carries. It is written at debug, once per event
 * processed, and debug is not an exemption from what may be logged: it must not carry the email's
 * subject - in XenForo usually a thread or conversation title - nor the whole rcpt_meta, which any
 * add-on can add to. The member is identified by user_id; the recipient stays, for tracing one
 * person's delivery.
 */
class MessageEventLogTest extends TestCase
{
	public function test_the_message_event_line_carries_no_subject_and_no_raw_metadata(): void
	{
		$logger = new StrictLogger();
		$this->swap('sparkpostmail.log', fn () => $logger);

		// the user lookup finds nobody, rather than whoever the development forum holds
		$this->mockDatabase(function ($mock)
		{
			$noRow = m::mock(\XF\Db\AbstractStatement::class);
			$noRow->allows()->fetchAliasGrouped()->andReturns(false);

			$mock->allows()->query(m::any())->andReturns($noRow);
			$mock->shouldIgnoreMissing();
		});

		$this->mockRepository('Hampel\SparkPostMail:MessageEvent', function ($mock)
		{
			$mock->allows()->logBounceMessage(m::any(), m::any(), m::any(), m::any(), m::any(), m::any(), m::any(), m::any());
		});

		$event = $this->app()->em()->create(MessageEvent::class);
		$event->setTrusted('event_id', str_repeat('0', 32));
		$event->setTrusted('type', 'delivery');
		$event->setTrusted('recipient', 'member@example.com');
		$event->setTrusted('timestamp', \XF::$time);
		$event->setTrusted('payload', [
			'type' => 'delivery',
			'rcpt_to' => 'member@example.com',
			'subject' => 'Private conversation: probe-subject',
			'rcpt_meta' => ['username' => 'probe-username', 'user_id' => '42', 'other' => 'probe-other'],
			'campaign_id' => 'conversation_message',
			'transmission_id' => '1234567890',
			'transactional' => '1',
		]);

		$this->app()->service(MessageEventService::class)->parseEvent($event);

		$records = array_values(array_filter($logger->records, fn ($r) => $r[1] === 'Message event'));
		$this->assertCount(1, $records, 'the per-event line was not logged');

		[$level, , $context] = $records[0];
		$this->assertSame('debug', $level);

		$this->assertArrayNotHasKey('subject', $context);
		$this->assertArrayNotHasKey('meta', $context);
		$this->assertSame('42', $context['user_id']);
		$this->assertSame('member@example.com', $context['recipient']);
		$this->assertSame('conversation_message', $context['campaign']);
		$this->assertSame('1234567890', $context['transmissionId']);

		$logged = json_encode($logger->records);
		foreach (['probe-subject', 'probe-username', 'probe-other'] AS $needle)
		{
			$this->assertStringNotContainsString($needle, $logged);
		}
	}
}
