<?php namespace Hampel\SparkPostMail\Mail;

/**
 * Makes text safe to hand to SparkPost's template language.
 *
 * SparkPost runs its template language over a transmission's subject, text and html whether or
 * not the transmission carries substitution data, and there is no option to switch it off. So
 * a member who writes {{contact.name}} in a post that reaches an email - a digest, a watched
 * thread alert - either kills the send (a member or index lookup on a missing value is a
 * generation failure) or has the text silently removed (a bare {{contact}} renders empty).
 *
 * The documented way to send a literal brace is a macro that renders as one, so every run of
 * braces that could open or close a template expression is replaced with macros. Runs are
 * escaped whole rather than by replacing "{{" and "}}" in turn, because a literal brace left
 * beside an inserted macro joins it: "{{}" would become "{{ opening_double_curly() }}}", whose
 * "}}}" closes a triple. Inside an escaped run every brace is therefore covered, a lone one by
 * the single-brace macro, and the characters either side of a run are never braces.
 *
 * Runs with no doubled brace - CSS's "{}" or "}{" - cannot open an expression and are left alone.
 */
class TemplateSyntax
{
	public const MACROS = [
		'{' => '{{ opening_single_curly() }}',
		'}' => '{{ closing_single_curly() }}',
		'{{' => '{{ opening_double_curly() }}',
		'}}' => '{{ closing_double_curly() }}',
		'{{{' => '{{ opening_triple_curly() }}',
		'}}}' => '{{ closing_triple_curly() }}',
	];

	public static function escape(string $text): string
	{
		if (strpos($text, '{{') === false && strpos($text, '}}') === false)
		{
			return $text;
		}

		return preg_replace_callback('/[{}]{2,}/', function (array $run)
		{
			if (strpos($run[0], '{{') === false && strpos($run[0], '}}') === false)
			{
				return $run[0];
			}

			preg_match_all('/\{+|\}+/', $run[0], $pieces);

			return implode('', array_map([self::class, 'escapePiece'], $pieces[0]));
		}, $text);
	}

	/**
	 * One or more of the same brace, as macros: doubles, led by a triple when the count is odd
	 * and greater than one.
	 */
	protected static function escapePiece(string $piece): string
	{
		$brace = $piece[0];
		$length = strlen($piece);

		if ($length === 1)
		{
			return self::MACROS[$brace];
		}

		$lead = $length % 2 ? self::MACROS[$brace . $brace . $brace] : '';
		$doubles = intdiv($length - ($length % 2 ? 3 : 0), 2);

		return $lead . str_repeat(self::MACROS[$brace . $brace], $doubles);
	}
}
