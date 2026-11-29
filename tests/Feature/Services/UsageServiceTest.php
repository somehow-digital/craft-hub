<?php

declare(strict_types=1);

use craft\elements\Asset;
use craft\elements\db\ElementQuery;
use craft\elements\Entry;
use craft\elements\User;
use craft\web\View;
use SomehowDigital\Craft\Hub\db\Tables;
use SomehowDigital\Craft\Hub\Hub;
use SomehowDigital\Craft\Hub\Tests\Support\ElementQueries;
use yii\db\Exception as DbException;

beforeEach(function (): void {
	$this->db()->tables = [Tables::USAGES];
	Craft::$app->getCache()?->flush();
});

it('records the entries and assets a page loaded, by the template first loading them, in place of those it showed before', function (): void {
	$usages = $this->hub()->usages;
	$lookups = 0;

	$footer = '_partials/footer';

	$usages->load([new Entry(['id' => 5]), new Asset(['id' => 6]), new User(['id' => 7]), new Entry(['id' => 8, 'draftId' => 1]), new Entry(['id' => 9, 'revisionId' => 1]), ['id' => 10]], function () use (&$lookups): string {
		$lookups++;

		return '_partials/news';
	});
	$usages->load([new Entry(['id' => 5])], fn(): string => $footer);
	$usages->load([new User(['id' => 7])], function () use (&$lookups): ?string {
		$lookups++;

		return null;
	});
	$usages->record(1, 'news', 5);

	expect($this->db()->queriesMatching(sqlDeleteFrom(Tables::USAGES)))->toHaveCount(1)
		->and(usageInserts())->toHaveCount(1)
		->and(usageInserts()[0])->toContain("(5, 1, 5, 'news', '" . hash('xxh128', '1:news') . "', '_partials/news', ")
		->and(usageInserts()[0])->toContain('(6, 1, 5, ')
		->and(usageInserts()[0])->not->toContain($footer)
		->and($lookups)->toBe(1)
		->and(usageInserts()[0])->not->toContain('(7, ')
		->and(usageInserts()[0])->not->toContain('(8, ')
		->and(usageInserts()[0])->not->toContain('(9, ');
});

it('records the templates the element of the page was passed to, in place of the template loading it', function (): void {
	$usages = $this->hub()->usages;

	$usages->load([new Entry(['id' => 5])], fn(): ?string => null);
	$usages->load([new Entry(['id' => 6])], fn(): string => 'entries/page');
	$usages->record(1, 'about', 5, 'index → entries/page');

	expect(usageInserts()[0])->toContain("(5, 1, 5, 'about', '" . hash('xxh128', '1:about') . "', 'index → entries/page', ")
		->and(usageInserts()[0])->toContain("'entries/page', ");
});

it('records template names fitting their column', function (): void {
	$usages = $this->hub()->usages;

	$usages->load([new Entry(['id' => 5])], fn(): string => str_repeat('a', 300));
	$usages->record(1, 'news', null);

	expect(usageInserts()[0])->toContain("'" . str_repeat('a', 255) . "'")
		->and(usageInserts()[0])->not->toContain(str_repeat('a', 256));
});

it('records a page at most once an hour, and pages that loaded nothing never', function (): void {
	$usages = $this->hub()->usages;

	$usages->record(1, 'empty', null);
	$usages->load([new Entry(['id' => 5])], fn(): ?string => null);
	$usages->record(1, '', null);
	$usages->load([new Entry(['id' => 5])], fn(): ?string => null);
	$usages->record(1, '', null);

	expect(usageInserts())->toHaveCount(1);
});

it('records the pages again once content changed', function (): void {
	$usages = $this->hub()->usages;

	$usages->load([new Entry(['id' => 5])], fn(): ?string => null);
	$usages->record(1, '', null);
	$usages->forget(new Entry(['id' => 6]));
	$usages->load([new Entry(['id' => 5])], fn(): ?string => null);
	$usages->record(1, '', null);

	expect(usageInserts())->toHaveCount(2);
});

it('has the pages recorded again only once content changed, not users nor drafts', function (): void {
	$usages = $this->hub()->usages;
	$visit = function () use ($usages): void {
		$usages->load([new Entry(['id' => 5])], fn(): ?string => null);
		$usages->record(1, '', null);
	};

	$visit();
	$usages->forget(new User(['id' => 7]));
	$usages->forget(new Entry(['id' => 6, 'draftId' => 1]));
	$visit();

	expect(usageInserts())->toHaveCount(1);
});

it('never fails the page when recording fails', function (): void {
	$this->db()->respond('INTO {{%hub_usages}}', fn(): never => throw new DbException('Deadlock'));
	$this->hub()->usages->load([new Entry(['id' => 5])], fn(): ?string => null);

	expect(fn() => $this->hub()->usages->record(1, 'failing', null))->not->toThrow(DbException::class);
});

