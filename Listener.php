<?php namespace Hampel\SparkPostMail;

use Hampel\SparkPostMail\Option\EmailTransport;
use Hampel\SparkPostMail\SubContainer\SparkPost;
use Psr\Log\NullLogger;
use XF\App;
use XF\Container;

class Listener
{
	/**
	 * @return void
	 */
	public static function appSetup(App $app)
	{
		$container = $app->container();

		$container['sparkpostmail.api'] = function(Container $c) use ($app)
		{
			$class = $app->extendClass(SparkPost::class);
			return new $class($c, $app);
		};

        $container['sparkpostmail.log'] = function(\XF\Container $c)
        {
            // Hampel/Monolog is a soft dependency - it is not in addon.json require. Without the
            // NullLogger fallback this returns null, and every consumer passes the result straight
            // into setLogger(LoggerInterface), which is not nullable.
            if (!$c->offsetExists('monolog'))
            {
                return new NullLogger();
            }

            $monolog = $c['monolog'];

            // channel() arrived in Hampel/Monolog 5.0; newChannel() is the 4.x name, kept there as
            // a deprecated alias. The fallback rather than an addon.json require, because this
            // add-on is published: a stranger still on 4.x would be refused the install outright,
            // and this costs one line.
            //
            // The channel name is load-bearing beyond this call. Monolog 5.x takes a per-channel
            // minimum level in config.php keyed on exactly this string, so renaming it silently
            // detaches whatever a forum owner has set and splits the add-on's log history.
            if (is_object($monolog) && method_exists($monolog, 'channel'))
            {
                return $monolog->channel('sparkpost');
            }

            if (is_object($monolog) && method_exists($monolog, 'newChannel'))
            {
                return $monolog->newChannel('sparkpost');
            }

            // neither: something else answers to 'monolog', and no logger beats a fatal on boot
            return new NullLogger();
        };
	}

	/**
	 * @return void
	 */
	public static function appAdminSetup(App $app)
	{
		$container = $app->container();

		$container->factory('sparkpostmail.test', function($class, array $params, Container $c) use ($app)
		{
			/** @var class-string<\Hampel\SparkPostMail\Test\AbstractTest> $class a test under Test/, by short name */
			$class = \XF::stringToClass($class, '\%s\Test\%s');
			$class = $app->extendClass($class);

			array_unshift($params, $app);

			return $c->createObject($class, $params, true);
		}, false);
	}

	/**
	 * @param \Symfony\Component\Mailer\Transport\TransportInterface|null $transport
	 * @return void
	 */
	public static function mailerTransportSetup(Container $container, &$transport = null)
	{
		if (EmailTransport::isSparkPostEnabled())
		{
			/** @var SparkPost $api */
			$api = $container['sparkpostmail.api'];
			$transport = $api->transport();
		}
	}

	/**
	 * Declare this add-on's secrets to Hampel/AdminApi, so the rest of its settings can be
	 * reported. This is not a dependency on that add-on: an event no installed add-on defines
	 * is never fired, so on a forum without it this method is never called.
	 *
	 * The one secret is a member of somebody ELSE'S option. There is no sparkpostmailApiKey -
	 * the key, the tracking flags and test mode all live as extra members inside XenForo's own
	 * emailTransport option, which is why Option\EmailTransport exists. Core owns that option
	 * and the Admin API trusts core, so its other members are already reported; what needs
	 * declaring is the member this add-on puts there.
	 *
	 * Measured before writing this: the Admin API already withholds `apiKey` on the strength of
	 * its name alone, declared or not. That is a second layer rather than a reason to skip this
	 * one - the name rule lapses silently if the member is ever renamed, and a heuristic is not
	 * where a live sending credential should rest.
	 *
	 * sparkPostApi is claimed rather than declared secret: it overrides the API base url for a
	 * local stub in development and holds no credential, and claiming the key is what lets the
	 * API report whether it is set.
	 *
	 * @param array<string, array<string, mixed>> $declarations
	 * @return void
	 */
	public static function adminApiRedaction(array &$declarations)
	{
		$declarations['Hampel/SparkPostMail'] = [
			'options' => ['emailTransport.apiKey'],
			'config' => ['sparkPostApi' => []],
		];
	}

	/**
	 * Declares sparkpost:validate's checks to the Admin API, which runs the ones marked api and
	 * returns their outcomes. Credentials is the one left unmarked: it calls SparkPost, so over
	 * the API it is listed and skipped. Only the Admin API fires this event, so on a forum
	 * without it this never runs.
	 *
	 * @param array<string, array<string, mixed>> $validators
	 * @return void
	 */
	public static function adminApiValidate(array &$validators)
	{
		$validators['Hampel/SparkPostMail'] = [
			'class' => \Hampel\SparkPostMail\Check\HealthCheck::class,
			'checks' => [
				'transport_selection' => ['label' => 'SparkPost selected as the mail transport', 'method' => 'transportSelection', 'api' => true],
				'logger' => ['label' => 'Logger', 'method' => 'logger', 'api' => true],
				'api_client' => ['label' => 'SparkPost API client', 'method' => 'apiClient', 'api' => true],
				'transport' => ['label' => 'SparkPost mail transport', 'method' => 'transportBuilds', 'api' => true],
				'staging_table' => ['label' => 'Message event staging table', 'method' => 'stagingTable', 'api' => true],
				'cron_entries' => ['label' => 'Message event cron entries', 'method' => 'cronEntries', 'api' => true],
				'fetch_watermark' => ['label' => 'Message event fetch recency', 'method' => 'fetchWatermark', 'api' => true],
				'credentials' => ['label' => 'SparkPost accepts the API key', 'method' => 'credentials'],
			],
		];
	}
}
