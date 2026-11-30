<?php namespace Tests\Unit;

use Hampel\SparkPost\Transport\Mime\SparkPostEmail;
use Hampel\SparkPost\Transport\EmailConverter;
use Hampel\SparkPost\Transmission\Transmission;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Envelope;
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

	public function test_the_failing_construct_from_production_is_escaped(): void
	{
		$this->assertSame(
			'Hello {{ opening_double_curly() }}contact.name{{ closing_double_curly() }} there',
			Transmission::escapeTemplateSyntax('Hello {{contact.name}} there')
		);
	}

	public function test_text_without_doubled_braces_is_untouched(): void
	{
		$css = "a { color: red; } .b{} .c}{ x";

		$this->assertSame($css, Transmission::escapeTemplateSyntax($css));
		$this->assertSame('plain', Transmission::escapeTemplateSyntax('plain'));
	}

	public function test_triple_braces_use_the_triple_macros(): void
	{
		$this->assertSame(
			'{{ opening_triple_curly() }}raw{{ closing_triple_curly() }}',
			Transmission::escapeTemplateSyntax('{{{raw}}}')
		);
	}

	#[DataProvider('awkwardInputs')]
	public function test_escaping_round_trips_and_leaves_no_template_syntax(string $input): void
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

	/**
	 * @return array<string, list<mixed>>
	 */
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

	/**
	 * The add-on turns on the transport's own escaping, which covers every field SparkPost has
	 * been measured to render as a template. The contact form is why the display names matter:
	 * a visitor types the name that becomes the From and Reply-To name.
	 */
	public function test_every_templated_field_is_escaped(): void
	{
		$email = (new Email())
			->from(new Address('board@example.com', 'From {{contact.name}}'))
			->to('member@example.com')
			->cc(new Address('cc@example.com', 'Cc {{contact.name}}'))
			->replyTo(new Address('visitor@example.com', 'Reply {{contact.name}}'))
			->subject('Re: {{contact.name}}')
			->text('Text {{contact.name}}')
			->html('<p>Html {{contact.name}}</p>');
		$email->getHeaders()->addTextHeader('X-Custom', 'Header {{contact.name}}');

		$content = $this->convert($email);

		$escaped = '{{ opening_double_curly() }}contact.name{{ closing_double_curly() }}';

		$this->assertSame("From $escaped", $this->digString($content, 'from', 'name'));
		$this->assertSame("Re: $escaped", $content['subject']);
		$this->assertSame("Text $escaped", $content['text']);
		$this->assertSame("<p>Html $escaped</p>", $content['html']);
		$this->assertStringContainsString("Reply $escaped", $this->digString($content, 'reply_to'));
		$this->assertStringContainsString("Cc $escaped", $this->digString($content, 'headers', 'CC'));
		$this->assertSame("Header $escaped", $this->digString($content, 'headers', 'X-Custom'));
	}

	public function test_a_stream_body_is_escaped_too(): void
	{
		$stream = fopen('php://memory', 'r+');
		$this->assertNotFalse($stream);
		fwrite($stream, 'Stream {{x}}');
		rewind($stream);

		$email = (new Email())->from('board@example.com')->to('member@example.com')->text($stream);

		$this->assertSame(
			'Stream {{ opening_double_curly() }}x{{ closing_double_curly() }}',
			$this->convert($email)['text']
		);
	}

	/**
	 * Substitution data means someone is using SparkPost templating deliberately. Escaping
	 * would turn their {{first_name}} into literal text.
	 */
	public function test_a_message_with_substitution_data_is_left_alone(): void
	{
		$email = (new SparkPostEmail())
			->from('board@example.com')->to('member@example.com')
			->subject('Hi {{first_name}}')
			->text('Hi {{first_name}}');
		$email->setSubstitutionData(['first_name' => 'Pat']);

		$content = $this->convert($email);

		$this->assertSame('Hi {{first_name}}', $content['subject']);
		$this->assertSame('Hi {{first_name}}', $content['text']);
	}

	public function test_a_message_without_substitution_data_is_escaped_even_as_a_sparkpost_email(): void
	{
		$email = (new SparkPostEmail())->from('board@example.com')->to('member@example.com')->text('{{x}}');

		$this->assertSame(
			'{{ opening_double_curly() }}x{{ closing_double_curly() }}',
			$this->convert($email)['text']
		);
	}

	/**
	 * The transmission content, from the converter the add-on's transport is built with.
	 *
	 * @return array<string, mixed>
	 */
	protected function convert(Email $email): array
	{
		$envelope = new Envelope(new Address('board@example.com'), [new Address('member@example.com')]);

		$payload = TestModeSinkTest::converterOf($this->transport())->convert($email, $envelope)->toArray();

		$content = [];
		foreach ($this->digArray($payload, 'content') AS $key => $value)
		{
			$content[(string) $key] = $value;
		}

		return $content;
	}

	protected function transport(): \Hampel\SparkPost\Transport\SparkPostTransport
	{
		$this->setOptions(['emailTransport' => [
			'emailTransport' => 'sparkpost',
			'apiKey' => 'test-key',
			'testMode' => false,
			'clickTracking' => false,
			'openTracking' => false,
		]]);

		return (new \Hampel\SparkPostMail\SubContainer\SparkPost($this->app()->container(), $this->app()))->transport();
	}

	/** What SparkPost does with the macros, for the round trip. */
	protected function render(string $escaped): string
	{
		return strtr($escaped, array_flip(self::MACROS));
	}
}
