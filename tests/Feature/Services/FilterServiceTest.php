<?php

declare(strict_types=1);

use craft\elements\conditions\SlugConditionRule;
use craft\elements\db\ElementQuery;
use craft\elements\User;
use craft\helpers\Json;
use LogicException;
use SomehowDigital\Craft\Hub\conditions\rules\HasUrlsConditionRule;
use SomehowDigital\Craft\Hub\conditions\SectionCondition;
use SomehowDigital\Craft\Hub\db\Tables;
use SomehowDigital\Craft\Hub\enums\CheckKind;
use SomehowDigital\Craft\Hub\Hub;
use SomehowDigital\Craft\Hub\models\EntryFilter;
use SomehowDigital\Craft\Hub\models\SavedFilter;
use SomehowDigital\Craft\Hub\models\SectionFilter;
use SomehowDigital\Craft\Hub\models\SectionInfo;
use SomehowDigital\Craft\Hub\services\WorkService;
use yii\caching\TagDependency;

beforeEach(function (): void {
	$this->createContentModel();

	// Filters offered to everyone have no user; the others are those of user 1.
	$this->db()->respond(sqlFrom(Tables::FILTERS), fn(string $sql): array => str_contains($sql, GLOBAL_FILTERS) ? [
		['id' => 1, 'kind' => 'sections', 'handle' => 'withoutUrls', 'userId' => null, 'name' => 'Hidden', 'description' => null, 'icon' => null, 'params' => null, 'matchCondition' => null, 'enabled' => 1, 'sortOrder' => 1, 'uid' => 'without-urls'],
		[
			'id' => 2, 'kind' => 'sections', 'handle' => null, 'userId' => null, 'name' => 'Public', 'description' => 'With URLs.', 'icon' => 'globe', 'params' => null,
			'matchCondition' => Json::encode(['class' => SectionCondition::class, 'conditionRules' => [['class' => HasUrlsConditionRule::class, 'value' => true]]]),
			'enabled' => 1, 'sortOrder' => 2, 'uid' => 'public',
		],
		[
			'id' => 3, 'kind' => 'entries', 'handle' => null, 'userId' => null, 'name' => 'Temporary', 'description' => null, 'icon' => null, 'params' => null,
			'matchCondition' => Json::encode(['conditionRules' => [['class' => SlugConditionRule::class, 'operator' => 'bw', 'value' => '__temp']]]),
			'enabled' => 0, 'sortOrder' => 1, 'uid' => 'temporary',
		],
		['id' => 4, 'kind' => 'sections', 'handle' => 'bogus', 'userId' => null, 'name' => null, 'description' => null, 'icon' => null, 'params' => null, 'matchCondition' => null, 'enabled' => 1, 'sortOrder' => 3, 'uid' => 'bogus'],
	] : [
		['id' => 5, 'kind' => 'sections', 'handle' => null, 'userId' => 1, 'name' => 'mine', 'description' => null, 'icon' => null, 'params' => Json::encode(['type' => 'channel', 'page' => '2']), 'matchCondition' => null, 'enabled' => 1, 'sortOrder' => 0, 'uid' => 'mine'],
		['id' => 6, 'kind' => 'sections', 'handle' => null, 'userId' => 1, 'name' => 'Empty ones', 'description' => null, 'icon' => null, 'params' => Json::encode(['empty' => '1']), 'matchCondition' => null, 'enabled' => 1, 'sortOrder' => 0, 'uid' => 'empty'],
	]);

});

it('lists the predefined filters of each kind in their own order, configured ones and custom ones in theirs', function (): void {
	$sections = array_values($this->hub()->filters->getFilters(CheckKind::Sections));

	expect(array_keys($this->hub()->filters->getFilters(CheckKind::Fields)))->toBe(['fields.unused', 'fields.empty'])
		->and(array_map(fn(SavedFilter $filter): string => $filter->getKey(), $sections))->toBe(['sections.empty', 'sections.stale', 'sections.withoutUrls', 'sections.public'])
		->and($sections[0]->id)->toBeNull()
		->and($sections[0]->getName())->toBe('Empty sections')
		->and($sections[0]->getListParams())->toBe(['empty' => '1'])
		->and($sections[2]->id)->toBe(1)
		->and($sections[2]->getName())->toBe('Hidden')
		->and($sections[2]->defaultName)->toBe('Sections without URLs')
		->and($sections[3]->isCustom())->toBeTrue()
		->and($sections[3]->getListParams())->toBe(['filter' => 'public']);
});

