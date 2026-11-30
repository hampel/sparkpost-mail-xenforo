<?php namespace Hampel\SparkPostMail\EmailBounce;

class ParsedMessage
{
	/** @var int when SparkPost recorded the event */
	public $date;
	/** @var string the SparkPost event type, such as bounce or list_unsubscribe */
	public $messageType;
	/** @var int when the message was injected */
	public $messageDate;
	/** @var string|null */
	public $recipient;
	/** @var int|string SparkPost's bounce class code, 0 when it sent none */
	public $bounceClass;
	/** @var string */
	public $reason;
	/** @var bool */
	public $transactional;
	/** @var string|null */
	public $campaign;
	/** @var array<string, mixed>|null the rcpt_meta this add-on attaches at send */
	public $meta;
	/** @var string */
	public $subject;
	/** @var string|null */
	public $transmissionId;

	/** @var string the whole payload, as JSON */
	public $rawMessage;

	/** @var \XF\Entity\User|null */
	public $user;

    /**
     * @return array<string, mixed>
     */
    public function toArray()
    {
        return [
            'date' => $this->date,
            'messageType' => $this->messageType,
            'messageDate' => $this->messageDate,
            'recipient' => $this->recipient,
            'bounceClass' => $this->bounceClass,
            'reason' => $this->reason,
            'transactional' => $this->transactional,
            'campaign' => $this->campaign,
            'meta' => $this->meta,
            'subject' => $this->subject,
            'transmissionId' => $this->transmissionId,
        ];
    }

	/**
	 * What the per-event log line carries, which is not toArray(): that line is written at info for
	 * every event fetched, so it leaves out the subject - in XenForo usually a thread or
	 * conversation title - and logs the member's user_id rather than the whole rcpt_meta, which
	 * any add-on can add to. A field added to this class is not logged until it is added here.
	 *
	 * @return array<string, mixed>
	 */
	public function logContext(): array
	{
		return [
			'date' => $this->date,
			'messageType' => $this->messageType,
			'messageDate' => $this->messageDate,
			'recipient' => $this->recipient,
			'user_id' => is_array($this->meta) ? ($this->meta['user_id'] ?? null) : null,
			'bounceClass' => $this->bounceClass,
			'reason' => $this->reason,
			'transactional' => $this->transactional,
			'campaign' => $this->campaign,
			'transmissionId' => $this->transmissionId,
		];
	}
}
