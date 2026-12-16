<?php

declare(strict_types=1);

namespace SomehowDigital\Craft\Hub\services;

use Closure;
use Craft;
use craft\base\ElementInterface;
use craft\db\Connection;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\elements\Tag;
use craft\helpers\Db;
use craft\services\Sites;
use DateTime;
use SomehowDigital\Craft\Hub\db\Tables;
use SomehowDigital\Craft\Hub\helpers\Row;
use SomehowDigital\Craft\Hub\models\Settings;
use Throwable;
use yii\base\Component;
use yii\caching\CacheInterface;
use yii\caching\TagDependency;

/**
 * Where entries and assets are shown on the site: the pages that loaded them, as seen by the site requests, see
 * UsageTracker. Each page keeps the entries and assets it loaded when it was last seen, so what it no longer shows drops
 * off on its next visit, and pages not seen for Settings::$usageRetentionDays are forgotten.
 *
 * Loaded is not necessarily printed, and pages served from a static cache are only seen as the cache is generated. Files
 * requested directly, by their URLs, never reach Craft, so aren't seen.
 *
 * @internal
 */
final class UsageService extends Component
{
	/** most pages listed of an element */
	public const LIMIT = 100;

	/** most elements recorded of a page, so huge listings don't flood the table */
	private const PAGE_LIMIT = 500;

	/** a page is recorded at most once in this many seconds, unless content is saved in between, see forget() */
	private const INTERVAL = 3600;

	/** values of the `pages` filter of the entries and files lists, see shownCondition() */
	public const PAGES_SHOWN = 'shown';

	public const PAGES_UNSHOWN = 'unshown';

	/** tag of the pages recorded lately, so they're recorded again once content changes */
	private const CACHE_TAG = 'hub-usage';

	/** @var array<int,?string> the template that first loaded each entry and asset of the current request, by their IDs */
	private array $loaded = [];

	/**
	 * @param array<string,mixed> $config
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly Connection $db,
		private readonly CacheInterface $cache,
		private readonly Sites $sites,
		array $config = [],
	) {
		parent::__construct($config);
	}

	public function isEnabled(): bool
	{
		return $this->settings->enableUsage;
	}

	/**
	 * Has every page recorded again on its next visit once content changed, as what it shows may have changed with it.
	 * Other elements, like users or orders, and drafts change no page, which are recorded at least hourly anyway.
	 */
	public function forget(ElementInterface $element): void
	{
		$content = $element instanceof Entry || $element instanceof Asset || $element instanceof Category || $element instanceof GlobalSet || $element instanceof Tag;

		if ($content && !$element->getIsDraft() && !$element->getIsRevision()) {
			TagDependency::invalidate($this->cache, self::CACHE_TAG);
		}
	}

	/**
	 * Notes the entries and assets among the elements loaded, other than drafts and revisions, along with the template
	 * loading them, read only if there are any.
	 *
	 * @param array<mixed> $elements
	 * @param Closure():?string $template
	 */
	public function load(array $elements, Closure $template): void
	{
		$name = false;

		foreach ($elements as $element) {
			if (($element instanceof Entry || $element instanceof Asset) && $element->id !== null && !$element->getIsDraft() && !$element->getIsRevision() && !array_key_exists($element->id, $this->loaded)) {
				$name = $name === false ? $template() : $name;
				$this->loaded[$element->id] = $name;
			}
		}
	}

	/**
	 * Records the entries and assets loaded as those the page shows, in place of those it showed before. Recording never
	 * fails the page, so errors are only logged.
	 *
	 * @param string $path of the page in its site, without the query string, so it holds when the site moves, like to staging
	 * @param int|null $pageId element the page is of, like the entry at its URL
	 * @param string|null $pageTemplate templates the element of the page was passed to, in place of the template loading it
	 * @param bool $cached whether parts of the page came from template caches, whose elements weren't loaded, so those it
	 * showed before are kept
	 */
	public function record(int $siteId, string $path, ?int $pageId, ?string $pageTemplate = null, bool $cached = false): void
	{
		if ($pageId !== null && $pageTemplate !== null && array_key_exists($pageId, $this->loaded)) {
			$this->loaded[$pageId] = $pageTemplate;
		}

		$loaded = array_slice($this->loaded, 0, self::PAGE_LIMIT, true);
		$this->loaded = [];
		$hash = hash('xxh128', "{$siteId}:{$path}");

		// Not add(), which keeps a key whose dependency changed.
		if ($loaded === [] || $this->cache->get("hub-usage-{$hash}") !== false) {
			return;
		}

		$this->cache->set("hub-usage-{$hash}", true, self::INTERVAL, new TagDependency(['tags' => [self::CACHE_TAG]]));

		$now = Db::prepareDateForDb(new DateTime());

		try {
			$this->db->transaction(function () use ($loaded, $path, $hash, $siteId, $pageId, $now, $cached): void {
				$this->db->createCommand()->delete(Tables::USAGES, ['pathHash' => $hash] + ($cached ? ['elementId' => array_keys($loaded)] : []))->execute();
				$this->db->createCommand()->batchInsert(
					Tables::USAGES,
					['elementId', 'siteId', 'pageId', 'path', 'pathHash', 'template', 'dateSeen'],
					// Names fit their column, like long chains of templates or those of strings rendered.
					array_map(fn(int $id, ?string $template): array => [$id, $siteId, $pageId, $path, $hash, $template !== null ? mb_substr($template, 0, 255) : null, $now], array_keys($loaded), $loaded),
				)->execute();
			});
		} catch (Throwable $throwable) {
			Craft::warning("Couldn’t record the usage of /{$path}: {$throwable->getMessage()}", __METHOD__);
		}
	}

