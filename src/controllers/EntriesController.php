<?php

declare(strict_types=1);

namespace SomehowDigital\Craft\Hub\controllers;

use Closure;
use Craft;
use craft\elements\Entry;
use craft\helpers\UrlHelper;
use craft\models\EntryType;
use craft\models\Section;
use DateTime;
use SomehowDigital\Craft\Hub\enums\ActivitySubject;
use SomehowDigital\Craft\Hub\enums\CheckKind;
use SomehowDigital\Craft\Hub\enums\Page;
use SomehowDigital\Craft\Hub\helpers\Fill;
use SomehowDigital\Craft\Hub\helpers\Row;
use SomehowDigital\Craft\Hub\Hub;
use SomehowDigital\Craft\Hub\models\FieldInfo;
use SomehowDigital\Craft\Hub\models\TrashedEntryFilter;
use SomehowDigital\Craft\Hub\services\ColumnService;
use SomehowDigital\Craft\Hub\services\TrashService;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use yii\web\ServerErrorHttpException;

/**
 * The entries page, below the "Data" navigation item: its list, trash, statistics and diagnostics, and the detail pages
 * of entries.
 *
 * @internal
 */
final class EntriesController extends BaseController
{
	protected ?Page $page = Page::Entries;

	public function actionIndex(): Response
	{
		if (($redirect = $this->keepFilters('hub/data/entries')) instanceof Response) {
			return $redirect;
		}

		return $this->renderTemplate('hub/pages/entries/index', [
			...$this->entryListVariables('hub/data/entries'),
			'extraTabs' => $this->trashTabs(),
		]);
	}

	/**
	 * The entries in the trash, to restore or delete them permanently.
	 */
	public function actionTrash(): Response
	{
		$hub = Hub::getInstance();
		$trash = $hub->trash;
		$path = 'hub/data/entries/trash';
		$entries = Craft::$app->getEntries();

		if (($redirect = $this->keepFilters($path)) instanceof Response) {
			return $redirect;
		}

		// While reviewing the selection, the filters don't apply.
		$selection = Hub::getInstance()->bulkActions->selectionFor(ColumnService::LIST_TRASHED_ENTRIES, $path);
		$filter = $selection->review ? new TrashedEntryFilter() : $this->trashedEntryFilterFromRequest();
		$sort = $this->listSort($trash->getEntrySortColumns(), TrashService::SORT_DELETED);

		$query = $trash->getEntryQuery($filter, $sort->column, $sort->direction);
		$selection->limitQuery($query);
		[$pageInfo, $results] = Hub::getInstance()->queries->paginate($this->paginator(), $query);
		$columns = $hub->columns->getColumns(ColumnService::LIST_TRASHED_ENTRIES);

		return $this->renderTemplate('hub/pages/entries/trash', [
			'list' => [
				'entries' => $results,
				'pageInfo' => $pageInfo,
				'deleters' => in_array('deleter', $hub->columns->getShownKeys($columns), true)
					? $trash->getDeleters(ActivitySubject::Entry, array_map(fn(Entry $entry): int => (int) $entry->id, $results))
					: [],
				'sections' => $entries->getAllSections(),
				'nestedFields' => array_filter($hub->structure->getFields(), fn(FieldInfo $info): bool => $info->isNested),
				'entryTypes' => $entries->getAllEntryTypes(),
				'filter' => $filter,
				'filtered' => $filter->isFiltered(),
				'listPath' => $path,
				'columns' => $columns,
				...Hub::getInstance()->selection->variables($selection, $filter),
				...$sort->variables($path),
			],
			'extraTabs' => $this->trashTabs(),
		]);
	}

	public function actionStatistics(): Response
	{
		return $this->renderStatistics(CheckKind::Entries, Hub::getInstance()->entriesSummary->index(), extraTabs: $this->trashTabs());
	}

	public function actionDiagnostics(): Response
	{
		return $this->renderDiagnostics(CheckKind::Entries, extraTabs: $this->trashTabs());
	}

	public function actionView(int $id, string $tab = self::TAB_OVERVIEW): Response
	{
		$hub = Hub::getInstance();
		$entries = $hub->entries;
		$references = $hub->references;

		$entry = $entries->getEntry($id) ?? throw new NotFoundHttpException('Entry not found.');
		$this->requireViewable($entry);
		// Entries without versioning have no revisions, but can have drafts.
		$hasRevisions = $entry->hasRevisions();
		$draftCount = !$hasRevisions || $tab === self::TAB_HISTORY ? $hub->queries->total($entries->getDraftsQuery($entry)) : 0;
		// The activity of the entry is on its history tab too.
		$hasHistory = $hasRevisions || $draftCount > 0 || $hub->activity->canView();
		$tab = $this->detailTab($tab, $hasHistory ? [self::TAB_HISTORY] : []);

		$panel = $this->renderPanel(match ($tab) {
			self::TAB_DIAGNOSTICS => $this->checksPanel(fn() => $hub->checks->forEntry($entry)),
			self::TAB_HISTORY => $this->historyPanels($entry),
			default => $this->overviewPanels($entry),
		});

		if ($panel instanceof Response) {
			return $panel;
		}

		$months = $hub->filters->getThreshold(CheckKind::Entries, 'stale');
		$staleDate = new DateTime(sprintf('-%d months', $months));
		$lastEdit = $hub->edits->getLastEdit($entry);
		$stale = $lastEdit['date'] !== null && $lastEdit['date'] < $staleDate;

		$revisionCount = $hasRevisions && $tab === self::TAB_HISTORY ? $hub->queries->total($entries->getRevisionsQuery($entry)) : 0;

		return $this->renderTemplate('hub/pages/entries/view', [
			'entry' => $entry,
			'lastEdit' => $lastEdit,
			'selectedTab' => $tab,
			'stale' => $stale,
			'hasHistory' => $hasHistory,
			'hasRevisions' => $hasRevisions,
			'checks' => $hub->checks->forEntry($entry),
			...($tab === self::TAB_OVERVIEW ? [
				'referenceCount' => $references->countReferences($entry),
				'referencedCount' => $references->countReferenced($entry),
				'siteCount' => $hub->queries->total($entries->getSiteVariantsQuery($entry)),
				'usageCount' => $hub->usages->isEnabled() ? $hub->usages->countUsages($entry) : null,
			] : []),
			...($tab === self::TAB_HISTORY ? [
				'revisionCount' => $revisionCount,
				'draftCount' => $draftCount,
			] : []),
		]);
	}

