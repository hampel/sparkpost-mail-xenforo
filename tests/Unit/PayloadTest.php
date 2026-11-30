<?php namespace Tests\Unit;

use Hampel\SparkPostMail\EmailBounce\Payload;
use Tests\TestCase;

/**
 * The readers every payload field passes through. They replaced direct array reads, so these pin
 * that a well-formed field reads as it did and a malformed one reads as absent.
 */
class PayloadTest extends TestCase
{
	public function test_strings_and_numbers_read_as_strings_and_anything_else_as_absent(): void
	{
		$payload = ['a' => 'x', 'b' => 10, 'c' => ['x'], 'd' => null, 'e' => true];

		$this->assertSame('x', Payload::string($payload, 'a'));
		$this->assertSame('10', Payload::string($payload, 'b'));
		$this->assertNull(Payload::string($payload, 'c'));
		$this->assertNull(Payload::string($payload, 'd'));
		$this->assertNull(Payload::string($payload, 'e'));
		$this->assertNull(Payload::string($payload, 'missing'));
	}

	public function test_the_transactional_flag_reads_as_the_loose_comparison_did(): void
	{
		foreach (['1', 1, true] AS $true)
		{
			$this->assertTrue(Payload::flag(['t' => $true], 't'), var_export($true, true));
		}

		foreach (['0', 0, false, '', null, 'yes', [1]] AS $false)
		{
			$this->assertFalse(Payload::flag(['t' => $false], 't'), var_export($false, true));
		}

		$this->assertFalse(Payload::flag([], 't'));
	}

	public function test_a_time_that_does_not_parse_reads_as_absent(): void
	{
		$this->assertSame(1700000000, Payload::time(['t' => '2023-11-14T22:13:20.000Z'], 't'));
		$this->assertNull(Payload::time(['t' => 'not a date'], 't'));
		$this->assertNull(Payload::time([], 't'));
	}

	public function test_a_map_keys_by_string_and_refuses_a_scalar(): void
	{
		$this->assertSame(['user_id' => 42], Payload::map(['m' => ['user_id' => 42]], 'm'));
		$this->assertNull(Payload::map(['m' => 'x'], 'm'));
	}
}
