<?php

declare(strict_types=1);

use craft\elements\db\ElementQuery;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\events\PopulateElementsEvent;
use craft\models\Site;
use craft\services\Sites;
use craft\web\Request;
use craft\web\Response;
use craft\web\UrlManager;
use Mockery\MockInterface;
use SomehowDigital\Craft\Hub\db\Tables;
use SomehowDigital\Craft\Hub\handlers\UsageTracker;
use SomehowDigital\Craft\Hub\services\UsageService;
use yii\base\Event;

/**
 * Serves a site request with the entry 5 loaded, and whatever rendering the page loads, tracked by a tracker of the
 * request and response given.
 *
 * @param array<string,mixed> $request
 */
function serveTracked(UsageService $usages, array $request = [], int $status = 200, ?string $contentType = null, ?Closure $render = null): void
{
	/** @var Request&MockInterface $webRequest */
	$webRequest = Mockery::mock(Request::class);
	$webRequest->shouldReceive('getIsGet')->andReturn($request['get'] ?? true);
	$webRequest->shouldReceive('getIsActionRequest')->andReturn($request['action'] ?? false);
	$webRequest->shouldReceive('getIsPreview')->andReturn($request['preview'] ?? false);
	$webRequest->shouldReceive('getToken')->andReturn($request['token'] ?? null);
	// The host requested is never used, whatever it was.
	$webRequest->shouldNotReceive('getAbsoluteUrl', 'getHostInfo');
	$webRequest->shouldReceive('getPathInfo')->andReturn('news');

	$response = new Response(['statusCode' => $status]);
	$response->getHeaders()->set('content-type', $contentType ?? 'text/html; charset=UTF-8');

	/** @var UrlManager&MockInterface $urlManager */
	$urlManager = Mockery::mock(UrlManager::class);
	$urlManager->shouldReceive('getMatchedElement')->andReturn(new Entry(['id' => 5]));
	/** @var Sites&MockInterface $sites */
	$sites = Mockery::mock(Sites::class);
	$sites->shouldReceive('getCurrentSite')->andReturn(new Site(['id' => 2]));

	(new UsageTracker($usages, $webRequest, $response, $urlManager, $sites, Craft::$app->getView()))->register();

	Event::trigger(EntryQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENTS, new PopulateElementsEvent(['elements' => [new Entry(['id' => 5])], 'rows' => []]));
	$render?->__invoke();
	$response->trigger(Response::EVENT_AFTER_SEND);
}

beforeEach(function (): void {
	$this->db()->tables = [Tables::USAGES];
	Craft::$app->getCache()?->flush();
	Event::off(ElementQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENTS);
});

it('records the entries an HTML page of the site loaded, by its URL without the query string', function (): void {
	serveTracked($this->hub()->usages);

	$inserts = usageInserts();

	expect($inserts)->toHaveCount(1)
		->and($inserts[0])->toContain("(5, 2, 5, 'news', ")
		// Loaded outside of templates, like the entry of the page.
		->and($inserts[0])->toContain("', NULL, '");
});

it('records the template loading the entries, like an included partial', function (): void {
	$this->db()->tables = [Tables::USAGES];
	$populate = new class () {
		public function entries(): string
		{
			Event::trigger(EntryQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENTS, new PopulateElementsEvent(['elements' => [new Entry(['id' => 9])], 'rows' => []]));

			return '';
		}
	};

	$view = Craft::$app->getView();
	$path = $view->getTemplatesPath();
	$templates = sys_get_temp_dir() . '/hub-usage-templates-' . getmypid();
	mkdir($templates);
	file_put_contents("{$templates}/card.twig", '{{ populate.entries() }}');
	$view->setTemplatesPath($templates);

	try {
		serveTracked($this->hub()->usages, render: fn() => $view->renderTemplate('card', ['populate' => $populate]));
	} finally {
		$view->setTemplatesPath($path);
		unlink("{$templates}/card.twig");
		rmdir($templates);
	}

	expect(usageInserts()[0])->toMatch("/\\(9, 2, 5, 'news', '[0-9a-f]{32}', 'card'/");
});

it('leaves out what is no page of the site', function (array $request, int $status, ?string $contentType): void {
	/** @var array<string,mixed> $request */
	serveTracked($this->hub()->usages, $request, $status, $contentType);

	expect(usageInserts())->toBe([]);
})->with([
	'post' => [['get' => false], 200, null],
	'action' => [['action' => true], 200, null],
	'preview' => [['preview' => true], 200, null],
	'token' => [['token' => 'abc'], 200, null],
	'error' => [[], 404, null],
	'sitemap' => [[], 200, 'application/xml'],
]);

it('keeps what a page showed before when parts of it came from template caches, whose elements were not loaded', function (): void {
	$usages = $this->hub()->usages;
	$render = fn() => Craft::$app->getView()->renderString("{% cache using key 'hub-usage-test' %}cached{% endcache %}");

	serveTracked($usages, render: $render);
	$usages->forget(new Entry(['id' => 6]));
	serveTracked($usages, render: $render);

	$deletes = $this->db()->queriesMatching(sqlDeleteFrom(Tables::USAGES));

	expect($deletes)->toHaveCount(2)
		->and($deletes[0])->not->toContain('elementId')
		->and($deletes[1])->toContain('elementId');
});
