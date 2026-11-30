<?php namespace Tests\Unit;

use Hampel\SparkPostMail\EmailBounce\ParsedMessage;
use Hampel\SparkPostMail\Service\MessageEventService;
use Hampel\SparkPostMail\SubContainer\SparkPost;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What happens where a value the code depends on is missing. Each of these was a TypeError or a
 * null dereference before, so a clear answer is the behaviour being pinned.
 */
class NullGuardsTest extends TestCase
{
	/**
	 * @return array<string, list<mixed>>
	 */
	public static function memberHandlers(): array
	{
		return [
			'bounce'         => ['processBounce'],
			'unsubscribe'    => ['processUnsubscribe'],
			'spam complaint' => ['processSpamComplaint'],
		];
	}

	/**
	 * processEvent() routes only members to these, but they are public and another add-on can
	 * call one directly. With no member there is nobody to act on, so the answer is no action.
	 */
	#[DataProvider('memberHandlers')]
	public function test_a_member_handler_given_no_member_takes_no_action(string $handler): void
	{
		$event = new ParsedMessage();
		$event->user = null;
		$event->date = \XF::$time;
		$event->messageType = 'bounce';
		$event->bounceClass = 10;
		$event->transactional = false;
		$event->campaign = null;

		// no bounce processor and no email stopper are mocked - reaching either would error
		$this->assertSame('', $this->app()->service(MessageEventService::class)->$handler($event));
	}

	public function test_building_the_api_client_with_no_key_says_why(): void
	{
		$this->setOptions(['emailTransport' => ['emailTransport' => 'smtp']]);

		$this->expectException(\LogicException::class);
		$this->expectExceptionMessage('no API key');

		$client = (new SparkPost($this->app()->container(), $this->app()))->sparkpost();
		$this->fail('built ' . get_class($client) . ' with no API key');
	}

	/**
	 * The lazy logger's resolver reads sparkpostmail.log, which is always a logger. If it ever
	 * answered something else, the send it was logging for would die on the first log line.
	 */
	public function test_a_lazy_logger_whose_resolver_answers_no_logger_logs_nowhere(): void
	{
		$logger = new \Hampel\SparkPostMail\Log\LazyLogger(fn () => 'not a logger');

		$logger->info('probe');

		$this->addToAssertionCount(1);
	}
}
