<?php namespace Hampel\SparkPostMail\Service;

use Hampel\SparkPost\MessageEvent\BounceClass;
use Hampel\SparkPost\MessageEvent\BounceClassification;
use Hampel\SparkPostMail\EmailBounce\ParsedMessage;
use Hampel\SparkPostMail\EmailBounce\Payload;
use Hampel\SparkPostMail\Entity\MessageEvent;
use Hampel\SparkPostMail\Repository\MessageEventRepository;
use Hampel\SparkPostMail\Traits\LogTrait;
use XF\Mvc\Entity\ArrayCollection;
use XF\Service\AbstractService;
use XF\Service\User\EmailStopService;

class MessageEventService extends AbstractService
{
    use LogTrait;

    /** @var ArrayCollection<MessageEvent> */
    protected ArrayCollection $events;

    /**
     * @var int|float seconds; 0 means no limit
     */
    protected $timeLimit = 0;


    /**
     * @return void
     */
    protected function setup()
    {
        /** @var \Psr\Log\LoggerInterface $logger bound by Listener::appSetup(), never null */
        $logger = $this->app->container('sparkpostmail.log');
        $this->setLogger($logger);
        $this->setContext(['service' => MessageEventService::class]);
    }

    /**
     * @param ArrayCollection<MessageEvent> $events
     * @return void
     */
    public function setEvents(ArrayCollection $events)
    {
        $this->events = $events;
    }

    /**
     * @param int|float $timeLimit
     * @return void
     */
    public function setTimeLimit($timeLimit)
    {
        $this->timeLimit = $timeLimit;
    }

    public function processEvents() : int
    {
        $start = microtime(true);
        $count = 0;

        foreach ($this->events as $event)
        {
            $this->parseEvent($event);

            $count++;

            $event->processed = true;
            $event->save();

            if (microtime(true) - $start >= $this->timeLimit) break;
        }

        return $count;
    }

