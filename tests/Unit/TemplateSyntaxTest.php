<?php namespace Tests\Unit;

use Hampel\SparkPost\Transport\Mime\SparkPostEmail;
use Hampel\SparkPostMail\Mail\EscapeTemplateSyntaxListener;
use Hampel\SparkPost\Transmission\Transmission;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * SparkPost evaluates template syntax in every transmission. Measured through its content
 * previewer on 2026-11-01 with empty substitution data: {{contact}} and {{each contact}} render
 * as nothing, {{contact.name}} and {{contact[0]}} fail with "substitution value 'contact' did
 * not exist or was null" - the generation failure production saw - and
 * {{ opening_double_curly() }}contact.name{{ closing_double_curly() }} renders the literal text.
 *
 * Nothing here can call SparkPost, so the properties asserted are the two that make the output
 * safe given the macros render as documented: it decodes back to the input exactly, and once
 * the macros are taken out no brace sequence is left that could open or close an expression.
 */
class TemplateSyntaxTest extends TestCase
{
	/**
	 * SparkPost's brace macros and what each renders as, from its template documentation and
	 * measured through the previewer on 2026-11-02. Written out here rather than read from the
	 * package, so the test checks the package's output against SparkPost and not against itself.
	 */
	protected const MACROS = [
		'{' => '{{ opening_single_curly() }}',
		'}' => '{{ closing_single_curly() }}',
		'{{' => '{{ opening_double_curly() }}',
		'}}' => '{{ closing_double_curly() }}',
		'{{{' => '{{ opening_triple_curly() }}',
		'}}}' => '{{ closing_triple_curly() }}',
	];

	public function test_the_failing_construct_from_production_is_escaped()
	{
		$this->assertSame(
			'Hello {{ opening_double_curly() }}contact.name{{ closing_double_curly() }} there',
			Transmission::escapeTemplateSyntax('Hello {{contact.name}} there')
		);
	}

	public function test_text_without_doubled_braces_is_untouched()
	{
		$css = "a { color: red; } .b{} .c}{ x";

		$this->assertSame($css, Transmission::escapeTemplateSyntax($css));
		$this->assertSame('plain', Transmission::escapeTemplateSyntax('plain'));
	}

	public function test_triple_braces_use_the_triple_macros()
	{
		$this->assertSame(
			'{{ opening_triple_curly() }}raw{{ closing_triple_curly() }}',
			Transmission::escapeTemplateSyntax('{{{raw}}}')
		);
	}

	#[DataProvider('awkwardInputs')]
	public function test_escaping_round_trips_and_leaves_no_template_syntax(string $input)
	{
		$escaped = Transmission::escapeTemplateSyntax($input);

		$this->assertSame($input, $this->render($escaped), 'the macros must render back to the input');

		$stripped = str_replace(self::MACROS, "\0", $escaped);

		$this->assertStringNotContainsString('{{', $stripped, 'an opening sequence survived');
		$this->assertStringNotContainsString('}}', $stripped, 'a closing sequence survived');
		$this->assertDoesNotMatchRegularExpression(
			'/[{}]\x00|\x00[{}]/',
			$stripped,
			'a literal brace beside a macro joins it into a triple'
		);
	}

	public static function awkwardInputs(): array
	{
		return [
			'production'          => ['Hello {{contact.name}} there'],
			'bare'                => ['{{contact}}'],
			'each'                => ['{{each contact}}x{{end}}'],
			'index'               => ['{{contact[0]}}'],
			'triple'              => ['{{{contact}}}'],
			'four'                => ['{{{{x}}}}'],
			'five'                => ['{{{{{x}}}}}'],
			'open then close'     => ['{{}'],
			'close after single'  => ['{}}'],
			'mixed run'           => ['x{{}}{y}}}{{{z'],
			'closing only'        => ['@media(x){.a{color:red}}'],
			'unbalanced'          => ['{{ never closed'],
			'adjacent'            => ['{{a}}{{b}}'],
		];
	}

	public function test_the_listener_escapes_subject_text_and_html_and_keeps_the_charset()
	{
		$email = (new Email())
			->from('board@example.com')->to('member@example.com')
			->subject('Re: {{contact.name}}')
			->text('Text {{contact.name}}', 'iso-8859-1')
			->html('<p>Html {{contact.name}}</p>');

		$this->sendThroughListener($email);

		$escaped = '{{ opening_double_curly() }}contact.name{{ closing_double_curly() }}';

		$this->assertSame("Re: $escaped", $email->getSubject());
		$this->assertSame("Text $escaped", $email->getTextBody());
		$this->assertSame("<p>Html $escaped</p>", $email->getHtmlBody());
		$this->assertSame('iso-8859-1', $email->getTextCharset());
	}

	public function test_a_stream_body_is_escaped_too()
	{
		$stream = fopen('php://memory', 'r+');
		fwrite($stream, 'Stream {{x}}');

		$email = (new Email())->from('board@example.com')->to('member@example.com')->text($stream);

		$this->sendThroughListener($email);

		$this->assertSame(
			'Stream {{ opening_double_curly() }}x{{ closing_double_curly() }}',
			$email->getTextBody()
		);
	}

	/**
	 * Substitution data means someone is using SparkPost templating deliberately. Escaping
	 * would turn their {{first_name}} into literal text.
	 */
	public function test_a_message_with_substitution_data_is_left_alone()
	{
		$email = (new SparkPostEmail())
			->from('board@example.com')->to('member@example.com')
			->subject('Hi {{first_name}}')
			->text('Hi {{first_name}}');
		$email->setSubstitutionData(['first_name' => 'Pat']);

		$this->sendThroughListener($email);

		$this->assertSame('Hi {{first_name}}', $email->getSubject());
		$this->assertSame('Hi {{first_name}}', $email->getTextBody());
	}

	public function test_a_message_without_substitution_data_is_escaped_even_as_a_sparkpost_email()
	{
		$email = (new SparkPostEmail())->from('board@example.com')->to('member@example.com')->text('{{x}}');

		$this->sendThroughListener($email);

		$this->assertSame('{{ opening_double_curly() }}x{{ closing_double_curly() }}', $email->getTextBody());
	}

	protected function sendThroughListener(Email $email): void
	{
		$envelope = new Envelope(new Address('board@example.com'), [new Address('member@example.com')]);

		(new EscapeTemplateSyntaxListener())->onMessage(
			new MessageEvent($email, $envelope, 'sparkpost+api://api.sparkpost.com')
		);
	}

	/** What SparkPost does with the macros, for the round trip. */
	protected function render(string $escaped): string
	{
		return strtr($escaped, array_flip(self::MACROS));
	}
}
