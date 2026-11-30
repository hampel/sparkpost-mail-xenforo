<?php namespace Hampel\SparkPostMail\Repository;

use Hampel\SparkPostMail\EmailBounce\Payload;
use Hampel\SparkPostMail\Entity\MessageEvent;
use Hampel\SparkPostMail\Finder\MessageEventFinder;
use XF\Entity\EmailBounceLog;
use XF\Mvc\Entity\ArrayCollection;
use XF\Mvc\Entity\Repository;

class MessageEventRepository extends Repository
{
	/**
	 * @param array<string, mixed> $event a message event as the API returns it
	 */
	public function storeMessageEvent(array $event) : ?MessageEvent
	{
		// an empty value fails the entity's required check, so a malformed event is not stored
		$eventId = Payload::string($event, 'event_id') ?? '';

		$entity = $this->finder(MessageEventFinder::class)->where('event_id', $eventId)->fetchOne();

		if (!$entity)
		{
			// didn't find an existing entity - create a new one
			$entity = $this->em->create(MessageEvent::class);
			$entity->event_id = $eventId;
		}

		$entity->type = Payload::string($event, 'type') ?? '';
		$entity->recipient = Payload::string($event, 'rcpt_to') ?? '';
		$entity->timestamp = Payload::time($event, 'timestamp') ?? \XF::$time;
		$entity->payload = $event;

		if ($entity->save(false))
		{
			return $entity;
		}
		else
		{
			return null;
		}
	}

	/**
	 * @return ArrayCollection<MessageEvent>
	 */
	public function getUnprocessedMessageEvents(int $limit = 100) : ArrayCollection
	{
		$events = $this->finder(MessageEventFinder::class)->unprocessed($limit)->fetch();

		// fetch() is declared to return any collection; it builds an ArrayCollection today, and
		// this keeps the declared return type true if that ever changes
		return $events instanceof ArrayCollection ? $events : new ArrayCollection($events->toArray());
	}

	public function pruneMessageEvents(int $days = 28) : int
	{
    	$timestamp = $this->daysAgo($days);

		// the adapter answers the affected row count
		$deleted = $this->db()->delete('xf_sparkpost_mail_message_event', 'timestamp < ? AND processed = 1', $timestamp);

		return is_numeric($deleted) ? (int) $deleted : 0;
	}

	/**
	 * @return array<mixed>|null
	 */
	public function getMessageEventDataFromCache()
	{
		$data = $this->app()->simpleCache()->getSet('Hampel/SparkPostMail')->getValue('message-event');

		return is_array($data) ? $data : null;
	}

	/**
	 * @param array<string, mixed> $data
	 * @return void
	 */
	public function setMessageEventDataToCache($data)
	{
		$this->app()->simpleCache()->getSet('Hampel/SparkPostMail')->setValue('message-event', $data);
	}

	/**
	 * @return void
	 */
	public function resetMessageEventCache()
	{
		$this->setMessageEventDataToCache([]);
	}

	/**
	 * @param int $last_run
	 * @param int $run_count
	 * @param float|int $run_time
	 * @return void
	 */
	public function setMessageEventCache($last_run, $run_count, $run_time)
	{
		$this->setMessageEventDataToCache(compact('last_run', 'run_count', 'run_time'));
	}

	/**
	 * @return int|null
	 */
	public function getLastRun()
	{
		$me = $this->getMessageEventDataFromCache();
		return is_array($me) ? Payload::int($me, 'last_run') : null;
	}

	protected function daysAgo(int $days) : int
	{
		// XenForo forces UTC at startup, so plain arithmetic is exact here
		return \XF::$time - ($days * 86400);
	}

    /**
     * @param int $email_date
     * @param string $message_type
     * @param string $action_taken
     * @param int|null $user_id
     * @param string|null $recipient
     * @param string $raw_message
     * @param int|string $status_code SparkPost's bounce class, stored in a string column
     * @param string $diagnostic_info
     */
    public function logBounceMessage($email_date, $message_type, $action_taken, $user_id, $recipient, $raw_message, $status_code, $diagnostic_info) : EmailBounceLog
    {
        $bounce = $this->em->create(EmailBounceLog::class);
        $bounce->bulkSet(compact('email_date', 'message_type', 'action_taken', 'user_id', 'recipient', 'raw_message', 'status_code', 'diagnostic_info'));
        $bounce->save();

        return $bounce;
    }
}