it('offers the filters of entries and assets on no page only while pages are recorded', function (bool $enabled): void {
	$this->hub()->settings->enableUsage = $enabled;
	$defaults = $this->hub()->filters->getDefaults();

	expect(isset($defaults['entries']['unshown'], $defaults['assets']['unshown']))->toBe($enabled);
})->with([true, false]);

it('offers the predefined filters with their configured thresholds, or their defaults', function (): void {
	$this->db()->respond(sqlFrom(Tables::FILTERS), [thresholdRow('assets', 'large', 12)]);
	$large = $this->hub()->filters->getFilter(CheckKind::Assets, 'large');

	expect($large?->params)->toBe(['sizeMin' => '12'])
		->and($large?->getThreshold())->toBe(12)
		->and($large->thresholdField['unit'] ?? null)->not->toBeNull()
		->and($this->hub()->filters->getThreshold(CheckKind::Assets, 'large'))->toBe(12)
		->and($this->hub()->filters->getThreshold(CheckKind::Users, 'idle'))->toBe(12)
		->and($this->hub()->filters->getThreshold(CheckKind::Users, 'locked'))->toBe(0)
		->and($this->hub()->filters->getFilter(CheckKind::Users, 'locked')?->thresholdField)->toBeNull();
});

it('finds filters by the handle of a predefined one or the UID of a custom one', function (): void {
	expect($this->hub()->filters->getFilter(CheckKind::Sections, 'withoutUrls')?->id)->toBe(1)
		->and($this->hub()->filters->getFilter(CheckKind::Sections, 'public')?->id)->toBe(2)
		->and($this->hub()->filters->getFilter(CheckKind::Sections, 'temporary'))->toBeNull();
});

it('builds the filter of a list from its params', function (): void {
	$filter = Hub::getInstance()->listFilters->createListFilter(CheckKind::Sections, ['type' => 'channel,bogus', 'q' => ' news ', 'filter' => 'public', 'empty' => '1']);
	if (!$filter instanceof SectionFilter) {
		throw new LogicException('Not a section filter.');
	}

	expect($filter)->toBeInstanceOf(SectionFilter::class)
		->and($filter->types)->toBe(['channel'])
		->and($filter->empty)->toBeTrue()
		->and($filter->search)->toBe('news')
		->and($filter->savedFilter)->toBe('public')
		->and(Hub::getInstance()->listFilters->createListFilter(CheckKind::Sections, ['filter' => 'bogus'])->savedFilter)->toBeNull()
		->and(Hub::getInstance()->listFilters->createListFilter(CheckKind::Entries, ['status' => 'disabled']))->toBeInstanceOf(EntryFilter::class);
});

it('finds the custom filters of a kind, whether offered in the filter bar or not', function (): void {
	expect($this->hub()->filters->getCustomFilter(CheckKind::Sections, 'public')?->name)->toBe('Public')
		->and($this->hub()->filters->getCustomFilter(CheckKind::Entries, 'public'))->toBeNull()
		->and($this->hub()->filters->getCustomFilter(CheckKind::Entries, 'temporary')?->enabled)->toBeFalse()
		->and($this->hub()->filters->getCustomFilter(CheckKind::Sections, 'without-urls'))->toBeNull();
});

it('lists the own filters of a user by their name, with their filters only', function (): void {
	$own = $this->hub()->filters->getOwnFilters(CheckKind::Sections, 1);

	expect(array_map(fn(SavedFilter $filter): string => $filter->name, $own))->toBe(['Empty ones', 'mine'])
		->and($own[1]->params)->toBe(['type' => 'channel'])
		->and($own[1]->isOwn())->toBeTrue()
		->and($this->hub()->filters->getOwnFilterByName(CheckKind::Sections, 1, ' MINE ')?->id)->toBe(5)
		->and($this->hub()->filters->getOwnFilterByName(CheckKind::Sections, 1, 'other'))->toBeNull()
		->and($this->db()->queriesMatching('`userId`=1'))->not->toBeEmpty();
});

