<?php namespace Hampel\SparkPostMail\Test;

use Hampel\SparkPost\Exception\ApiException;
use XF\App;
use XF\Admin\Controller\AbstractController;

abstract class AbstractTest
{
	/**
	 * @var App
	 */
	protected $app;
	/**
	 * @var AbstractController
	 */
	protected $controller;
	/**
	 * @var array<string, mixed>
	 */
	protected $data;
	/**
	 * @var array<string, mixed>
	 */
	protected $defaultData = [];
	/**
	 * @var list<array{type: string, message: mixed}>
	 */
	protected $messages = [];

	/**
	 * @return mixed truthy when the test passed; the template only tests it
	 */
	abstract public function run();

	/**
	 * @param array<string, mixed> $data
	 */
	public function __construct(App $app, AbstractController $controller, array $data = [])
	{
		$this->app = $app;
		$this->controller = $controller;
		$this->data = $this->setupData($data);
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	protected function setupData(array $data)
	{
		return array_merge($this->defaultData, $data);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getData()
	{
		return $this->data;
	}

	/**
	 * @return list<array{type: string, message: mixed}>
	 */
	public function getMessages()
	{
		return $this->messages;
	}

	/**
	 * @return array<int, array{type: string, message: mixed}>
	 */
	public function getErrorMessages()
	{
		return array_filter($this->messages, function($value) {
			return $value['type'] == 'error';
		});
	}

	/**
	 * @return array<int, array{type: string, message: mixed}>
	 */
	public function getSuccessMessages()
	{
		return array_filter($this->messages, function($value) {
			return $value['type'] == 'success';
		});
	}

	/**
	 * @param string $name
	 * @return bool
	 */
	protected function getCheckbox($name)
	{
		return isset($this->data[$name]) && $this->data[$name] == "1";
	}

	/**
	 * @param string $type 'error' or 'success'
	 * @param string|\XF\Phrase $message
	 * @return void
	 */
	protected function message($type, $message)
	{
		$this->messages[] = compact('type', 'message');
	}

	/**
	 * @param string|\XF\Phrase $message
	 * @return void
	 */
	protected function errorMessage($message)
	{
		$this->message('error', $message);
	}

	/**
	 * @param string|\XF\Phrase $message
	 * @return void
	 */
	protected function successMessage($message)
	{
		$this->message('success', $message);
	}

	/**
	 * @return void
	 */
	protected function processException(\Exception $e)
	{
		$sparkpostMessage = null;
		$sparkpostDescription = null;
		$sparkpostCode = $e->getCode();

		// SparkPostTransport wraps the package's own exception as the previous one, so the
		// decoded errors array is available directly. Before 5.0.0 this had to parse it back out
		// of the exception message, which is the sort of coupling that dies silently.
		$previous = $e->getPrevious();

		if ($previous instanceof ApiException && isset($previous->errors[0]))
		{
			$error = $previous->errors[0];

			$sparkpostMessage = $error['message'] ?? '';
			$sparkpostDescription = $error['description'] ?? '';
			$sparkpostCode = $error['code'] ?? $previous->statusCode;
		}

		$this->errorMessage(\XF::phrase('sparkpostmail_sending_failed', [
			'error' => $e->getMessage(),
			'message' => $sparkpostMessage,
			'description' => $sparkpostDescription,
			'code' => $sparkpostCode
		]));
	}
}