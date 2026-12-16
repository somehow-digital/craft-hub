<?php

declare(strict_types=1);

namespace SomehowDigital\Craft\Hub\controllers;

use Craft;
use craft\base\FieldInterface;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\UrlHelper;
use craft\models\EntryType;
use craft\models\Section;
use craft\models\UserGroup;
use craft\models\Volume;
use SomehowDigital\Craft\Hub\enums\CheckKind;
use SomehowDigital\Craft\Hub\enums\Page;
use SomehowDigital\Craft\Hub\enums\Permission;
use SomehowDigital\Craft\Hub\helpers\Fill;
use SomehowDigital\Craft\Hub\helpers\Ids;
use SomehowDigital\Craft\Hub\Hub;
use SomehowDigital\Craft\Hub\models\ActivityFilter;
use SomehowDigital\Craft\Hub\models\EntryFilter;
use SomehowDigital\Craft\Hub\models\EntryTypeInfo;
use SomehowDigital\Craft\Hub\models\FieldInfo;
use SomehowDigital\Craft\Hub\models\FileFilter;
use SomehowDigital\Craft\Hub\models\FileKindInfo;
use SomehowDigital\Craft\Hub\models\FilterParams;
use SomehowDigital\Craft\Hub\models\ListSelection;
use SomehowDigital\Craft\Hub\models\SectionInfo;
use SomehowDigital\Craft\Hub\models\UserFilter;
use SomehowDigital\Craft\Hub\services\ColumnService;
use SomehowDigital\Craft\Hub\services\EntryService;
use SomehowDigital\Craft\Hub\services\FileService;
use SomehowDigital\Craft\Hub\services\LabelService;
use SomehowDigital\Craft\Hub\services\UserService;

/**
 * What the pages of Hub's lists are rendered with: the items filtered, sorted and paged by the request, their labels and
 * saved filters.
 *
 * @internal
 */
trait ListVariablesTrait
{
	/**
	 * The query params of the request, read as the values of a list's filters.
	 */
	protected function filterParamsOfRequest(): FilterParams
	{
		return new FilterParams($this->queryParams(), Craft::$app->getTimeZone());
	}

	/**
	 * Labels filter of a list, like `?label=1,4` or `?label=none` for unlabeled items.
	 *
	 * @return list<string>
	 */
	protected function labelsParam(): array
	{
		return $this->filterParamsOfRequest()->list('label', Hub::getInstance()->labels->getFilterValues());
	}

	/**
	 * Whether the options picked in the filters of a list are shown, which they aren't while reviewing a selection, nor for
	 * requests only reading its results.
	 */
	protected function showsFilterOptions(ListSelection $selection): bool
	{
		return !$selection->review && !$this->request->getHeaders()->has(self::RESULTS_HEADER);
	}

	/**
	 * URL of the options of a filter read from the database, loaded as its dropdown first opens (see OptionsController).
	 *
	 * @param array<string,int|string|null> $scope what the list is limited to
	 */
	protected function filterOptionsUrl(string $filter, array $scope = []): string
	{
		return UrlHelper::actionUrl('hub/options/index', Fill::truthy([
			'filter' => $filter,
			FilterParams::SITE_PARAM => Hub::getInstance()->siteScope->getSiteParam(),
			...$scope,
		]));
	}

	/**
	 * The filters of the list of a kind, set by the query params of the request.
	 */
	protected function listFilterFromRequest(CheckKind $kind): object
	{
		return Hub::getInstance()->listFilters->createListFilter($kind, $this->queryParams());
	}

	/**
	 * Template variables of the saved filters of a list (see the `saved-filters` component).
	 *
	 * @param string $path page the list is on, which the filters link to
	 * @param string|null $current UID of the custom filter applied
	 * @return array<string,mixed>
	 */
	protected function savedFilterVariables(CheckKind $kind, string $path, ?string $current): array
	{
		return ['savedFilters' => Hub::getInstance()->filters->getMenu($kind, $path, $current)];
	}

