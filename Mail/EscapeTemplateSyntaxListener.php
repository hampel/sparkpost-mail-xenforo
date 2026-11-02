<?php namespace Hampel\SparkPostMail\Mail;

use Hampel\SparkPost\Transmission\Transmission;
use Hampel\SparkPost\Transport\Mime\SparkPostEmail;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Email;

/**
 * Escapes SparkPost template syntax in every message this add-on's transport sends.
 *
 * It is registered on the SparkPost transport only, so mail through any other transport is
 * untouched, and Symfony dispatches it on a clone of the message, so the caller's copy is too.
 *
 * Everything is escaped, not just member content: XenForo's own templates never use SparkPost
 * syntax, so nothing is lost. The exception is a message that carries substitution data, which
 * means someone is using SparkPost templating on purpose - this add-on never sets any, but
 * another add-on can, through SparkPostEmail - and escaping would break exactly that.
 *
 * The escaping is hampel/sparkpost's: every run of braces holding "{{" or "}}" becomes
 * SparkPost's brace macros, replaced whole so a leftover brace cannot join a macro.
 */
class EscapeTemplateSyntaxListener implements EventSubscriberInterface
{
	public function onMessage(MessageEvent $event): void
	{
		$message = $event->getMessage();

		if (!$message instanceof Email)
		{
			return;
		}

		if ($message instanceof SparkPostEmail && $message->getSubstitutionData() !== [])
		{
			return;
		}

		$subject = $message->getSubject();
		if ($subject !== null)
		{
			$message->subject(Transmission::escapeTemplateSyntax($subject));
		}

		$text = self::contents($message->getTextBody());
		if ($text !== null)
		{
			$message->text(Transmission::escapeTemplateSyntax($text), $message->getTextCharset() ?? 'utf-8');
		}

		$html = self::contents($message->getHtmlBody());
		if ($html !== null)
		{
			$message->html(Transmission::escapeTemplateSyntax($html), $message->getHtmlCharset() ?? 'utf-8');
		}
	}

	/**
	 * Symfony allows a body to be a stream; XenForo always sets a string, but a stream must not
	 * slip through unescaped.
	 */
	protected static function contents($body): ?string
	{
		if (is_resource($body))
		{
			if (stream_get_meta_data($body)['seekable'])
			{
				rewind($body);
			}

			return stream_get_contents($body);
		}

		return $body;
	}

	public static function getSubscribedEvents(): array
	{
		return [
			MessageEvent::class => 'onMessage',
		];
	}
}
