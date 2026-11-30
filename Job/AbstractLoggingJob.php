<?php namespace Hampel\SparkPostMail\Job;

use Hampel\SparkPostMail\Traits\ApiAwareTrait;
use Hampel\SparkPostMail\Traits\LogTrait;
use XF\App;
use XF\Job\AbstractJob;

abstract class AbstractLoggingJob extends AbstractJob
{
    use LogTrait;
    use ApiAwareTrait;

    public function __construct(App $app, $jobId, array $data = [], int $previousAttempts = 0)
    {
        parent::__construct($app, $jobId, $data, $previousAttempts);

        /** @var \Psr\Log\LoggerInterface $logger bound by Listener::appSetup(), never null */
        $logger = $app->container('sparkpostmail.log');
        /** @var \Hampel\SparkPostMail\SubContainer\SparkPost $api */
        $api = $app->container('sparkpostmail.api');

        $this->setLogger($logger);
        $this->setContext(['jobId' => $jobId, 'job' => get_class($this)]);
        $this->setApi($api);
    }
}