	/**
	 * Template variables of the labels of a list (see the `labels` and `labelPicker` macros): all labels, to label its
	 * items with and filter it by, and the labels of the items shown, by their ID; none while labels are disabled, so
	 * they're shown nowhere.
	 *
	 * @param int[] $ids IDs of the items shown
	 * @return array<string,mixed>
	 */
	protected function labelVariables(string $list, array $ids): array
	{
		$labels = Hub::getInstance()->labels;

		if (!$labels->isEnabled()) {
			return ['labelList' => $list, 'labels' => [], 'labelOptions' => [], 'itemLabels' => [], 'canApplyLabels' => false, 'canManageLabels' => false];
		}

		$all = $labels->getAllLabels();

		// Options of the filter, by their value, which Twig would renumber when merging them.
		$options = [];
		foreach ($all as $id => $label) {
			$options[$id] = ['label' => $label->name, 'title' => $label->description, 'icon' => $label->getIcon(), 'color' => $label->getColor()];
		}

		if ($options !== []) {
			$options[LabelService::LABEL_NONE] = ['label' => Craft::t('hub', 'Unlabeled'), 'color' => 'gray'];
		}

		return [
			'labelList' => $list,
			'labels' => $all,
			'labelOptions' => $options,
			'itemLabels' => $labels->getLabelsOf($list, $ids),
			'canApplyLabels' => $labels->canApply($list),
			'canManageLabels' => $labels->canManage(),
		];
	}

