<?php namespace Hampel\SparkPostMail\Finder;

use Hampel\SparkPostMail\Entity\MessageEvent;
use XF\Mvc\Entity\AbstractCollection;
use XF\Mvc\Entity\Finder;

/**
 * @method AbstractCollection<MessageEvent> fetch(?int $limit = null, ?int $offset = null)
 * @method AbstractCollection<MessageEvent> fetchDeferred(?int $limit = null, ?int $offset = null)
 * @method MessageEvent|null fetchOne(?int $offset = null)
 * @extends Finder<MessageEvent>
 */
class MessageEventFinder extends Finder
{
	/**
	 * @param int $limit
	 * @return $this
	 */
	public function unprocessed($limit = 100)
	{
		$this->where('processed', 0);
		$this->setDefaultOrder('timestamp', 'ASC');
		$this->limit($limit);

		return $this;
	}
}