it('lists the pages showing an element, telling its own page', function (): void {
	$template = '_partials/news';
	$this->db()->respond('FROM {{%hub_usages}}', [
		['path' => 'news', 'siteId' => 1, 'pageId' => 5, 'template' => $template, 'dateSeen' => '2026-11-01 10:00:00'],
		['path' => '', 'siteId' => 1, 'pageId' => null, 'dateSeen' => '2026-10-01 10:00:00'],
		['path' => 'team', 'siteId' => 1, 'pageId' => 7, 'pageType' => User::class, 'dateSeen' => '2026-09-01 10:00:00'],
		['path' => 'jane', 'siteId' => 1, 'pageId' => 8, 'pageType' => User::class, 'dateSeen' => '2026-09-01 10:00:00'],
	]);

	$team = new User(['id' => 7]);
	$jane = new User(['id' => 8]);
	ElementQueries::respond(User::class, [7 => $team, 8 => $jane]);

	$usages = $this->hub()->usages->getUsages(new Entry(['id' => 5]));

	// The pages of one type are loaded at once.
	expect(array_filter(ElementQueries::$executed, fn(ElementQuery $query): bool => $query->elementType === User::class))->toHaveCount(1)
		->and($usages[2]['page'])->toBe($team)
		->and($usages[3]['page'])->toBe($jane)
		->and($usages)->toHaveCount(4)
		->and($usages[0]['own'])->toBeTrue()
		->and($usages[1]['own'])->toBeFalse()
		->and($usages[1]['page'])->toBeNull()
		->and($usages[1]['url'])->toBe(Craft::$app->getSites()->getSiteById(1)?->getBaseUrl())
		->and($usages[0]['path'])->toBe('/news')
		->and($usages[1]['path'])->toBe('/')
		->and($usages[0]['template'])->toBe($template)
		->and($usages[1]['template'])->toBeNull();
});

it('counts the pages showing each element at once', function (): void {
	$this->db()->respond('FROM {{%hub_usages}}', [['elementId' => 5, 'pages' => 3], ['elementId' => 6, 'pages' => 1]]);

	expect($this->hub()->usages->getUsageCounts([5, 6, 7]))->toBe([5 => 3, 6 => 1])
		->and($this->hub()->usages->getUsageCounts([]))->toBe([])
		->and($this->db()->queriesMatching('FROM {{%hub_usages}}'))->toHaveCount(1);
});

it('counts the pages showing an element', function (): void {
	$this->db()->respond('COUNT(*)', 3);

	expect($this->hub()->usages->countUsages(new Entry(['id' => 5])))->toBe(3);
});

it('forgets the pages not seen for long, unless they are kept forever', function (int $days, int $deletes): void {
	Hub::getInstance()->settings->usageRetentionDays = $days;

	$this->hub()->usages->deleteExpired();

	expect($this->db()->queriesMatching(sqlDeleteFrom(Tables::USAGES)))->toHaveCount($deletes);
})->with([[90, 1], [0, 0]]);

it('renders the pages showing an element, opening each, and how many more there are', function (): void {
	$plugins = Mockery::mock(Craft::$app->getPlugins())->makePartial();
	$plugins->shouldReceive('getPlugin')->with('hub')->andReturn($this->hub());
	Craft::$app->set('plugins', $plugins);
	Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
	$footer = '_partials/footer';
	// Pages can be of any element, like a user's profile.
	$page = new User(['id' => 7, 'username' => 'news']);

	$html = Craft::$app->getView()->renderTemplate('hub/_panels/usages', [
		'loaded' => true,
		'total' => 3,
		'usages' => [
			['url' => 'https://example.com/about', 'path' => '/about', 'siteId' => 1, 'page' => null, 'own' => true, 'template' => null, 'dateSeen' => new DateTime()],
			['url' => 'https://example.com/news', 'path' => '/news', 'siteId' => 1, 'page' => $page, 'own' => false, 'template' => $footer, 'dateSeen' => new DateTime()],
		],
	]);
	$empty = Craft::$app->getView()->renderTemplate('hub/_panels/usages', ['loaded' => true, 'total' => 0, 'usages' => []]);

	expect($html)->toContain('<code>/news</code>')
		->and($html)->toContain("<code>{$footer}</code>")
		->and($html)->toContain('href="https://example.com/news" target="_blank"')
		->and($html)->toContain('Own page')
		->and($html)->toContain('news')
		->and($html)->toContain('1 more')
		->and($empty)->toContain('No page of the site has shown this element yet.');
});