	/**
	 * Variables of the entries list, as `list`, filtered, sorted and paginated on the server. On section, entry type, field and user
	 * pages, it is limited to the entries of that section, entry type, nested entry field or author.
	 *
	 * @param string $path page the list is on, for its filters and sorting
	 * @return array<string,mixed>
	 */
	protected function entryListVariables(string $path, ?Section $section = null, ?EntryType $entryType = null, ?FieldInterface $field = null, ?User $author = null): array
	{
		$hub = Hub::getInstance();
		$entries = $hub->entries;
		$months = $hub->filters->getThreshold(CheckKind::Entries, 'stale');
		$entryTypes = $hub->structure->getEntryTypes();
		$nestedFields = array_filter($hub->structure->getFields(), fn(FieldInfo $info): bool => $info->isNested);

		// While reviewing the selection, only the list's own limits apply.
		$selection = Hub::getInstance()->bulkActions->selectionFor(ColumnService::LIST_ENTRIES, $path);
		/** @var EntryFilter $filter */
		$filter = $selection->review ? new EntryFilter() : $this->listFilterFromRequest(CheckKind::Entries);
		// Sections and fields widen each other, so on the page of one the other isn't taken from the request.
		$filter->sections = match (true) {
			$section instanceof Section => [$section->handle ?? ''],
			$field instanceof FieldInterface => [],
			default => $filter->sections,
		};
		$filter->types = $entryType instanceof EntryType ? [$entryType->handle ?? ''] : $filter->types;
		$filter->fields = match (true) {
			$field instanceof FieldInterface => [$field->handle ?? ''],
			$section instanceof Section => [],
			default => $filter->fields,
		};
		$filter->authors = $author instanceof User ? [$author->id ?? 0] : $filter->authors;

		// Only sections, nested entry fields and entry types used together, with the ones the list is limited to.
		$sectionIds = [];
		$fieldIds = [];
		$typeIds = [];
		foreach ($entryTypes as $info) {
			if ($entryType instanceof EntryType && $info->entryType->id !== $entryType->id) {
				continue;
			}

			foreach ($info->sections as $typeSection) {
				if (!$field instanceof FieldInterface && (!$section instanceof Section || $typeSection->id === $section->id)) {
					$sectionIds[(int) $typeSection->id] = true;
					$typeIds[(int) $info->entryType->id] = true;
				}
			}

			foreach ($info->nestedFields as $nestedField) {
				if (!$section instanceof Section && (!$field instanceof FieldInterface || $nestedField->id === $field->id)) {
					$fieldIds[(int) $nestedField->id] = true;
					$typeIds[(int) $info->entryType->id] = true;
				}
			}
		}

		$listFixed = match (true) {
			$section instanceof Section => 'section',
			$entryType instanceof EntryType => 'type',
			$field instanceof FieldInterface => 'field',
			$author instanceof User => 'author',
			default => null,
		};

		// All entries of a section or field have the same origin, and section entries no owner. On a user's page, they are
		// the author.
		$columns = $hub->columns->getColumns(ColumnService::LIST_ENTRIES, [
			...match (true) {
				$section instanceof Section => ['origin', 'owner'],
				$field instanceof FieldInterface => ['origin'],
				$fieldIds === [] => ['owner'],
				default => [],
			},
			...($author instanceof User ? ['creator'] : []),
			...($hub->usages->isEnabled() ? [] : ['pages']),
		]);
		$shown = $hub->columns->getShownKeys($columns);

		$sort = $this->listSort($entries->getSortColumns(), EntryService::SORT_UPDATED);

		$query = $entries->getQuery($filter, $sort->column, $sort->direction);
		$selection->limitQuery($query);

		// The owners of nested entries and the authors are shown with them, and the origin and maintainers of nested entries
		// are looked up through their owners.
		$with = [];
		if (array_intersect(['owner', 'origin', 'maintainers'], $shown) !== []) {
			$with[] = 'owner';
		}

		if (in_array('creator', $shown, true)) {
			$with[] = 'authors';
			$with[] = $hub->users->photoPlan('authors.photo');
		}

		if ($with !== []) {
			$query->with($with);
		}

		[$pageInfo, $results] = Hub::getInstance()->queries->paginate($this->paginator(), $query);
		$options = $this->showsFilterOptions($selection);

		$referenceCounts = in_array('references', $shown, true)
			? $hub->references->getReferenceCounts(Ids::of($results))
			: [];

		return ['list' => [
			'entries' => $results,
			'pageInfo' => $pageInfo,
			'referenceCounts' => $referenceCounts,
			'showsPages' => $hub->usages->isEnabled(),
			'pageCounts' => in_array('pages', $shown, true) ? $hub->usages->getUsageCounts(Ids::of($results)) : [],
			'lastEdited' => in_array('updated', $shown, true) ? $hub->edits->getLastEdited($results) : [],
			'sections' => array_filter($hub->structure->getSections(), fn(SectionInfo $info): bool => isset($sectionIds[(int) $info->section->id])),
			'nestedFields' => array_filter($nestedFields, fn(FieldInfo $info): bool => isset($fieldIds[(int) $info->field->id])),
			'entryTypes' => array_filter($entryTypes, fn(EntryTypeInfo $info): bool => isset($typeIds[(int) $info->entryType->id])),
			'statuses' => array_intersect_key(Entry::statuses(), array_flip($entries->getStatuses())),
			'staleMonths' => $months,
			'authorOptions' => $author instanceof User || !$options ? [] : $this->pickedUserOptions($filter->authors),
			'editorOptions' => $options ? $this->pickedUserOptions($filter->editors) : [],
			'optionsUrls' => array_map(fn(string $name) => $this->filterOptionsUrl($name, ['section' => $section?->id, 'type' => $entryType?->id, 'field' => $field?->id]), ['author' => 'author', 'editor' => 'editor']),
			'filter' => $filter,
			'listPath' => $path,
			'listFixed' => $listFixed,
			'columns' => $columns,
			...$this->savedFilterVariables(CheckKind::Entries, $path, $filter->savedFilter),
			...$this->labelVariables(ColumnService::LIST_ENTRIES, Ids::of($results)),
			...Hub::getInstance()->selection->variables($selection, $filter),
			...$sort->variables($path),
		]];
	}

