<?php namespace Hampel\SparkPostMail\EmailBounce;

/**
 * Reads fields out of a SparkPost message event, which arrives as decoded JSON and so promises
 * nothing about any field's type. Each reader answers null for a field that is absent or of the
 * wrong kind, so the caller decides what a missing value means rather than the payload.
 */
class Payload
{
	/**
	 * @param array<mixed> $payload
	 */
	public static function string(array $payload, string $key): ?string
	{
		$value = $payload[$key] ?? null;

		// SparkPost sends numbers as strings, and occasionally the other way round
		return is_string($value) || is_int($value) || is_float($value) ? (string) $value : null;
	}

	/**
	 * @param array<mixed> $payload
	 */
	public static function int(array $payload, string $key): ?int
	{
		$value = $payload[$key] ?? null;

		return is_numeric($value) ? (int) $value : null;
	}

	/**
	 * A flag SparkPost may send as "1", 1 or true; anything else is false, as the loose == 1 this
	 * replaced read it.
	 *
	 * @param array<mixed> $payload
	 */
	public static function flag(array $payload, string $key): bool
	{
		$value = $payload[$key] ?? null;

		return $value === true || (is_numeric($value) && $value == 1);
	}

	/**
	 * @param array<mixed> $payload
	 * @return array<string, mixed>|null
	 */
	public static function map(array $payload, string $key): ?array
	{
		$value = $payload[$key] ?? null;

		if (!is_array($value))
		{
			return null;
		}

		$map = [];

		foreach ($value AS $name => $item)
		{
			$map[(string) $name] = $item;
		}

		return $map;
	}

	/**
	 * A timestamp field as a Unix time, or null when it is absent or does not parse.
	 *
	 * @param array<mixed> $payload
	 */
	public static function time(array $payload, string $key): ?int
	{
		$value = self::string($payload, $key);

		if ($value === null)
		{
			return null;
		}

		try
		{
			return (new \DateTimeImmutable($value))->getTimestamp();
		}
		catch (\Exception)
		{
			return null;
		}
	}
}