	/**
	 * Opens a revision of an entry on the front end, as Craft's preview does: on a token rendering the revision in
	 * place of the entry. The token is only created as the revision is opened, as each one is stored until it expires.
	 */
	public function actionViewRevision(int $id, int $revisionId): Response
	{
		$entries = Hub::getInstance()->entries;

		$entry = $entries->getEntry($id) ?? throw new NotFoundHttpException('Entry not found.');

		$this->requireViewable($entry);

		$revision = $entries->getRevisionsQuery($entry)->id($revisionId)->with([])->one();

		if (!$revision instanceof Entry) {
			throw new NotFoundHttpException('Revision not found.');
		}

		// The first preview target of the section, like the CP's preview, falling back to the URL of the revision.
		$url = Fill::text(Row::value($revision->getPreviewTargets()[0] ?? null, 'url')) ?? $revision->getUrl() ?? throw new NotFoundHttpException('Revision has no URL.');

		$token = Craft::$app->getTokens()->createPreviewToken([
			'preview/preview', [
				'elementType' => Entry::class,
				'canonicalId' => $entry->id,
				'siteId' => $revision->siteId,
				'revisionId' => $revision->revisionId,
				'userId' => Craft::$app->getUser()->getId(),
			],
		]);

		if ($token === false) {
			throw new ServerErrorHttpException('Could not create a preview token.');
		}

		return $this->redirect(UrlHelper::urlWithToken($url, $token));
	}

	private function trashedEntryFilterFromRequest(): TrashedEntryFilter
	{
		$params = $this->filterParamsOfRequest();
		$entries = Craft::$app->getEntries();

		$filter = new TrashedEntryFilter();
		$filter->search = $params->search();
		$filter->sections = $params->list('section', array_map(fn(Section $section): string => $section->handle ?? '', $entries->getAllSections()));
		$filter->fields = $params->list('field', array_map(fn(FieldInfo $info): string => (string) $info->field->handle, array_filter(Hub::getInstance()->structure->getFields(), fn(FieldInfo $info): bool => $info->isNested)));
		$filter->types = $params->list('type', array_map(fn(EntryType $type): string => $type->handle ?? '', $entries->getAllEntryTypes()));
		$filter->deletedFrom = $params->date('deletedFrom');
		$filter->deletedTo = $params->date('deletedTo');

		return $filter;
	}

	/**
	 * Panels of the overview tab of an entry page, with what each lists.
	 *
	 * @return array<string,Closure():array{0:string,1:array<string,mixed>}>
	 */
	private function overviewPanels(Entry $entry): array
	{
		$hub = Hub::getInstance();

		return [
			'maintainers' => fn(): array => ['hub/_panels/element-maintainers', ['element' => $entry]],
			'sites' => fn(): array => ['hub/_panels/entries/sites', ['sites' => $hub->entries->getSiteVariantsQuery($entry)->all()]],
			'references' => fn(): array => ['hub/_panels/entries/references', ['references' => $hub->references->getReferences($entry)]],
			'referenced' => fn(): array => ['hub/_panels/referenced', ['referenced' => $hub->references->getReferenced($entry)]],
			'usages' => fn(): array => ['hub/_panels/usages', ['usages' => $hub->usages->getUsages($entry), 'total' => $hub->usages->countUsages($entry)]],
		];
	}

	/**
	 * Panels of the history tab of an entry page: its drafts and, for entries with versioning, its revisions, a page of
	 * them at a time.
	 *
	 * @return array<string,Closure():array{0:string,1:array<string,mixed>}>
	 */
	private function historyPanels(Entry $entry): array
	{
		$entries = Hub::getInstance()->entries;

		return [
			'drafts' => fn(): array => ['hub/_panels/entries/drafts', ['entry' => $entry, 'drafts' => $entries->getDraftsQuery($entry)->all()]],
			'activity' => fn(): array => ['hub/_panels/activity', ['subject' => ActivitySubject::Entry->value, 'id' => $entry->id]],
			...($entry->hasRevisions() ? ['revisions' => function () use ($entry, $entries): array {
				[$pageInfo, $revisions] = Hub::getInstance()->queries->paginateQuery($this->paginator(), $entries->getRevisionsQuery($entry));

				return ['hub/_panels/entries/revisions', [
					'entry' => $entry,
					'revisions' => $revisions,
					'pageInfo' => $pageInfo,
					'currentRevision' => $entry->getCurrentRevision(),
				]];
			}] : []),
		];
	}
}
