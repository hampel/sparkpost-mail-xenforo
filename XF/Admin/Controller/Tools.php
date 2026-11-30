<?php namespace Hampel\SparkPostMail\XF\Admin\Controller;

use XF\Entity\User;

class Tools extends XFCP_Tools
{
	/**
	 * @return \XF\Mvc\Reply\AbstractReply
	 */
	public function actionTestSparkPostMail()
	{
		$this->setSectionContext('sparkpostmailTest');
        $this->assertAdminPermission('option');

		$messages = [];
		$results = false;
		$test = '';
		$options = [
			'email' => \XF::visitor()->email,
			'transactional' => true,
		];

		if ($this->isPost())
		{
			$test = $this->filter('test', 'str');
			$options = $this->filter('options', 'array');

			/** @var \Hampel\SparkPostMail\Test\AbstractTest|null $tester */
			$tester = $this->app->container()->create('sparkpostmail.test', $test, [$this, $options]);
			if ($tester)
			{
				$results = $tester->run();
				$messages = $tester->getMessages();
			}
			else
			{
				return $this->error(\XF::phrase('sparkpostmail_this_test_could_not_be_run'), 500);
			}
		}

		$viewParams = compact('results', 'messages', 'test', 'options');
		return $this->view('XF:Tools\TestSparkPostMail', 'sparkpostmail_tools_test_sparkpost', $viewParams);
	}

    /**
     * Core's Tools controller has no getMail(): this overrides What's New Digest's, which builds
     * its test digest. It runs only because this extension's execute_order (100) is above that
     * add-on's (10), which makes this class the outer one. Without that add-on nothing calls it.
     *
     * @param User $user
     *
     * @return \Hampel\SparkPostMail\XF\Mail\Mail
     */
    protected function getMail(User $user)
    {
        $mail = parent::getMail($user);

        // a no-op unless the message is a SparkPost one
        $mail->setTransactional(false);

        return $mail;
    }
}