it('keeps only the params of a list that are its filters', function (): void {
	expect($this->hub()->filters->normalizeParams([
		'type' => 'channel',
		'q' => '  news ',
		'empty' => '',
		'hubSite' => 'en',
		'site' => 'en',
		'page' => '2',
		'sort' => 'name',
		'dir' => 'desc',
		'selection' => '1',
		'bogus-name' => '1',
		'list' => ['a'],
		'activity' => 'stale,none',
	]))->toBe(['activity' => 'stale,none', 'q' => 'news', 'type' => 'channel'])
		->and($this->hub()->filters->normalizeParams('type=channel'))->toBe([]);
});

it('saves a new custom filter last in the order of its kind, with its condition', function (): void {
	$this->db()->respond('MAX([[sortOrder]])', [['MAX(`sortOrder`)' => 4]]);

	$filter = new SavedFilter([
		'kind' => CheckKind::Sections,
		'name' => 'Public',
		'condition' => ['class' => SectionCondition::class, 'conditionRules' => [['class' => HasUrlsConditionRule::class, 'value' => true]]],
	]);

	expect($this->hub()->filters->saveFilter($filter))->toBeTrue()
		->and($filter->uid)->not->toBeNull()
		->and($this->db()->queriesMatching(sqlInsertInto(Tables::FILTERS))[0])->toContain("'Public'")->toContain('HasUrlsConditionRule')->toContain('`userId`');
});

it('saves the own filter of a user with its filters', function (): void {
	$filter = new SavedFilter(['kind' => CheckKind::Sections, 'userId' => 1, 'name' => 'Channels', 'params' => ['type' => 'channel']]);

	expect($this->hub()->filters->saveFilter($filter))->toBeTrue()
		->and($filter->sortOrder)->toBe(0)
		->and($this->db()->queriesMatching(sqlInsertInto(Tables::FILTERS))[0])->toContain('{\"type\":\"channel\"}')->toContain('`matchCondition`');
});

it('saves only the name and whether a predefined filter is enabled', function (): void {
	$filter = $this->hub()->filters->getFilterById(1) ?? throw new LogicException('Not found.');
	$filter->name = '';
	$filter->enabled = false;
	$filter->params = ['bogus' => '1'];

	expect($this->hub()->filters->saveFilter($filter))->toBeTrue();

	$update = $this->db()->queriesMatching(sqlUpdate(Tables::FILTERS))[0];

	expect($update)->toContain('`name`=NULL')->toContain('`enabled`=FALSE')->not->toContain('bogus');
});

it('forgets the work counts of all users once a filter is saved or deleted, as its threshold may change them', function (): void {
	$cache = Craft::$app->getCache() ?? throw new LogicException('No cache.');
	$probe = fn(): bool => $cache->set('probe', 1, 0, new TagDependency(['tags' => WorkService::CACHE_TAG]));
	$filter = $this->hub()->filters->getFilterById(1) ?? throw new LogicException('Not found.');

	$probe();
	$this->hub()->filters->saveFilter($filter);
	$saved = $cache->get('probe');
	$probe();
	$this->hub()->filters->deleteFilterById(2);

	expect($saved)->toBeFalse()->and($cache->get('probe'))->toBeFalse();
});

it('fails to save custom filters without a rule and own filters without filters', function (): void {
	$custom = new SavedFilter(['kind' => CheckKind::Entries, 'name' => 'All']);
	$own = new SavedFilter(['kind' => CheckKind::Entries, 'userId' => 1, 'name' => 'All']);
	$unnamed = new SavedFilter(['kind' => CheckKind::Entries, 'userId' => 1, 'params' => ['q' => 'news']]);

	expect($this->hub()->filters->saveFilter($custom))->toBeFalse()
		->and($custom->getErrors())->toHaveKey('condition')
		->and($this->hub()->filters->saveFilter($own))->toBeFalse()
		->and($own->getErrors())->toHaveKey('params')
		->and($this->hub()->filters->saveFilter($unnamed))->toBeFalse()
		->and($unnamed->getErrors())->toHaveKey('name')
		->and($this->db()->queriesMatching(sqlInsertInto(Tables::FILTERS)))->toBe([]);
});

