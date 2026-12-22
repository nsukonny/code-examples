<?php

declare( strict_types=1 );

namespace EastProperty\Examples\BatchTranslation;

use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * Return the complete translation, caching only validated batches.
 *
 * @param array<string, string> $fields
 * @param array<string, array<string, string>> $cache
 * @param Closure(array<string, string>, string): array<string, string> $request
 *
 * @return array<string, string>
 */
function translateInBatches( array $fields, string $locale, array &$cache, Closure $request, int $batchSize = 50 ): array {
	if ( $batchSize < 1 ) {
		throw new InvalidArgumentException( 'Batch size must be positive.' );
	}

	$result = $pending = [];
	foreach ( $fields as $key => $source ) {
		if ( isset( $cache[ $locale ][ $source ] ) ) {
			$result[ $key ] = $cache[ $locale ][ $source ];
		} else {
			$pending[ $key ] = $source;
		}
	}

	foreach ( array_chunk( $pending, $batchSize, true ) as $batch ) {
		$translated = $request( $batch, $locale );
		if ( array_diff_key( $batch, $translated ) || array_diff_key( $translated, $batch ) ) {
			throw new RuntimeException( 'The provider returned unexpected or missing field keys.' );
		}

		foreach ( $translated as $text ) {
			if ( ! is_string( $text ) || trim( $text ) === '' ) {
				throw new RuntimeException( 'The provider returned an empty or invalid translation.' );
			}
		}

		foreach ( $batch as $key => $source ) {
			$result[ $key ] = $cache[ $locale ][ $source ] = $translated[ $key ];
		}
	}

	return array_replace( $fields, $result );
}

/**
 * Throw when the actual result differs from the expected result.
 */
function expectSame( mixed $expected, mixed $actual, string $message ): void {
	if ( $expected !== $actual ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Verify that a failed batch leaves the listing intact and can be retried on its own.
 */
function testRetryAfterSecondBatchFails(): void {
	$source   = [ 'pool' => 'Pool', 'gym' => 'Gym', 'parking' => 'Parking' ];
	$expected = [ 'pool' => 'Бассейн', 'gym' => 'Тренажёрный зал', 'parking' => 'Парковка' ];
	$original = [ 'amenities' => $source, 'needs_translation' => true ];
	$listing  = $original;
	$cache    = $requests = [];
	$failure  = new RuntimeException( 'Translation quota exceeded.' );

	$provider = static function ( array $batch, string $locale ) use ( &$requests, $expected, $failure ): array {
		$requests[] = [ 'locale' => $locale, 'fields' => $batch ];
		if ( count( $requests ) === 2 ) {
			throw $failure;
		}

		return array_intersect_key( $expected, $batch );
	};

	$run = static function () use ( &$listing, &$cache, $source, $provider ): void {
		$translated = translateInBatches( $source, 'ru', $cache, $provider, 2 );
		$listing    = [ 'amenities' => $translated, 'needs_translation' => false ];
	};

	$caught = null;
	try {
		$run();
	} catch ( RuntimeException $error ) {
		$caught = $error;
	}

	expectSame( $failure, $caught, 'The first run must report the provider failure.' );
	expectSame( $original, $listing, 'A partial translation must not change the listing.' );
	expectSame( [
		'ru' => [
			'Pool' => 'Бассейн',
			'Gym'  => 'Тренажёрный зал',
		],
	], $cache, 'Only the successful batch must be cached.' );

	$run();

	expectSame( [
		[ 'locale' => 'ru', 'fields' => [ 'pool' => 'Pool', 'gym' => 'Gym' ] ],
		[ 'locale' => 'ru', 'fields' => [ 'parking' => 'Parking' ] ],
		[ 'locale' => 'ru', 'fields' => [ 'parking' => 'Parking' ] ],
	], $requests, 'Retry must request only the missing batch.' );
	expectSame( [
		'amenities'         => $expected,
		'needs_translation' => false,
	], $listing, 'The complete translation must be saved after retry.' );
}

if ( PHP_SAPI === 'cli' && realpath( $_SERVER['SCRIPT_FILENAME'] ?? '' ) === __FILE__ ) {
	testRetryAfterSecondBatchFails();
	echo "PASS: a failed batch leaves the listing intact and only missing strings are retried.\n";
}