    /**
     * @return \XF\Entity\EmailBounceLog
     */
    public function parseEvent(MessageEvent $event)
    {
        $payload = $event->payload ?? [];

        $parsed = new ParsedMessage();
        $parsed->date = $event->timestamp;
        $parsed->messageType = $event->type;
        $parsed->messageDate = Payload::time($payload, 'injection_time') ?? 0;
        $parsed->recipient = Payload::string($payload, 'rcpt_to');
        $parsed->bounceClass = Payload::string($payload, 'bounce_class') ?? 0;
        $parsed->reason = Payload::string($payload, 'reason') ?? '';
        $parsed->transactional = Payload::flag($payload, 'transactional');
        $parsed->campaign = Payload::string($payload, 'campaign_id');
        $parsed->meta = Payload::map($payload, 'rcpt_meta');
        $parsed->subject = Payload::string($payload, 'subject') ?? '';
        $parsed->transmissionId = Payload::string($payload, 'transmission_id');

        $this->debug("Message event", $parsed->logContext());

        // partial output covers bad UTF-8; false is left only for a payload nested past the depth
        // limit, which is still worth a bounce-log row
        $parsed->rawMessage = json_encode($payload, JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '';

        if (isset($parsed->recipient))
        {
            $parsed->user = $this->app->em()->findOne('XF:User', ['email' => $parsed->recipient]);
        }
        else
        {
            $parsed->user = null;
        }

        return $this->processEvent($parsed);
    }

    /**
     * @return \XF\Entity\EmailBounceLog
     */
    public function processEvent(ParsedMessage $event)
    {
        $action = null;

        if ($event->messageType === 'generation_failure')
        {
            // before the member lookup matters: the failure is ours, not the recipient's, and is
            // worth reporting whether or not the address belongs to a member
            $action = $this->processGenerationFailure($event);
        }
        else if (isset($event->user))
        {
            switch ($event->messageType)
            {
                case 'bounce':
                case 'policy_rejection':
                case 'out_of_band':
                case 'generation_rejection':
                    $action = $this->processBounce($event);
                    // bounce
                    break;
                case 'spam_complaint':
                    $action = $this->processSpamComplaint($event);
                    break;
                case 'list_unsubscribe':
                case 'link_unsubscribe':
                    $action = $this->processUnsubscribe($event);
                    // unsubscribe
                    break;
                case 'delivery':
                case 'injection':
                case 'delay':
                case 'open':
                case 'initial_open':
                case 'click':
                    // ignore ... shouldn't be getting these anyway!
                    $action = 'ignore';
                    break;
                default:
                    // shouldn't get here
                    $action = 'unknown';
                    break;
            }
        }
        else
        {
            $this->debug("No user found for recipient - ignoring message event", ['recipient' => $event->recipient]);
        }

        return $this->logBounceMessage($action, $event);
    }

    /**
     * @return string the action taken
     */
    public function processBounce(ParsedMessage $event)
    {
        /** @var \XF\SubContainer\Bounce $bounce */
        $bounce = $this->app->get('bounce');
        $processor = $bounce->processor();

        $user = $event->user;
        if (!$user)
        {
            // processEvent() routes only members here; a direct call with none takes no action
            return '';
        }
        $user_id = $user->user_id;
        $bounceDate = $event->date;
        $bounceClass = $event->bounceClass;

        // SparkPost sends bounce_class as a string, and may add codes we do not know about yet
        $class = BounceClass::tryFrom((int) $bounceClass);

        if ($class === null)
        {
            return 'unknown';
        }

        $type = match ($class->classification())
        {
            BounceClassification::Hard => 'hard',
            BounceClassification::Soft => 'soft',
            BounceClassification::Block => 'block',
            // treat admin failures as hard bounces
            BounceClassification::Admin => 'hard',
            // Informational is not a delivery failure - an auto-reply or an opt-in, both of
            // which reached the recipient. Acting on either would stop mail for someone whose
            // address works. Logged as 'unknown' so it is still visible in the bounce log.
            BounceClassification::Informational => null,
            BounceClassification::Undetermined => null,
            default => $this->unmappedClassification($class),
        };

        if ($type === null)
        {
            return 'unknown';
        }

        $this->info("Processing bounce", compact('user_id', 'type', 'bounceClass', 'bounceDate'));

        if ($type == 'block')
        {
            return $this->processBlock($event);
        }

        // core answers 'hard', 'soft' or 'soft_hard', or throws for a type it does not know
        $action = $processor->takeBounceAction($user, $type, $bounceDate);

        return is_string($action) ? $action : 'unknown';
    }

    /**
     * A classification this add-on has no mapping for.
     *
     * The match above used to be exhaustive, which made a classification the package added later
     * an UnhandledMatchError inside ProcessMessageEventsJob rather than a compile-time complaint -
     * and hampel/sparkpost adds enum cases in a MINOR version, so one arrives through an ordinary
     * composer update. Taking no action is the safe answer: an unrecognised
     * classification is not evidence that the recipient's address is bad, and stopping their mail
     * on a guess is the one outcome that cannot be undone from here.
     *
     * It logs at warning rather than staying silent because the mapping needs a decision, and
     * nothing else will say so - BounceClassificationTest's coverage check should have caught it
     * at CI first, but that only fires once someone takes the bump.
     */
    protected function unmappedClassification(BounceClass $class): ?string
    {
        $this->warning("Unmapped SparkPost bounce classification - taking no action", [
            'bounce_class' => $class->value,
            'classification' => $class->classification()->value,
        ]);

        return null;
    }

    /**
     * @return string
     */
    public function processBlock(ParsedMessage $event)
    {
        // nothing to do for now
        return 'block';
    }

    /**
     * @return string
     */
    public function processUnsubscribe(ParsedMessage $event)
    {
        $user = $event->user;
        if (!$user)
        {
            // processEvent() routes only members here; a direct call with none takes no action
            return '';
        }
        $user_id = $user->user_id;
        $bounceDate = $event->date;
        $bounceClass = $event->bounceClass;
        $campaign = $event->campaign;

        /** @var EmailStopService $emailStopper */
        $emailStopper = $this->app->service(EmailStopService::class, $user);

        $stopped = false;

        if ($event->transactional)
        {
            $this->info("Processing transactional unsubscribe", compact('user_id', 'campaign', 'bounceClass', 'bounceDate'));

            $transactionalStopMap = [
                'conversation' => 'conversations',
                'watched_forum' => 'forum',
                'watched_thread' => 'thread',
                'xfmg_watched_album' => 'xfmg_album',
                'xfmg_watched_category' => 'xfmg_category',
                'xfmg_watched_media' => 'xfmg_media',
                'xfrm_watched_category' => 'resource_category',
                'xfrm_watched_resource' => 'resource',
            ];

            // check our campaign to see if it matches any of our content types
            if (!empty($event->campaign))
            {
                foreach ($transactionalStopMap as $content => $stop)
                {
                    if (substr($event->campaign, 0, strlen($content)) == $content)
                    {
                        $emailStopper->stop($stop);

                        $stopped = true;
                        break; // stop looking - we found what we were looking for
                    }
                }
            }

            if (!$stopped)
            {
                // didn't find anything content-specific, stop everything just in case
                // note that we can't really continue interacting with this user's account if they don't want transactional emails, so just disable everything
                // SparkPost should have added them to the transactional stop list anyway - but this way we won't even try to send them emails of any kind

                $emailStopper->stopAll();
            }
        }
        else
        {
            $this->info("Processing non-transactional unsubscribe", compact('user_id', 'campaign', 'bounceClass', 'bounceDate'));

            $nonTransactionalStopMap = [
                'prepared_email' => 'list', // UserEmail and Welcome emails both used "prepared_email" template
            ];

            $this->app->fire('sparkpostmail_non_transactional_stop_map', [&$nonTransactionalStopMap]);

            // check our campaign to see if it matches any of our content types
            if (!empty($event->campaign))
            {
                foreach ($nonTransactionalStopMap as $content => $stop)
                {
                    if (substr($event->campaign, 0, strlen($content)) == $content)
                    {
                        $emailStopper->stop($stop);

                        $stopped = true;
                        break; // stop looking - we found what we were looking for
                    }
                }
            }

            if (!$stopped)
            {
                // didn't find anything that matches - unsubscribe from all non-transactional emails, just in case
                //
                // no need to unsubscribe from transactional emails - just stop mailing lists any any other
                // non-transaction emails we send

                $this->stopAllNonTransactional($emailStopper);
            }
        }

        return 'unsubscribe';
    }

    /**
     * A recipient marked one of our emails as spam.
     *
     * This used to go through processBounce(), which took no action: a complaint carries no
     * bounce_class, so it parsed as 0, which is no BounceClass case, and the event was logged as
     * 'unknown' with nothing done. SparkPost suppresses the address on its side, so the member
     * stopped getting mail while the forum kept trying to send it.
     *
     * The answer is to stop non-transactional mail only, whichever kind of email was complained
     * about. A complaint is a blunt instrument - often "I don't want this newsletter" - and
     * stopping transactional mail too would cut the member off from password resets and their
     * own watched content on one click. The transactional flag is deliberately not consulted:
     * SparkPost marks a complaint about a digest the same way it marks one about a reply alert.
     *
     * Whether a complaint should do more than this is an open question - see CLAUDE.md.
     *
     * @return string
     */
    public function processSpamComplaint(ParsedMessage $event)
    {
        $user = $event->user;
        if (!$user)
        {
            // processEvent() routes only members here; a direct call with none takes no action
            return '';
        }
        $user_id = $user->user_id;
        $campaign = $event->campaign;
        $transactional = $event->transactional;
        $bounceDate = $event->date;

        $this->info("Processing spam complaint", compact('user_id', 'campaign', 'transactional', 'bounceDate'));

        /** @var EmailStopService $emailStopper */
        $emailStopper = $this->app->service(EmailStopService::class, $user);

        $this->stopAllNonTransactional($emailStopper);

        return 'unsubscribe';
    }

    /**
     * SparkPost accepted a transmission and then could not render it, so the email was never sent.
     *
     * Nothing is done to the member: the recipient did nothing wrong, and this is not a bounce, so
     * it must not reach processBounce() the way generation_rejection does. It is logged at warning
     * because nothing else will say so - until 5.1.1 the type was not even fetched, and the only
     * way anyone learned of a failed send was by reading SparkPost's dashboard.
     *
     * The usual cause is template syntax in the body. SparkPost runs its template language over
     * inline content whether or not substitution data is sent, so member content that reaches an
     * email - a post quoted in a digest or a notification - can contain something it tries to
     * evaluate. The reason SparkPost gives names the line and the construct.
     *
     * The recipient's address is deliberately not in the log line; user_id identifies the member,
     * and the bounce log row carries the address for anyone who needs it.
     *
     * @return string
     */
    public function processGenerationFailure(ParsedMessage $event)
    {
        $this->warning("SparkPost could not generate a message - it was not sent", [
            'user_id' => isset($event->user) ? $event->user->user_id : null,
            'campaign' => $event->campaign,
            'transactional' => $event->transactional,
            'transmission_id' => $event->transmissionId,
            'reason' => $event->reason,
        ]);

        return 'ignore';
    }

    /**
     * @return void
     */
    public function stopAllNonTransactional(EmailStopService $emailStopper)
    {
        // mailing lists are non-transactional - stop them
        $emailStopper->stopMailingList();

        // other addons which send their own non-transactional emails can over-ride this function to also stop their
        // own emails
    }

    /**
     * @param string|null $action
     * @return \XF\Entity\EmailBounceLog
     */
    public function logBounceMessage($action, ParsedMessage $event)
    {
        /** @var MessageEventRepository $repo */
        $repo = $this->app->repository(MessageEventRepository::class);

        return $repo->logBounceMessage(
            $event->messageDate,
            $event->messageType,
            $action ?: '',
            isset($event->user) ? $event->user->user_id : null,
            $event->recipient,
            substr($event->rawMessage, 0, 1024 * 1024), // limit logging to 1MB to prevent potential insert issues
            $event->bounceClass,
            $event->reason
        );
    }

}