	/**
	 * Variables of the files list, as `list`, filtered, sorted and paginated on the server.
	 * On volume and user pages, it is limited to the files of that volume or uploader.
	 *
	 * @param string $path page the list is on, for its filters and sorting
	 * @return array<string,mixed>
	 */
	protected function fileListVariables(string $path, ?Volume $volume = null, ?User $uploader = null): array
	{
		$hub = Hub::getInstance();
		$files = $hub->files;
		$fileKinds = $hub->volumes->getAllKinds();

		$selection = Hub::getInstance()->bulkActions->selectionFor(ColumnService::LIST_FILES, $path);
		/** @var FileFilter $filter */
		$filter = $selection->review ? new FileFilter() : $this->listFilterFromRequest(CheckKind::Assets);
		$filter->volumes = $volume instanceof Volume ? [$volume->handle ?? ''] : $filter->volumes;
		$filter->uploaders = $uploader instanceof User ? [$uploader->id ?? 0] : $filter->uploaders;

		// On a user's page, they are the uploader.
		$columns = $hub->columns->getColumns(ColumnService::LIST_FILES, [
			...($volume instanceof Volume ? ['volume'] : []),
			...($uploader instanceof User ? ['uploader'] : []),
			...($hub->usages->isEnabled() ? [] : ['pages']),
		]);

		$sort = $this->listSort($files->getSortColumns(), FileService::SORT_UPLOADED);

		$query = $files->getQuery($filter, $sort->column, $sort->direction);
		$selection->limitQuery($query);

		// The uploaders are shown with their files.
		if (in_array('uploader', $hub->columns->getShownKeys($columns), true)) {
			$query->with(['uploader', $hub->users->photoPlan('uploader.photo')]);
		}

		[$pageInfo, $assets] = Hub::getInstance()->queries->paginate($this->paginator(), $query);
		$options = $this->showsFilterOptions($selection);

		// Files without references are flagged next to their name, which is always shown.
		$referenceCounts = $hub->references->getReferenceCounts(Ids::of($assets));

		return ['list' => [
			'assets' => $assets,
			'pageInfo' => $pageInfo,
			'referenceCounts' => $referenceCounts,
			'showsPages' => $hub->usages->isEnabled(),
			'pageCounts' => in_array('pages', $hub->columns->getShownKeys($columns), true) ? $hub->usages->getUsageCounts(Ids::of($assets)) : [],
			'canDownload' => $hub->access->canAct(Page::Assets, Permission::DownloadAssets->value),
			'fileKinds' => $fileKinds,
			'volumes' => $hub->volumes->getVolumeModels(),
			'kindOptions' => $options ? $this->pickedKindOptions($filter->kinds) : [],
			'extensionOptions' => $options ? array_combine($filter->extensions, $filter->extensions) : [],
			'uploaderOptions' => $uploader instanceof User || !$options ? [] : $this->pickedUserOptions($filter->uploaders),
			'optionsUrls' => [
				'kind' => $this->filterOptionsUrl('kind'),
				'extension' => $this->filterOptionsUrl('extension', ['volume' => $volume?->id]),
				'uploader' => $this->filterOptionsUrl('uploader', ['volume' => $volume?->id]),
			],
			'filter' => $filter,
			'listPath' => $path,
			'listFixed' => match (true) {
				$volume instanceof Volume => 'volume',
				$uploader instanceof User => 'uploader',
				default => null,
			},
			'columns' => $columns,
			...$this->savedFilterVariables(CheckKind::Assets, $path, $filter->savedFilter),
			...$this->labelVariables(ColumnService::LIST_FILES, Ids::of($assets)),
			...Hub::getInstance()->selection->variables($selection, $filter),
			...$sort->variables($path),
		]];
	}

	/**
	 * Options of a filter by users, like the authors of entries: the user viewing the list first, as `me`, which saved
	 * filters keep to list each user's own items, then the users given.
	 *
	 * @param array<int,array{user:User,count?:int}> $users keyed by user ID
	 * @param bool $withMe whether the user viewing the list is offered
	 * @return array<int|string,array{label:string,user:User}>
	 */
	protected function userOptions(array $users, bool $withMe = true): array
	{
		$options = [];
		$me = Craft::$app->getUser()->getIdentity();

		if ($withMe && $me !== null) {
			$options[FilterParams::ME] = ['label' => Craft::t('hub', 'Me'), 'user' => $me];
		}

		foreach ($users as $id => $item) {
			$options[$id] = ['label' => $item['user']->name, 'user' => $item['user']];
		}

		return $options;
	}

	/**
	 * The options picked in a filter by users, which are shown before its options are loaded, naming it on its button.
	 *
	 * @param array<int|string> $values IDs, and `me`
	 * @return array<int|string,array{label:string,user:User}>
	 */
	protected function pickedUserOptions(array $values): array
	{
		$users = Hub::getInstance()->users->getUsers(array_values(array_filter($values, is_int(...))));

		return $this->userOptions(array_map(fn(User $user): array => ['user' => $user], $users), in_array(FilterParams::ME, $values, true));
	}

