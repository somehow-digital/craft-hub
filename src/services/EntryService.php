<?php

declare(strict_types=1);

namespace SomehowDigital\Craft\Hub\services;

use craft\db\Query;
use craft\db\Table;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use craft\models\EntryType;
use craft\models\Section;
use craft\services\Elements;
use craft\services\Entries;
use craft\services\Fields;
use craft\web\User as WebUser;
use DateTime;
use SomehowDigital\Craft\Hub\elements\db\LastEditedEntryQuery;
use SomehowDigital\Craft\Hub\enums\CheckKind;
use SomehowDigital\Craft\Hub\helpers\Fill;
use SomehowDigital\Craft\Hub\helpers\Range;
use SomehowDigital\Craft\Hub\models\EntryFilter;
use yii\base\Component;
use yii\base\Request;
use yii\db\Expression;

/**
 * Lists the entries of all sections and nested entry fields and collects the details shown for a single entry.
 *
 * @internal
 */
final class EntryService extends Component
{
	public const USAGE_REFERENCED = 'referenced';
	public const USAGE_UNREFERENCED = 'unreferenced';

	public const ORIGIN_SECTION = 'section';
	public const ORIGIN_NESTED = 'nested';

	public const SORT_TITLE = 'title';
	public const SORT_ORIGIN = 'origin';
	public const SORT_TYPE = 'type';
	public const SORT_REFERENCES = 'references';
	public const SORT_PAGES = 'pages';
	public const SORT_POSTED = 'posted';
	public const SORT_UPDATED = 'updated';

	/** entries published or expiring within this many days are coming up */
	public const COMING_UP_DAYS = 14;

	/**
	 * @param array<string,mixed> $config
	 */
	public function __construct(
		private readonly ReviewService $review,
		private readonly SiteScopeService $siteScope,
		private readonly QueryService $queries,
		private readonly LabelService $labels,
		private readonly FilterService $filters,
		private readonly UserService $users,
		private readonly EditService $edits,
		private readonly Entries $craftEntries,
		private readonly Fields $craftFields,
		private readonly Elements $craftElements,
		private readonly Request $request,
		private readonly ?WebUser $user = null,
		array $config = [],
	) {
		parent::__construct($config);
	}

