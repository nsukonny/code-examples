<?php

declare(strict_types=1);

namespace EastProperty\Examples\CountryUrlPolicy;

use DomainException;
use InvalidArgumentException;
use RuntimeException;

final class CatalogUrls
{
	/**
	 * @param array<string, array{type: 'country'|'city'|'area', parent: ?string}> $locations
	 * @param array<string, bool> $prefixByCountry Whether the country appears in the path.
	 */
	public function __construct(private array $locations, private array $prefixByCountry)
	{
	}

	public function projectPath(string $slug, string $location, string $language = 'en'): string
	{
		return $this->path('project', $slug, $location, $language);
	}

	public function areaPath(string $location, string $language = 'en'): string
	{
		return $this->path('areas', $location, $location, $language);
	}

	private function path(string $section, string $slug, string $location, string $language): string
	{
		$country = $this->countryOf($location);
		$usePrefix = $this->prefixByCountry[$country]
			?? throw new DomainException("Missing URL policy for country: {$country}");

		$segments = $language === 'en' ? [] : [self::segment($language)];
		if ($usePrefix) {
			$segments[] = self::segment($country);
		}
		$segments[] = $section;
		$segments[] = self::segment($slug);

		return '/' . implode('/', $segments) . '/';
	}

	private function countryOf(string $location): string
	{
		$visited = [];
		while ($location !== null && isset($this->locations[$location]) && !isset($visited[$location])) {
			$visited[$location] = true;
			$term = $this->locations[$location];
			if ($term['type'] === 'country' && $term['parent'] === null) {
				return $location;
			}
			$location = $term['parent'];
		}

		throw new DomainException('The location has no valid country.');
	}

	private static function segment(string $value): string
	{
		if (!preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $value)) {
			throw new InvalidArgumentException('Invalid URL segment.');
		}

		return $value;
	}
}

function expectSame(string $expected, string $actual): void
{
	if ($expected !== $actual) {
		throw new RuntimeException("Expected {$expected}; got {$actual}.");
	}
}

function testAddingOmanKeepsExistingUrls(): void
{
	$uae = [
		'uae' => ['type' => 'country', 'parent' => null],
		'dubai-marina' => ['type' => 'area', 'parent' => 'uae'],
	];
	$before = new CatalogUrls($uae, ['uae' => false]);
	$oldProject = $before->projectPath('marina-heights', 'dubai-marina');
	$oldArea = $before->areaPath('dubai-marina', 'ru');
	expectSame('/project/marina-heights/', $oldProject);
	expectSame('/ru/areas/dubai-marina/', $oldArea);

	$locations = $uae + [
		'oman' => ['type' => 'country', 'parent' => null],
		'muscat' => ['type' => 'city', 'parent' => 'oman'],
		'al-mouj' => ['type' => 'area', 'parent' => 'oman'],
	];
	$policy = ['uae' => false, 'oman' => true];
	$after = new CatalogUrls($locations, $policy);
	expectSame($oldProject, $after->projectPath('marina-heights', 'dubai-marina'));
	expectSame($oldArea, $after->areaPath('dubai-marina', 'ru'));
	expectSame('/oman/project/al-mouj-residences/', $after->projectPath('al-mouj-residences', 'al-mouj'));

	$areaBeforeReparenting = $after->areaPath('al-mouj', 'ru');
	expectSame('/ru/oman/areas/al-mouj/', $areaBeforeReparenting);
	$locations['al-mouj']['parent'] = 'muscat';
	$withCity = new CatalogUrls($locations, $policy);
	expectSame($areaBeforeReparenting, $withCity->areaPath('al-mouj', 'ru'));
}

function testAnOrphanAreaHasNoCountry(): void
{
	$catalog = new CatalogUrls([
		'uae' => ['type' => 'country', 'parent' => null],
		'orphan' => ['type' => 'area', 'parent' => null],
	], ['uae' => false]);

	try {
		$catalog->areaPath('orphan');
	} catch (DomainException $error) {
		expectSame('The location has no valid country.', $error->getMessage());
		return;
	}

	throw new RuntimeException('An area without a country must not get a URL.');
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
	testAddingOmanKeepsExistingUrls();
	echo "PASS: UAE URLs are unchanged; Oman URLs keep their prefix after adding a city.\n";
	testAnOrphanAreaHasNoCountry();
	echo "PASS: an area without a country is rejected.\n";
}
