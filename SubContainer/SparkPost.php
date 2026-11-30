<?php namespace Hampel\SparkPostMail\SubContainer;

use GuzzleHttp\Psr7\HttpFactory;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Hampel\SparkPost\Config;
use Hampel\SparkPost\MessageEvent\EventQuery;
use Hampel\SparkPost\MessageEvent\EventType;
use Hampel\SparkPost\SparkPost as SparkPostClient;
use Hampel\SparkPost\Transport\EventListener\SinkEnvelopeListener;
use Hampel\SparkPost\Transport\EmailConverter;
use Hampel\SparkPost\Transport\SparkPostTransport;
use Hampel\SparkPostMail\Http\ReaderClient;
use Psr\Log\LoggerInterface;
use Hampel\SparkPostMail\Log\LazyLogger;
use Hampel\SparkPostMail\Option\EmailTransport;
use Hampel\SparkPostMail\Option\MessageEventsBatchSize;
use Hampel\SparkPostMail\Repository\MessageEventRepository;
use XF\SubContainer\AbstractSubContainer;

class SparkPost extends AbstractSubContainer
{
	/**
	 * @return void
	 */
	public function initialize()
	{
		$container = $this->container;

		$container['http'] = function(\XF\Container $c)
		{
			// A manually configured API url means a dev server on localhost, which the untrusted
			// path's SSRF checks reject - that, and only that, is what the trusted flag is for.
			/** @var \XF\SubContainer\Http $http */
			$http = $this->parent['http'];

			return new ReaderClient(
				$http->reader(),
				(bool) $this->app->config('sparkPostApi')
			);
		};

		// Resolved on first use, never during construction. The mailer builds its transport by
		// firing mailer_transport_setup, which this add-on answers; Hampel/Monolog's email
		// handler calls XF\App::mailer() while building a channel. Taking the logger eagerly
		// here closes that loop and recurses until the stack is exhausted - which is what 5.0.0
		// shipped. See Log\LazyLogger.
		$container['log'] = function(\XF\Container $c)
		{
			return new LazyLogger(function()
			{
				return $this->parent['sparkpostmail.log'];
			});
		};

		$container['sparkpost'] = function(\XF\Container $c)
		{
			// a clear failure rather than the TypeError the package's Config would raise on null
			$apiKey = EmailTransport::getApiKey()
				?? throw new \LogicException('SparkPost is not the selected transport, so there is no API key');
			$customApi = $this->app->config('sparkPostApi');
			$customApi = is_string($customApi) && $customApi !== '' ? $customApi : null;

			$config = $customApi ? new Config($apiKey, $customApi) : Config::forRegion($apiKey);

			// PSR-17 request and stream factories; XenForo ships guzzlehttp/psr7
			$factory = new HttpFactory();

			/** @var ReaderClient $http */

			$http = $c['http'];

			/** @var LoggerInterface $log */

			$log = $c['log'];


			return new SparkPostClient($config, $http, $factory, $factory, $log);
		};

		$container['transport'] = function(\XF\Container $c)
		{
			$dispatcher = new EventDispatcher();

			if (EmailTransport::isTestModeEnabled())
			{
				// Rewrite the SMTP envelope rather than the To: header, so a test message is
				// delivered to SparkPost's sink while still reading as addressed to the real
				// recipient. Before 5.0.0 this add-on appended the sink suffix to the address
				// itself, which every recipient could see.
				$dispatcher->addSubscriber(new SinkEnvelopeListener());
			}

			// SparkPost renders the subject, bodies, display names and custom headers as
			// templates whatever the transmission carries, so braces in member content either
			// kill the send or vanish from it. The converter escapes them; XenForo's own
			// templates never use SparkPost syntax, so nothing is lost by escaping everything.
			$converter = new EmailConverter(escapeTemplateSyntax: true);

			/** @var SparkPostClient $client */

			$client = $c['sparkpost'];

			/** @var LoggerInterface $log */

			$log = $c['log'];


			return new SparkPostTransport($client, $dispatcher, $log, $converter);
		};

		// the events the fetch asks for - bounces, unsubscribes and complaints, plus generation
		// failures, which are not bounces but are the only report of a send that never happened
		$container['message_event_types'] = [
			EventType::Bounce,
//			EventType::Delay,
			EventType::PolicyRejection,
			EventType::OutOfBand,
			EventType::GenerationRejection,
			EventType::GenerationFailure,
			EventType::SpamComplaint,
			EventType::ListUnsubscribe,
			EventType::LinkUnsubscribe,
		];
	}

	/**
	 * The query for the next fetch: which events, and the window to ask for.
	 *
	 * This stays here rather than in the job so it can be tested without one - the window
	 * arithmetic has been the subject of two bugfixes.
	 */
	public function buildEventQuery() : EventQuery
	{
		// if we've run before, start where we left off, otherwise go back 11 days and get everything
		$from = $this->app->repository(MessageEventRepository::class)->getLastRun()
			?? \XF::$time - (86400 * 11);

		if (\XF::$time - $from < 60)
		{
			// SparkPost rejects a window narrower than a minute
			$from = \XF::$time - 60;
		}

		return EventQuery::make()
			->events(...$this->getMessageEventTypes())
			->from((new \DateTimeImmutable())->setTimestamp($from))
			->to((new \DateTimeImmutable())->setTimestamp(\XF::$time))
			->perPage(MessageEventsBatchSize::get());
	}

	/**
	 * @return SparkPostTransport
	 */
	public function transport()
	{
		/** @var SparkPostTransport $value */
		$value = $this->container['transport'];

		return $value;
	}

	/**
	 * @return SparkPostClient
	 */
	public function sparkpost()
	{
		/** @var SparkPostClient $value */
		$value = $this->container['sparkpost'];

		return $value;
	}

	/**
	 * @return EventType[]
	 */
	public function getMessageEventTypes()
	{
		/** @var EventType[] $value */
		$value = $this->container['message_event_types'];

		return $value;
	}

	/**
	 * @deprecated 5.1.1 the list is no longer only bounces - use getMessageEventTypes()
	 * @return EventType[]
	 */
	public function getBounceMessageEventTypes()
	{
		return $this->getMessageEventTypes();
	}
}