	/**
	 * Entries of all sections and nested entry fields on the counted sites, narrowed by the given filters.
	 *
	 * @param string $sort one of the columns of {@see getSortColumns()}
	 * @param int $direction `SORT_ASC` or `SORT_DESC`
	 *
	 * @return EntryQuery<array-key,Entry>
	 */
	public function getQuery(EntryFilter $filter, string $sort = self::SORT_UPDATED, int $direction = SORT_DESC): EntryQuery
	{
		$review = $this->review;

		$query = ($sort === self::SORT_UPDATED ? new LastEditedEntryQuery(Entry::class) : Entry::find())
			->siteId($this->siteScope->getSiteIds())
			->unique()
			->status($filter->statuses !== [] ? $filter->statuses : null)
			->andWhere($review->contentCondition())
			->orderBy($this->sortOrder($sort, $direction));

		if (($viewable = $this->viewableCondition()) !== null) {
			$query->andWhere($viewable);
		}

		if ($filter->search !== '') {
			// PostgreSQL's `like` is case-sensitive, unlike MySQL's with Craft's collation.
			$operator = $this->queries->likeOperator();
			$query->andWhere([
				'or',
				[$operator, 'elements_sites.title', $filter->search],
				[$operator, 'elements_sites.slug', $filter->search],
			]);
		}

		if ($filter->labels !== []) {
			$query->andWhere($this->labels->condition(ColumnService::LIST_ENTRIES, $filter->labels));
		}

		if ($filter->savedFilter !== null) {
			$query->andWhere($this->filters->elementCondition(CheckKind::Entries, $filter->savedFilter));
		}

		if (($origin = $this->originCondition($filter->sections, $filter->fields)) !== null) {
			$query->andWhere($origin);
		}

		if ($filter->types !== []) {
			$query->type($filter->types);
		}

		if ($filter->origin === self::ORIGIN_SECTION || $filter->origin === self::ORIGIN_NESTED) {
			$query->andWhere($filter->origin === self::ORIGIN_SECTION ? ['not', ['entries.sectionId' => null]] : ['entries.sectionId' => null]);
		}

		if ($filter->authors !== []) {
			$query->authorId($this->users->resolveIds($filter->authors));
		}

		if ($filter->editors !== []) {
			$query->andWhere($this->edits->editedByCondition($this->users->resolveIds($filter->editors)));
		}

		if ($filter->usage === self::USAGE_REFERENCED || $filter->usage === self::USAGE_UNREFERENCED) {
			$query->andWhere($filter->usage === self::USAGE_REFERENCED ? $review->referencedCondition(false) : $review->unreferencedCondition(false));
		}

		if ($filter->pages !== null) {
			$query->andWhere(UsageService::shownCondition($filter->pages === UsageService::PAGES_SHOWN));
		}

		if (($pages = Range::condition(new Expression(UsageService::countSql()), $filter->pagesMin, $filter->pagesMax)) !== null) {
			$query->andWhere($pages);
		}

		if (($references = Range::condition(new Expression($review->referenceCountSql(false)), $filter->referencesMin, $filter->referencesMax)) !== null) {
			$query->andWhere($references);
		}

		if (($posted = Range::dateParam($filter->postedFrom, $filter->postedTo)) !== null) {
			$query->postDate($posted);
		}

		// Entries are updated by any save, so they are filtered by when a person last edited them.
		$edited = Range::dateParam($filter->updatedFrom, $filter->updatedTo) ?? ['and'];

		if ($filter->staleMonths !== null) {
			$edited[] = '< ' . (new DateTime())->modify(sprintf('-%d months', $filter->staleMonths))->format(DateTime::ATOM);
		}

		if ($edited !== ['and']) {
			$condition = $this->edits->lastEditedCondition($edited);

			if ($condition !== null) {
				$query->andWhere($condition);
			}
		}

		if ($filter->drafts) {
			$query->andWhere($review->draftsCondition());
		}

		if ($filter->myDrafts) {
			$query->andWhere($review->userDraftsCondition((int) $this->user?->getId()));
		}

		if ($filter->comingUp) {
			$query->andWhere($this->comingUpCondition());
		}

		return $query;
	}

	/**
	 * Condition matching the queried enabled entries being published or expiring within the next days.
	 *
	 * @return list<mixed>
	 */
	public function comingUpCondition(): array
	{
		$now = Db::prepareDateForDb(new DateTime());
		$until = Db::prepareDateForDb((new DateTime())->modify(sprintf('+%d days', self::COMING_UP_DAYS)));

		return [
			'and',
			['elements.enabled' => true],
			['or', ['between', 'entries.postDate', $now, $until], ['between', 'entries.expiryDate', $now, $until]],
		];
	}

	/**
	 * Authors of entries, with how many entries they wrote, most entries first, optionally of a section, entry type or
	 * field only.
	 *
	 * @return array<int,array{user:User,count:int}> keyed by user ID
	 */
	public function getAuthors(?int $sectionId = null, ?int $typeId = null, ?int $fieldId = null): array
	{
		$counts = (new Query())
			->select(['entries_authors.authorId', 'count' => 'COUNT(*)'])
			->from(['entries_authors' => Table::ENTRIES_AUTHORS])
			->innerJoin(['entries' => Table::ENTRIES], '[[entries.id]] = [[entries_authors.entryId]]')
			->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[entries.id]]')
			->where([
				'elements.dateDeleted' => null,
				'elements.draftId' => null,
				'elements.revisionId' => null,
			])
			->andFilterWhere(['entries.sectionId' => $sectionId, 'entries.typeId' => $typeId, 'entries.fieldId' => $fieldId])
			->groupBy(['entries_authors.authorId'])
			->orderBy(['count' => SORT_DESC])
			->pairs();

		if ($counts === []) {
			return [];
		}

		$users = $this->users->getUsers(array_map(Fill::int(...), array_keys($counts)));
		$authors = [];