it('deletes custom filters, or the own ones of a user', function (): void {
	$this->hub()->filters->deleteFilterById(2);
	$this->hub()->filters->deleteFilterById(5, 1);

	$deletes = $this->db()->queriesMatching(sqlDeleteFrom(Tables::FILTERS));

	expect($deletes[0])->toContain('`id`=2')->toContain('`handle` IS NULL')->toContain(GLOBAL_FILTERS)
		->and($deletes[1])->toContain('`id`=5')->toContain('`userId`=1');
});

it('reorders the filters offered to everyone and gives the predefined ones a row', function (): void {
	$this->hub()->filters->reorderFilters([2, 1]);
	$this->hub()->filters->saveDefaults();

	expect($this->db()->queriesMatching(sqlUpdate(Tables::FILTERS))[0])->toContain('`sortOrder`=1')->toContain('`id`=2')->toContain(GLOBAL_FILTERS)
		->and($this->db()->queriesMatching(sqlInsertInto(Tables::FILTERS)))->toHaveCount(35);
});

it('narrows the elements to those a custom filter matches, on the selected sites', function (): void {
	$this->db()->respond(sqlFrom(Tables::FILTERS), [[
		'id' => 3, 'kind' => 'entries', 'handle' => null, 'userId' => null, 'name' => 'Temporary', 'description' => null, 'icon' => null, 'params' => null,
		'matchCondition' => Json::encode(['conditionRules' => [['class' => SlugConditionRule::class, 'operator' => 'bw', 'value' => '__temp']]]),
		'enabled' => 1, 'sortOrder' => 1, 'uid' => 'temporary',
	]]);

	$filter = new EntryFilter();
	$filter->savedFilter = 'temporary';

	$conditions = conditions(Hub::getInstance()->entries->getQuery($filter));
	$matching = at(end($conditions), 'elements.id');

	expect($matching)->toBeInstanceOf(ElementQuery::class)
		->and(at($matching, 'slug'))->toBe('__temp*')
		->and(at($matching, 'siteId'))->toBe([1, 2])
		->and(array_values(arrayAt($matching, 'select')))->toBe(['elements.id'])
		->and($this->hub()->filters->elementCondition(CheckKind::Entries, 'bogus'))->toBe(['elements.id' => 0])
		->and($this->hub()->filters->elementCondition(CheckKind::Sections, 'temporary'))->toBe(['elements.id' => 0]);
});

it('filters the structure lists by the condition of a custom filter', function (): void {

	$public = new SectionFilter();
	$public->savedFilter = 'public';

	$gone = new SectionFilter();
	$gone->savedFilter = 'bogus';

	expect(array_values(array_map(fn(SectionInfo $info): ?string => $info->section->handle, Hub::getInstance()->lists->getSections($public))))->toBe(['news', 'pages'])
		->and(Hub::getInstance()->lists->getSections($gone))->toBe([])
		->and($this->hub()->filters->infoCondition(CheckKind::Sections, null))->toBeNull()
		->and($this->hub()->filters->infoCondition(CheckKind::Sections, 'bogus'))->toBeFalse();
});

it('lists the saved filters of a list for its filter bar', function (): void {
	$this->request();
	mocked(Craft::$app->getUser())->shouldReceive('getIdentity')->andReturn(new User(['id' => 1, 'username' => 'admin', 'admin' => true]));

	$menu = $this->hub()->filters->getMenu(CheckKind::Sections, 'hub/structure/sections', 'public');

	expect($menu['kind'])->toBe('sections')
		->and($menu['current'])->toBe('public')
		->and(array_column(arrayAt($menu, 'shared'), 'name'))->toBe(['Empty sections', 'Stale sections', 'Hidden', 'Public'])
		->and($menu['shared'][3]['params'])->toBe(['filter' => 'public'])
		->and($menu['shared'][3]['custom'])->toBe('public')
		->and(array_column(arrayAt($menu, 'own'), 'id'))->toBe([6, 5])
		->and($menu['canManage'])->toBeTrue()
		->and($menu['manageUrl'])->toContain('#hub-filters-sections');
});
