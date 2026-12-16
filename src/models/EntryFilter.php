<?php

declare(strict_types=1);

namespace SomehowDigital\Craft\Hub\models;

use craft\base\Model;
use DateTime;

/**
 * Filters of the entries list. Lists hold their values as they appear in the URL; empty lists and null values don't filter.
 *
 * @internal
 */
final class EntryFilter extends Model
{
	/** matched against the title and slug */
	public string $search = '';

	/** @var string[] IDs of the labels, or `none` for unlabeled items, see LabelService::getFilterValues() */
	public array $labels = [];

	/** UID of a custom saved filter, whose condition the items match, see FilterService */
	public ?string $savedFilter = null;

	/** @var string[] section handles */
	public array $sections = [];

	/** @var string[] entry type handles */
	public array $types = [];

	/** whether the entries are section entries or nested entries (`section` or `nested`) */
	public ?string $origin = null;

	/** @var string[] handles of the fields owning the nested entries */
	public array $fields = [];

	/** @var string[] entry statuses (`live`, `pending`, `expired`, `disabled`) */
	public array $statuses = [];

	/** @var array<int|string> IDs of the entries' authors, or `me` for the user viewing the list, see FilterParams::users() */
	public array $authors = [];

	/** @var array<int|string> IDs of the users who last edited the entries, or `me`, see EditService */
	public array $editors = [];

	/** whether the entries are referenced through a relation field (`referenced` or `unreferenced`) */
	public ?string $usage = null;

	public ?int $referencesMin = null;

	/** whether the entries are shown on pages of the site (`shown` or `unshown`), see UsageService */
	public ?string $pages = null;

	public ?int $pagesMin = null;

	public ?int $pagesMax = null;

	public ?int $referencesMax = null;

	/** post dates, both days included */
	public ?DateTime $postedFrom = null;

	public ?DateTime $postedTo = null;

	/** dates of the last update, both days included */
	public ?DateTime $updatedFrom = null;

	public ?DateTime $updatedTo = null;

	/** only entries no person has edited within this many months */
	public ?int $staleMonths = null;

	/** only entries with drafts */
	public bool $drafts = false;

	/** only entries with drafts or unsaved changes of the user viewing the list */
	public bool $myDrafts = false;

	/** only enabled entries being published or expiring soon, see EntryService::COMING_UP_DAYS */
	public bool $comingUp = false;
}