		foreach ($counts as $id => $count) {
			if (isset($users[$id])) {
				$authors[Fill::int($id)] = ['user' => $users[$id], 'count' => Fill::int($count)];
			}
		}

		return $authors;
	}

	/**
	 * Statuses the entries can be filtered by.
	 *
	 * @return list<string>
	 */
	public function getStatuses(): array
	{
		return [Entry::STATUS_LIVE, Entry::STATUS_PENDING, Entry::STATUS_EXPIRED, Entry::STATUS_DISABLED];
	}

	/**
	 * Condition limiting entries to the given sections and nested entry fields. An entry has either one, so it has to match
	 * one of them, not both; null when none are given.
	 *
	 * @param string[] $sections section handles
	 * @param string[] $fields field handles
	 * @return array<int|string,mixed>|null
	 */
	public function originCondition(array $sections, array $fields): ?array
	{
		$entries = $this->craftEntries;
		$conditions = [];

		if ($sections !== []) {
			$conditions[] = ['entries.sectionId' => array_values(Fill::truthy(array_map(fn(string $handle): ?int => $entries->getSectionByHandle($handle)?->id, $sections)))];
		}

		if ($fields !== []) {
			$conditions[] = ['entries.fieldId' => array_values(Fill::truthy(array_map(fn(string $handle): int|string|null => $this->craftFields->getFieldByHandle($handle)?->id, $fields)))];
		}

		return $conditions !== [] ? ['or', ...$conditions] : null;
	}

	/**
	 * Columns the entries can be sorted by, with the direction they sort in first: names ascending, numbers and dates
	 * descending.
	 *
	 * @return array<string,int> column => `SORT_ASC` or `SORT_DESC`
	 */
	public function getSortColumns(): array
	{
		return [
			self::SORT_TITLE => SORT_ASC,
			self::SORT_ORIGIN => SORT_ASC,
			self::SORT_TYPE => SORT_ASC,
			self::SORT_REFERENCES => SORT_DESC,
			self::SORT_PAGES => SORT_DESC,
			self::SORT_POSTED => SORT_DESC,
			self::SORT_UPDATED => SORT_DESC,
		];
	}

	/**
	 * The entry in the first selected site, or the current one, or in the first site it exists in.
	 */
	public function getEntry(int $id): ?Entry
	{
		$entry = $this->siteScope->inSiteScope(Entry::find())->id($id)->status(null)->one();

		return $entry instanceof Entry ? $entry : null;
	}

	/**
	 * Query of the entry on each of the counted sites, to compare titles, slugs and statuses.
	 *
	 * @return EntryQuery<array-key,Entry>
	 */
	public function getSiteVariantsQuery(Entry $entry): EntryQuery
	{
		return Entry::find()
			->id($entry->id)
			->siteId($this->siteScope->getSiteIds())
			->status(null)
			->orderBy(['elements_sites.siteId' => SORT_ASC]);
	}

	/**
	 * Query of the revisions of the entry on its site, newest first, with their creators, as Craft lists them.
	 *
	 * @return EntryQuery<array-key,Entry>
	 */
	public function getRevisionsQuery(Entry $entry): EntryQuery
	{
		return Entry::find()
			->revisionOf($entry)
			->siteId($entry->siteId)
			->status(null)
			->orderBy(['num' => SORT_DESC])
			->with(['revisionCreator']);
	}

	/**
	 * Query of the saved drafts of the entry on its site, last updated first, with their creators. Provisional drafts,
	 * the unsaved changes of each user, are left out.
	 *
	 * @return EntryQuery<array-key,Entry>
	 */
	public function getDraftsQuery(Entry $entry): EntryQuery
	{
		return Entry::find()
			->draftOf($entry)
			->siteId($entry->siteId)
			->status(null)
			->orderBy(['dateUpdated' => SORT_DESC])
			->with(['draftCreator']);
	}

	/**
	 * Entries with the IDs along with their saved drafts that the current user may delete, last updated first, by the
	 * entry's ID; entries without any are left out. Provisional drafts, the unsaved changes of each user, are kept.
	 *
	 * @param int[] $ids
	 * @return array{0:Entry[],1:array<int,Entry[]>} the entries, and their drafts by their ID
	 */
	public function getDeletableDrafts(array $ids): array
	{
		$entries = $ids !== [] ? $this->siteScope->inSiteScope(Entry::find())->id($ids)->status(null)->all() : [];

		if ($entries === []) {
			return [[], []];
		}

		$service = $this->craftElements;
		$drafts = [];

		$found = Entry::find()
			->draftOf(array_map(fn(Entry $entry): int => (int) $entry->id, $entries))
			->site('*')
			->unique()
			->status(null)
			->orderBy(['dateUpdated' => SORT_DESC])
			->with(['draftCreator'])
			->all();

		foreach ($found as $draft) {
			if ($service->canDelete($draft)) {
				$drafts[(int) $draft->getCanonicalId()][] = $draft;
			}
		}

		return [array_values(array_filter($entries, fn(Entry $entry): bool => isset($drafts[(int) $entry->id]))), $drafts];
	}

	/**
	 * Active users who may be an author of any of the entries, by name: those who may view the entries of their sections,
	 * as Craft lets them author those. Sections without authors, like singles, have none.
	 *
	 * @param Entry[] $entries
	 * @return list<User>
	 */
	public function getAuthorCandidates(array $entries): array
	{
		$ids = [];

		foreach ($this->authoredSections($entries) as $section) {
			$ids = [...$ids, ...User::find()->can('viewEntries:' . ($section->uid ?? ''))->status(User::STATUS_ACTIVE)->ids()];
		}

		if ($ids === []) {
			return [];
		}

		$users = User::find()->id(array_values(array_unique($ids)))->status(User::STATUS_ACTIVE)->all();
		usort($users, fn(User $a, User $b): int => strnatcasecmp($a->getName(), $b->getName()));

		return $users;
	}

	/**
	 * Whether the current user may change the authors of the entry, as Craft lets them on its edit page: entries without
	 * authors and those they are an author of, and others in sections they may change the authors of peer entries in.
	 */
	public function canChangeAuthors(Entry $entry): bool
	{
		$user = $this->user?->getIdentity();
		$section = $entry->getSection();

		if ($user === null || !$section instanceof Section || $this->authoredSections([$entry]) === [] || !$this->craftElements->canSave($entry)) {
			return false;
		}

		$authorIds = $entry->getAuthorIds();

		return $authorIds === [] || in_array($user->id, $authorIds, true) || $user->can('changeAuthorForPeerEntries:' . ($section->uid ?? ''));
	}

	/**
	 * Sections the entries can be moved to, by name, along with the number of the entries each takes, see canMoveTo().
	 * Sections taking none of them are left out.
	 *
	 * @param Entry[] $entries
	 * @return array<int,array{section:Section,count:int}> keyed by section ID
	 */
	public function getSectionTargets(array $entries): array
	{
		$targets = [];

		foreach ($this->craftEntries->getAllSections() as $section) {
			$count = count(array_filter($entries, fn(Entry $entry): bool => $this->canMoveTo($entry, $section)));

			if ($count > 0) {
				$targets[(int) $section->id] = ['section' => $section, 'count' => $count];
			}
		}

		uasort($targets, fn(array $a, array $b): int => strnatcasecmp((string) $a['section']->name, (string) $b['section']->name));

		return $targets;
	}

	/**
	 * Whether the current user may move the entry to the section, as Craft lets them move entries: from a section other
	 * than a single, to another one that isn't a single either, they may save entries in, and that has the entry's type.
	 */
	public function canMoveTo(Entry $entry, Section $section): bool
	{
		$user = $this->user?->getIdentity();

		return $user !== null
			&& $section->type !== Section::TYPE_SINGLE
			&& $entry->sectionId !== null
			&& $entry->sectionId !== $section->id
			&& in_array($entry->typeId, array_map(fn(EntryType $type): ?int => $type->id, $section->getEntryTypes()), true)
			&& $user->can('saveEntries:' . ($section->uid ?? ''))
			&& $entry->canMove($user);
	}

	/**
	 * Sections of the entries that have authors, by their ID.
	 *
	 * @param Entry[] $entries
	 * @return array<int,Section>
	 */
	private function authoredSections(array $entries): array
	{
		$sections = [];

		foreach ($entries as $entry) {
			$section = $entry->getSection();

			if ($section !== null && $section->type !== Section::TYPE_SINGLE && $section->maxAuthors !== 0) {
				$sections[(int) $section->id] = $section;
			}
		}

		return $sections;
	}

	/**
	 * Condition limiting a query of entries to those the current user may view, as Craft lets them: entries of sections they
	 * may view, others' entries only if they may view peer entries there, and singles either way. Nested entries are viewable
	 * through an owning entry of such a section; those owned otherwise, like by users or other nested entries, are left out,
	 * as Craft's own checks can't be told from a query. Null for no limit: for admins and on the command line.
	 *
	 * @return array<int,mixed>|null
	 */
	public function viewableCondition(): ?array
	{
		$user = $this->user;

		if ($this->request->getIsConsoleRequest() || !$user instanceof \craft\web\User || $user->getIsAdmin()) {
			return null;
		}

		$all = [];
		$authored = [];

		foreach ($this->craftEntries->getAllSections() as $section) {
			if ($user->checkPermission('viewEntries:' . ($section->uid ?? ''))) {
				if ($section->type === Section::TYPE_SINGLE || $user->checkPermission('viewPeerEntries:' . ($section->uid ?? ''))) {
					$all[] = $section->id ?? 0;
				} else {
					$authored[] = $section->id ?? 0;
				}
			}
		}

		return $this->sectionsCondition($all, $authored, Fill::int($user->getId()));
	}

	/**
	 * Condition matching the entries of the sections, those of the sections `$authored` only if the user is an author of them,
	 * and the entries nested in those.
	 *
	 * @param int[] $all
	 * @param int[] $authored
	 * @return list<mixed>
	 */
	public function sectionsCondition(array $all, array $authored, int $userId): array
	{
		$condition = fn(string $alias): array => [
			'or',
			["{$alias}.sectionId" => $all],
			['and', ["{$alias}.sectionId" => $authored], ['exists', (new Query())
				->from(['hubAuthors' => Table::ENTRIES_AUTHORS])
				->where("[[hubAuthors.entryId]] = [[{$alias}.id]]")
				->andWhere(['hubAuthors.authorId' => $userId])]],
		];

		return ['or', $condition('entries'), ['exists', (new Query())
			->from(['hubOwners' => Table::ENTRIES])
			->where('[[hubOwners.id]] = [[entries.primaryOwnerId]]')
			->andWhere($condition('hubOwners'))]];
	}

	/**
	 * Sorting by section, entry type, references and pages uses subqueries, as the entry query joins none of them.
	 *
	 * @return array<string,int>
	 */
	private function sortOrder(string $sort, int $direction): array
	{
		$review = $this->review;

		$columns = match ($sort) {
			self::SORT_TITLE => ['elements_sites.title'],
			self::SORT_ORIGIN => ['COALESCE((SELECT [[hubSections.name]] FROM ' . Table::SECTIONS . ' [[hubSections]] WHERE [[hubSections.id]] = [[entries.sectionId]]), (SELECT [[hubFields.name]] FROM ' . Table::FIELDS . ' [[hubFields]] WHERE [[hubFields.id]] = [[entries.fieldId]]))'],
			self::SORT_TYPE => ['(SELECT [[hubEntryTypes.name]] FROM ' . Table::ENTRYTYPES . ' [[hubEntryTypes]] WHERE [[hubEntryTypes.id]] = [[entries.typeId]])'],
			self::SORT_REFERENCES => [$review->referenceCountSql(false)],
			self::SORT_PAGES => [UsageService::countSql()],
			self::SORT_POSTED => ['entries.postDate'],
			default => [LastEditedEntryQuery::LAST_EDITED],
		};

		return [...array_fill_keys($columns, $direction), 'elements.id' => $direction];
	}
}