	/**
	 * Options of a filter by file kinds.
	 *
	 * @param array<string,FileKindInfo> $kinds
	 * @return array<string,array{label:string,icon:string,color:string}>
	 */
	protected function kindOptions(array $kinds): array
	{
		return array_map(fn(FileKindInfo $kind): array => ['label' => $kind->getLabel(), 'icon' => $kind->getIcon(), 'color' => $kind->getColor()], $kinds);
	}

	/**
	 * The options picked in a filter by file kinds, like pickedUserOptions().
	 *
	 * @param string[] $values
	 * @return array<string,array{label:string,icon:string,color:string}>
	 */
	protected function pickedKindOptions(array $values): array
	{
		return $this->kindOptions(array_intersect_key(Hub::getInstance()->volumes->getAllKinds(), array_flip($values)));
	}

	/**
	 * Options of the users filter of the activity log, by their value, which Twig would renumber when merging them: the
	 * users shown by their photos, deleted ones by an icon, and the activities without a user.
	 *
	 * @param array<int,array{label:string,user:User|null}> $userOptions see ActivityFeedService::getUserOptions()
	 * @return array<int|string,array<string,mixed>>
	 */
	protected function activityUserOptions(array $userOptions): array
	{
		$choices = array_map(fn(array $option): array => $option['user'] !== null ? $option : ['label' => $option['label'], 'icon' => 'user-slash', 'color' => 'gray'], $userOptions);

		return $choices + [ActivityFilter::USER_NONE => ['label' => Craft::t('hub', 'No user'), 'icon' => 'robot', 'color' => 'gray']];
	}

	/**
	 * Variables of the users list, as `list`, filtered, sorted and paginated on the server.
	 *
	 * @param string $path page the list is on, for its filters and sorting
	 * @return array<string,mixed>
	 */
	protected function userListVariables(string $path, ?UserGroup $group = null): array
	{
		$hub = Hub::getInstance();
		$users = $hub->users;
		$groups = $users->getGroups();

		$selection = Hub::getInstance()->bulkActions->selectionFor(ColumnService::LIST_USERS, $path);
		/** @var UserFilter $filter */
		$filter = $selection->review ? new UserFilter() : $this->listFilterFromRequest(CheckKind::Users);
		$filter->groups = $group instanceof UserGroup ? [$group->handle ?? ''] : $filter->groups;

		// Craft Solo has no groups, so neither the column nor the filter is offered, as on the page of a group.
		$columns = $hub->columns->getColumns(ColumnService::LIST_USERS, $groups === [] || $group instanceof UserGroup ? ['groups'] : []);
		$shown = $hub->columns->getShownKeys($columns);

		$sort = $this->listSort($users->getSortColumns(), UserService::SORT_CREATED);

		// Their photos are shown next to their names.
		$query = $users->getQuery($filter, $sort->column, $sort->direction)->with([$users->photoPlan()]);
		$selection->limitQuery($query);

		if (in_array('groups', $shown, true)) {
			$query->withGroups();
		}

		[$pageInfo, $results] = Hub::getInstance()->queries->paginate($this->paginator(), $query);
		$ids = Ids::of($results);
		$twoFactor = in_array('twoFactor', $shown, true) ? $users->getTwoFactor($ids) : [];

		return ['list' => [
			'users' => $results,
			'pageInfo' => $pageInfo,
			'entryCounts' => in_array('entries', $shown, true) ? $users->getEntryCounts($ids) : [],
			'assetCounts' => in_array('assets', $shown, true) ? $users->getAssetCounts($ids) : [],
			'twoFactor' => $twoFactor,
			'groups' => $groups,
			'statuses' => User::statuses(),
			'idleMonths' => $hub->filters->getThreshold(CheckKind::Users, 'idle'),
			'filter' => $filter,
			'listPath' => $path,
			'listFixed' => $group instanceof UserGroup ? 'group' : null,
			'columns' => $columns,
			...$this->savedFilterVariables(CheckKind::Users, $path, $filter->savedFilter),
			...$this->labelVariables(ColumnService::LIST_USERS, $ids),
			...Hub::getInstance()->selection->variables($selection, $filter),
			...$sort->variables($path),
		]];
	}
}
