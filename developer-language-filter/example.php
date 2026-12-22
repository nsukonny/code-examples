<?php

declare(strict_types=1);

namespace EastProperty\Examples\DeveloperLanguageFilter;

use PDO;
use RuntimeException;

/**
 * Return one option per published developer with a matching listing.
 *
 * @return list<array{id: int, label: string}>
 */
function developerOptions(PDO $db, string $locale, string $listingType): array
{
	$query = $db->prepare(<<<'SQL'
		SELECT d.id, COALESCE(t.label, d.name) AS label
		FROM (
			SELECT DISTINCT p.developer_id
			FROM listings AS l
			JOIN projects AS p ON p.id = l.project_id AND p.status = 'published'
			WHERE l.locale = :listing_locale
			  AND l.listing_type = :listing_type
			  AND l.status = 'published'
		) AS matching_developers
		JOIN developers AS d ON d.id = matching_developers.developer_id AND d.status = 'published'
		LEFT JOIN developer_translations AS t ON t.developer_id = d.id
			AND t.locale = :label_locale AND t.status = 'published'
		ORDER BY label, d.id
		SQL);

	$query->execute([
		'listing_locale' => $locale,
		'listing_type' => $listingType,
		'label_locale' => $locale,
	]);

	return $query->fetchAll(PDO::FETCH_ASSOC);
}

/** Build an isolated catalog with synthetic data. */
function createTestCatalog(): PDO
{
	$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$db->exec(<<<'SQL'
		PRAGMA foreign_keys = ON;

		CREATE TABLE developers (
			id INTEGER PRIMARY KEY,
			name TEXT NOT NULL,
			status TEXT NOT NULL
		);
		CREATE TABLE developer_translations (
			developer_id INTEGER NOT NULL REFERENCES developers(id),
			locale TEXT NOT NULL,
			label TEXT NOT NULL,
			status TEXT NOT NULL,
			PRIMARY KEY (developer_id, locale)
		);
		CREATE TABLE projects (
			id INTEGER PRIMARY KEY,
			developer_id INTEGER NOT NULL REFERENCES developers(id),
			locale TEXT NOT NULL,
			status TEXT NOT NULL
		);
		CREATE TABLE listings (
			id INTEGER PRIMARY KEY,
			project_id INTEGER NOT NULL REFERENCES projects(id),
			locale TEXT NOT NULL,
			listing_type TEXT NOT NULL,
			status TEXT NOT NULL
		);

		INSERT INTO developers VALUES
			(1, 'Marina Group', 'published'),
			(2, 'Bay Homes', 'published'),
			(3, 'Cedar Projects', 'published'),
			(4, 'English Only', 'published'),
			(5, 'Off Plan Only', 'published'),
			(6, 'Draft Listing Only', 'published'),
			(7, 'Draft Project Only', 'published'),
			(8, 'Draft Developer', 'draft');
		INSERT INTO developer_translations VALUES
			(1, 'ru', 'Марина Групп', 'published'),
			(2, 'ru', 'Бэй Хоумс', 'draft');
		INSERT INTO projects VALUES
			(10, 1, 'en', 'published'), (11, 1, 'ru', 'published'),
			(20, 2, 'en', 'published'), (30, 3, 'ru', 'published'),
			(40, 4, 'en', 'published'), (50, 5, 'ru', 'published'),
			(60, 6, 'ru', 'published'), (70, 7, 'ru', 'draft'),
			(80, 8, 'ru', 'published');
		INSERT INTO listings VALUES
			(100, 10, 'ru', 'secondary', 'published'),
			(101, 10, 'ru', 'secondary', 'published'),
			(102, 11, 'ru', 'secondary', 'published'),
			(103, 10, 'en', 'secondary', 'published'),
			(200, 20, 'ru', 'secondary', 'published'),
			(300, 30, 'ru', 'secondary', 'published'),
			(400, 40, 'en', 'secondary', 'published'),
			(500, 50, 'ru', 'off-plan', 'published'),
			(600, 60, 'ru', 'secondary', 'draft'),
			(700, 70, 'ru', 'secondary', 'published'),
			(800, 80, 'ru', 'secondary', 'published');
		SQL);

	return $db;
}

function expectOptions(array $expected, array $actual): void
{
	if ($actual !== $expected) {
		throw new RuntimeException('Unexpected filter options: ' . var_export($actual, true));
	}
}

function testLanguageScopeAndDeduplication(): void
{
	$db = createTestCatalog();
	expectOptions([
		['id' => 2, 'label' => 'Bay Homes'],
		['id' => 3, 'label' => 'Cedar Projects'],
		['id' => 1, 'label' => 'Марина Групп'],
	], developerOptions($db, 'ru', 'secondary'));
	expectOptions([
		['id' => 4, 'label' => 'English Only'],
		['id' => 1, 'label' => 'Marina Group'],
	], developerOptions($db, 'en', 'secondary'));
}

function testListingTypeAndPublicationStatus(): void
{
	$db = createTestCatalog();
	expectOptions([['id' => 5, 'label' => 'Off Plan Only']], developerOptions($db, 'ru', 'off-plan'));
	expectOptions([], developerOptions($db, 'en', 'off-plan'));
	$db->exec("UPDATE developers SET status = 'published' WHERE id = 8;");
	$db->exec("UPDATE projects SET status = 'published' WHERE id = 70;");
	$db->exec("UPDATE listings SET status = 'published' WHERE id = 600;");
	expectOptions([
		['id' => 2, 'label' => 'Bay Homes'],
		['id' => 3, 'label' => 'Cedar Projects'],
		['id' => 8, 'label' => 'Draft Developer'],
		['id' => 6, 'label' => 'Draft Listing Only'],
		['id' => 7, 'label' => 'Draft Project Only'],
		['id' => 1, 'label' => 'Марина Групп'],
	], developerOptions($db, 'ru', 'secondary'));
}

function testDifferentDevelopersCanShareALabel(): void
{
	$db = createTestCatalog();
	$db->exec("UPDATE developers SET name = 'Bay Homes' WHERE id = 3;");
	expectOptions([
		['id' => 2, 'label' => 'Bay Homes'],
		['id' => 3, 'label' => 'Bay Homes'],
		['id' => 1, 'label' => 'Марина Групп'],
	], developerOptions($db, 'ru', 'secondary'));
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
	testLanguageScopeAndDeduplication();
	echo "PASS: mixed-language projects yield one localized option per developer, with fallback.\n";
	testListingTypeAndPublicationStatus();
	echo "PASS: listing type and all three publication states are respected.\n";
	testDifferentDevelopersCanShareALabel();
	echo "PASS: different developer IDs survive even when their labels match.\n";
}
