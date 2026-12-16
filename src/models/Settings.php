<?php

declare(strict_types=1);

namespace SomehowDigital\Craft\Hub\models;

use craft\base\Model;

/**
 * The settings of the plugin, see the settings page and `config/hub.php`.
 *
 * @internal
 */
final class Settings extends Model
{
	/**
	 * Whether the items of the lists can be labeled and the lists filtered by their labels; the labels can be managed
	 * either way.
	 */
	public bool $enableLabels = true;

	/**
	 * Whether sections, entry types, fields and volumes can have maintainers, who are shown there and on the entries and assets
	 * in them, so editors know who to ask for help; maintainers are kept while it's off, and have no permissions of their own.
	 */
	public bool $enableMaintainers = false;

	/**
	 * Whether the index and detail pages have a diagnostics tab, listing the checks of their items.
	 */
	public bool $enableDiagnostics = true;

	/**
	 * Whether the index and detail pages have a statistics tab, summarizing their items.
	 */
	public bool $enableStatistics = true;

	/**
	 * Whether snapshots of the statistics are taken, so the statistics tabs show how they changed, see SnapshotService.
	 */
	public bool $enableSnapshots = true;

	/**
	 * A snapshot is taken every this many days.
	 */
	public int $snapshotInterval = 1;

	/**
	 * Snapshots are kept for this many days, deleted along with Craft's garbage; 0 keeps them forever.
	 */
	public int $snapshotRetentionDays = 730;

	/**
	 * Whether what users do is recorded in the activity log, which users who may view it find below the "Hub" navigation item.
	 */
	public bool $enableActivity = true;

	/**
	 * Activities are kept for this many days, deleted along with Craft's garbage; 0 keeps them forever.
	 */
	public int $activityRetentionDays = 90;

	/**
	 * Whether drafts created and deleted are recorded in the activity log too, rather than only once they're applied.
	 */
	public bool $activityDrafts = false;

	/**
	 * Whether the entries and assets the pages of the site load are recorded, so their usage tabs show the pages they're
	 * shown on, see UsageService.
	 */
	public bool $enableUsage = true;

	/**
	 * Pages not seen for this many days are forgotten, along with Craft's garbage; 0 keeps them forever.
	 */
	public int $usageRetentionDays = 90;

	/**
	 * Whether the entries and assets pages have a trash tab, listing the items in the trash to restore or delete them
	 * permanently, for users who may view it.
	 */
	public bool $enableTrash = true;

	/**
	 * Whether the files of assets moved to the trash are kept, by whatever deletes them, so the assets can be restored;
	 * they're deleted once the assets are deleted permanently, see TrashService. Off by default, as the files of public volumes
	 * stay reachable by their URLs until then.
	 */
	public bool $keepTrashedFiles = false;

	/**
	 * @return list<mixed>
	 */
	protected function defineRules(): array
	{
		return [
			[['enableLabels', 'enableMaintainers', 'enableDiagnostics', 'enableStatistics', 'enableSnapshots', 'enableActivity', 'activityDrafts', 'enableUsage', 'enableTrash', 'keepTrashedFiles'], 'boolean'],
			[['activityRetentionDays', 'snapshotRetentionDays', 'usageRetentionDays'], 'integer', 'min' => 0],
			[['snapshotInterval'], 'integer', 'min' => 1],
		];
	}
}