	/**
	 * Pages showing the element, last seen first: their path, and URL by the current URL of their site, if it has one,
	 * site, the element they're of, if any, whether that's the element itself, its own page, and the template that loaded
	 * it, if any.
	 *
	 * @return list<array{url:?string,path:string,siteId:int,page:?ElementInterface,own:bool,template:?string,dateSeen:?DateTime}>
	 */
	public function getUsages(ElementInterface $element, int $limit = self::LIMIT): array
	{
		$id = (int) $element->getCanonicalId();
		$rows = $this->query($id)
			->select(['usages.path', 'usages.siteId', 'usages.pageId', 'usages.template', 'usages.dateSeen', 'pageType' => 'elements.type'])
			->leftJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[usages.pageId]]')
			->orderBy(['usages.dateSeen' => SORT_DESC])
			->limit($limit)
			->all($this->db);
		$pages = $this->pages($rows);

		return array_values(array_map(function (array $row) use ($id, $pages): array {
			$pageId = Row::intOrNull($row, 'pageId');
			$path = Row::string($row, 'path');
			$siteId = Row::int($row, 'siteId');
			$baseUrl = $this->sites->getSiteById($siteId)?->getBaseUrl();

			return [
				'url' => $baseUrl !== null ? $baseUrl . $path : null,
				'path' => "/{$path}",
				'siteId' => $siteId,
				'page' => $pages[$siteId][$pageId ?? 0] ?? null,
				'own' => $pageId === $id,
				'template' => Row::stringOrNull($row, 'template'),
				'dateSeen' => Row::date($row, 'dateSeen'),
			];
		}, $rows));
	}

	/**
	 * SQL of the number of pages of the site showing the queried element, for conditions and sorting.
	 */
	public static function countSql(): string
	{
		return '(SELECT COUNT(*) FROM ' . Tables::USAGES . ' [[hubUsages]] WHERE [[hubUsages.elementId]] = [[elements.id]])';
	}

	/**
	 * Numbers of pages of the site showing the elements, by their IDs, leaving out those no page shows.
	 *
	 * @param int[] $elementIds
	 * @return array<int,int>
	 */
	public function getUsageCounts(array $elementIds): array
	{
		if ($elementIds === []) {
			return [];
		}

		$rows = (new Query())
			->select(['elementId', 'pages' => 'COUNT(*)'])
			->from(Tables::USAGES)
			->where(['elementId' => $elementIds])
			->groupBy(['elementId'])
			->all($this->db);

		return array_combine(array_map(fn(array $row): int => Row::int($row, 'elementId'), $rows), array_map(fn(array $row): int => Row::int($row, 'pages'), $rows));
	}

	/**
	 * Condition matching the queried elements shown on pages of the site, or those not shown on any.
	 *
	 * @return list<mixed>
	 */
	public static function shownCondition(bool $shown): array
	{
		return [$shown ? 'exists' : 'not exists', (new Query())->from(['hubUsages' => Tables::USAGES])->where('[[hubUsages.elementId]] = [[elements.id]]')];
	}

	/**
	 * Forgets the pages of a deleted element, like an entry's URL, which no longer show it, nor anything else.
	 */
	public function forgetPage(ElementInterface $element): void
	{
		$this->db->createCommand()->delete(Tables::USAGES, ['pageId' => $element->getCanonicalId()])->execute();
	}

	public function countUsages(ElementInterface $element): int
	{
		return (int) $this->query((int) $element->getCanonicalId())->count('*', $this->db);
	}

	public function deleteExpired(): void
	{
		$days = $this->settings->usageRetentionDays;

		if ($days < 1 || !$this->db->tableExists(Tables::USAGES)) {
			return;
		}

		$this->db->createCommand()
			->delete(Tables::USAGES, ['<', 'dateSeen', Db::prepareDateForDb(new DateTime("-{$days} days"))])
			->execute();
	}

	/**
	 * The elements the pages are of, in their sites, loaded by their types at once.
	 *
	 * @param array<array<string,mixed>> $rows
	 * @return array<int,array<int,ElementInterface>> by the IDs of their sites and their own
	 */
	private function pages(array $rows): array
	{
		$ids = [];
		foreach ($rows as $row) {
			$type = Row::stringOrNull($row, 'pageType');
			$pageId = Row::intOrNull($row, 'pageId');

			if ($type !== null && $pageId !== null && is_subclass_of($type, ElementInterface::class)) {
				$ids[Row::int($row, 'siteId')][$type][] = $pageId;
			}
		}

		$pages = [];
		foreach ($ids as $siteId => $types) {
			$pages[$siteId] = [];

			foreach ($types as $type => $typeIds) {
				/** @var array<int,ElementInterface> $found */
				$found = $type::find()->id(array_unique($typeIds))->siteId($siteId)->status(null)->indexBy('id')->all();
				$pages[$siteId] += $found;
			}
		}

		return $pages;
	}

	/**
	 * @return Query<array-key,mixed>
	 */
	private function query(int $id): Query
	{
		return (new Query())->from(['usages' => Tables::USAGES])->where(['usages.elementId' => $id]);
	}
}
