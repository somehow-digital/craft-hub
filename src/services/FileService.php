<?php

declare(strict_types=1);

namespace SomehowDigital\Craft\Hub\services;

use craft\db\Connection;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\elements\db\AssetQuery;
use craft\elements\User;
use craft\errors\ImageTransformException;
use craft\helpers\Image;
use craft\helpers\ImageTransforms;
use craft\helpers\Queue;
use craft\imagetransforms\ImageTransformer;
use craft\models\ImageTransform;
use craft\models\ImageTransformIndex;
use craft\models\VolumeFolder;
use craft\queue\jobs\GenerateImageTransform;
use craft\services\Assets;
use craft\services\Elements;
use craft\services\ImageTransforms as ImageTransformsService;
use craft\services\Volumes;
use craft\web\User as WebUser;
use SomehowDigital\Craft\Hub\enums\ActivityAction;
use SomehowDigital\Craft\Hub\enums\ActivitySubject;
use SomehowDigital\Craft\Hub\enums\CheckKind;
use SomehowDigital\Craft\Hub\helpers\Fill;
use SomehowDigital\Craft\Hub\helpers\Range;
use SomehowDigital\Craft\Hub\helpers\Row;
use SomehowDigital\Craft\Hub\models\FileFilter;
use Throwable;
use yii\base\Component;
use yii\base\Request;
use yii\db\Expression;

/**
 * Lists the files of all volumes and collects the details shown for a single file.
 *
 * @internal
 */
final class FileService extends Component
{
	public const USAGE_USED = 'used';
	public const USAGE_UNUSED = 'unused';

	public const SORT_FILE = 'file';
	public const SORT_VOLUME = 'volume';
	public const SORT_KIND = 'kind';
	public const SORT_DIMENSIONS = 'dimensions';
	public const SORT_SIZE = 'size';
	public const SORT_REFERENCES = 'references';
	public const SORT_PAGES = 'pages';
	public const SORT_UPLOADED = 'uploaded';

	/** Conditions matching the files of each orientation but square; files without dimensions match none. */
	private const ORIENTATION_CONDITIONS = [
		FileFilter::ORIENTATION_LANDSCAPE => '[[assets.width]] > [[assets.height]]',
		FileFilter::ORIENTATION_PORTRAIT => '[[assets.width]] < [[assets.height]]',
	];

	private const SQUARE_CONDITION = '[[assets.width]] = [[assets.height]]';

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
		private readonly ActivityService $activity,
		private readonly Connection $db,
		private readonly Elements $craftElements,
		private readonly ImageTransformsService $craftTransforms,
		private readonly Volumes $craftVolumes,
		private readonly Assets $craftAssets,
		private readonly Request $request,
		private readonly ?WebUser $user = null,
		array $config = [],
	) {
		parent::__construct($config);
	}

	/**
	 * Files of all volumes on the counted sites, narrowed by the given filters.
	 *
	 * @param string $sort one of the columns of {@see getSortColumns()}
	 * @param int $direction `SORT_ASC` or `SORT_DESC`
	 *
	 * @return AssetQuery<array-key,Asset>
	 */
	public function getQuery(FileFilter $filter, string $sort = self::SORT_UPLOADED, int $direction = SORT_DESC): AssetQuery
	{
		$review = $this->review;

		$query = Asset::find()
			->siteId($this->siteScope->getSiteIds())
			->unique()
			->orderBy($this->sortOrder($sort, $direction));

		if (($viewable = $this->viewableCondition()) !== null) {
			$query->andWhere($viewable);
		}

		// PostgreSQL's `like` is case-sensitive, unlike MySQL's with Craft's collation.
		$operator = $this->queries->likeOperator();

		if ($filter->search !== '') {
			$query->andWhere([
				'or',
				[$operator, 'assets.filename', $filter->search],
				[$operator, 'elements_sites.title', $filter->search],
			]);
		}

		if ($filter->labels !== []) {
			$query->andWhere($this->labels->condition(ColumnService::LIST_FILES, $filter->labels));
		}

		if ($filter->savedFilter !== null) {
			$query->andWhere($this->filters->elementCondition(CheckKind::Assets, $filter->savedFilter));
		}

		if ($filter->volumes !== []) {
			$query->volume($filter->volumes);
		}

		if ($filter->kinds !== []) {
			$query->kind($filter->kinds);
		}

		if ($filter->extensions !== []) {
			$query->andWhere(['or', ...array_map(fn(string $extension): array => [$operator, 'assets.filename', '%.' . $extension, false], $filter->extensions)]);
		}

		if ($filter->orientations !== []) {
			$query->andWhere(['or', ...array_map(fn(string $orientation): string => self::ORIENTATION_CONDITIONS[$orientation] ?? self::SQUARE_CONDITION, $filter->orientations)]);
		}

		if ($filter->uploaders !== []) {
			$query->andWhere(['assets.uploaderId' => $this->users->resolveIds($filter->uploaders)]);
		}

		if ($filter->usage === self::USAGE_USED || $filter->usage === self::USAGE_UNUSED) {
			$query->andWhere($filter->usage === self::USAGE_USED ? $review->referencedCondition() : $review->unreferencedCondition());
		}

		if ($filter->pages !== null) {
			$query->andWhere(UsageService::shownCondition($filter->pages === UsageService::PAGES_SHOWN));
		}

		$megabytes = fn(?float $value): ?int => $value !== null ? (int) round($value * 1024 * 1024) : null;

		$conditions = [
			Range::condition(new Expression($review->referenceCountSql()), $filter->referencesMin, $filter->referencesMax),
			Range::condition(new Expression(UsageService::countSql()), $filter->pagesMin, $filter->pagesMax),
			Range::condition('assets.size', $megabytes($filter->sizeMin), $megabytes($filter->sizeMax)),
			Range::condition('assets.width', $filter->widthMin, $filter->widthMax),
			Range::condition('assets.height', $filter->heightMin, $filter->heightMax),
		];

		foreach ($conditions as $condition) {
			if ($condition !== null) {
				$query->andWhere($condition);
			}
		}

		if (($uploaded = Range::dateParam($filter->uploadedFrom, $filter->uploadedTo)) !== null) {
			$query->dateCreated($uploaded);
		}

		if ($filter->missingAlt) {
			$query->andWhere($review->missingAltCondition());
		}

		if ($filter->oversized) {
			$query->andWhere($review->largeImageCondition());
		}

		return $query;
	}

	/**
	 * Lowercased filename extensions of all files, or of a volume's files, with how many files have them, most used first.
	 *
	 * @return array<string,int> extension => count
	 */
	public function getExtensions(?int $volumeId = null): array
	{
		$db = $this->db;

		// Everything after the last dot of the filename.
		$extension = $db->getIsPgsql()
			? "LOWER(SUBSTRING([[assets.filename]] FROM '\\.([^.]+)$'))"
			: "LOWER(SUBSTRING_INDEX([[assets.filename]], '.', -1))";

		$rows = $this->filesQuery()
			->select(['extension' => $extension, 'count' => 'COUNT(*)'])
			->andWhere(['like', 'assets.filename', '.'])
			->andFilterWhere(['assets.volumeId' => $volumeId])
			->groupBy(['extension'])
			->orderBy(['count' => SORT_DESC, 'extension' => SORT_ASC])
			->all();

		$counts = [];

		foreach ($rows as $row) {
			$counts[Row::string($row, 'extension')] = Row::int($row, 'count');
		}

		return $counts;
	}

	/**
	 * Users who uploaded files, or files to a volume, with how many files they uploaded, most uploads first.
	 *
	 * @return array<int,array{user:User,count:int}> keyed by user ID
	 */
	public function getUploaders(?int $volumeId = null): array
	{
		$counts = $this->filesQuery()
			->select(['assets.uploaderId', 'count' => 'COUNT(*)'])
			->andWhere(['not', ['assets.uploaderId' => null]])
			->andFilterWhere(['assets.volumeId' => $volumeId])
			->groupBy(['assets.uploaderId'])
			->orderBy(['count' => SORT_DESC])
			->pairs();

		if ($counts === []) {
			return [];
		}

		$users = $this->users->getUsers(array_map(Fill::int(...), array_keys($counts)));
		$uploaders = [];

		foreach ($counts as $id => $count) {
			if (isset($users[$id])) {
				$uploaders[Fill::int($id)] = ['user' => $users[$id], 'count' => Fill::int($count)];
			}
		}

		return $uploaders;
	}

	/**
	 * Columns the files can be sorted by, with the direction they sort in first: names ascending, numbers and dates descending.
	 *
	 * @return array<string,int> column => `SORT_ASC` or `SORT_DESC`
	 */
	public function getSortColumns(): array
	{
		return [
			self::SORT_FILE => SORT_ASC,
			self::SORT_VOLUME => SORT_ASC,
			self::SORT_KIND => SORT_ASC,
			self::SORT_DIMENSIONS => SORT_DESC,
			self::SORT_SIZE => SORT_DESC,
			self::SORT_REFERENCES => SORT_DESC,
			self::SORT_PAGES => SORT_DESC,
			self::SORT_UPLOADED => SORT_DESC,
		];
	}

	/**
	 * The file in the first selected site, or the current one, or in the first site it exists in.
	 */
	public function getFile(int $id): ?Asset
	{
		$asset = $this->siteScope->inSiteScope(Asset::find())->id($id)->status(null)->one();

		return $asset instanceof Asset ? $asset : null;
	}

	/**
	 * The file on each of the counted sites, to compare titles and alternative text.
	 *
	 * @return Asset[]
	 */
	public function getSiteVariants(Asset $asset): array
	{
		return $this->getSiteVariantsOf([$asset])[(int) $asset->id] ?? [];
	}

	/**
	 * Number of the sites {@see getSiteVariants()} lists the file on.
	 */
	public function countSiteVariants(Asset $asset): int
	{
		return $this->queries->total(Asset::find()
			->id($asset->id)
			->siteId($this->siteScope->getSiteIds())
			->status(null));
	}

	/**
	 * The files on each of the counted sites, loaded at once.
	 *
	 * @param Asset[] $assets
	 * @return array<int,Asset[]> keyed by asset ID
	 */
	public function getSiteVariantsOf(array $assets): array
	{
		if ($assets === []) {
			return [];
		}

		$variants = Asset::find()
			->id(array_map(fn(Asset $asset): ?int => $asset->id, $assets))
			->siteId($this->siteScope->getSiteIds())
			->status(null)
			->orderBy(['elements_sites.siteId' => SORT_ASC])
			->all();

		$grouped = [];
		foreach ($variants as $variant) {
			$grouped[(int) $variant->id][] = $variant;
		}

		return $grouped;
	}

	/**
	 * Image transforms generated for the file, newest first, with the URL, dimensions and size of each generated one.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function getTransforms(Asset $asset): array
	{
		return array_map(
			fn(array $transform): array => [
				...$transform,
				'url' => $this->getTransformUrl($asset, $transform),
				...$this->getTransformDimensions($asset, $transform),
				'size' => $this->getTransformSize($asset, $transform),
			],
			$this->getTransformsOf([$asset])[(int) $asset->id] ?? [],
		);
	}

	/**
	 * URL of a generated transform, or null while it isn't generated or no longer resolves to a transform.
	 *
	 * @param array<string,mixed> $transform
	 */
	public function getTransformUrl(Asset $asset, array $transform): ?string
	{
		if (!Row::bool($transform, 'fileExists') || Row::bool($transform, 'error')) {
			return null;
		}

		$model = $this->getTransformModel($transform);

		if (!$model instanceof ImageTransform) {
			return null;
		}

		// Named transforms are shared models, so the format is set on a copy
		$model = clone $model;
		$model->format = Row::stringOrNull($transform, 'format');

		return $asset->getUrl($model);
	}

	/**
	 * Dimensions the transform resizes the file to, worked out from the file's own dimensions like Craft does.
	 *
	 * @param array<string,mixed> $transform
	 * @return array{width:?int,height:?int}
	 */
	public function getTransformDimensions(Asset $asset, array $transform): array
	{
		$model = $this->getTransformModel($transform);

		if (!$model instanceof ImageTransform) {
			return ['width' => null, 'height' => null];
		}

		return ['width' => $asset->getWidth($model), 'height' => $asset->getHeight($model)];
	}

	/**
	 * Size in bytes of a transformed image Craft's transformer generated, or null while there's none or it can't be read.
	 * Other transformers, like those of image services, keep no files of their own to measure.
	 *
	 * @param array<string,mixed> $transform
	 */
	public function getTransformSize(Asset $asset, array $transform): ?int
	{
		if (!Row::bool($transform, 'fileExists') || Row::bool($transform, 'error') || !is_a(Row::string($transform, 'transformer'), ImageTransformer::class, true)) {
			return null;
		}

		$index = new ImageTransformIndex([
			'transformString' => $transform['transformString'],
			'filename' => $transform['filename'],
		]);

		// Craft keeps the path of a transformed image to its transformer, so it is asked for through a subclass
		$transformer = new class () extends ImageTransformer {
			public function getPath(Asset $asset, ImageTransformIndex $index): string
			{
				return $this->getTransformBasePath($asset) . $this->getTransformSubpath($asset, $index);
			}
		};

		try {
			return $asset->getVolume()->getTransformFs()->getFileSize($transformer->getPath($asset, $index));
		} catch (Throwable) {
			return null;
		}
	}

	/**
	 * Transform model of a generated transform, or null when its transform string no longer resolves to one.
	 *
	 * @param array<string,mixed> $transform
	 */
	private function getTransformModel(array $transform): ?ImageTransform
	{
		try {
			return ImageTransforms::normalizeTransform($transform['transformString']);
		} catch (ImageTransformException) {
			return null;
		}
	}

	/**
	 * Files with the IDs that the current user may save, along with the transforms deleted of each: all of them, or only
	 * those with the transform IDs, as picked on the page of a file. Files without any of them are left out.
	 *
	 * @param int[] $ids
	 * @param int[]|null $transformIds
	 * @return array{0:Asset[],1:array<int,array<int,array<string,mixed>>>} the files, and their transforms by their ID
	 */
	public function getDeletableTransforms(array $ids, ?array $transformIds = null): array
	{
		$service = $this->craftElements;
		$assets = $ids !== [] ? $this->siteScope->inSiteScope(Asset::find())->id($ids)->all() : [];
		$transforms = array_map(
			fn(array $own): array => $transformIds === null ? $own : array_values(array_filter($own, fn(array $transform): bool => in_array($transform['id'], $transformIds, true))),
			$this->getTransformsOf($assets),
		);
		$assets = array_values(array_filter($assets, fn(Asset $asset): bool => ($transforms[(int) $asset->id] ?? []) !== [] && $service->canSave($asset)));

		return [$assets, array_intersect_key($transforms, array_flip(array_map(fn(Asset $asset): int => (int) $asset->id, $assets)))];
	}

	/**
	 * Image transforms generated for the files, newest first, loaded at once.
	 *
	 * @param Asset[] $assets
	 * @return array<int,array<int,array<string,mixed>>> keyed by asset ID
	 */
	public function getTransformsOf(array $assets): array
	{
		if ($assets === []) {
			return [];
		}

		$rows = (new Query())
			->select(['id', 'assetId', 'transformString', 'transformer', 'filename', 'format', 'fileExists', 'inProgress', 'error', 'dateIndexed'])
			->from([Table::IMAGETRANSFORMINDEX])
			->where(['assetId' => array_map(fn(Asset $asset): ?int => $asset->id, $assets)])
			->orderBy(['dateIndexed' => SORT_DESC])
			->all();

		$grouped = [];
		foreach ($rows as $row) {
			$assetId = Row::int($row, 'assetId');
			unset($row['assetId']);

			$grouped[$assetId][] = [
				...$row,
				'id' => Row::int($row, 'id'),
				'fileExists' => Row::bool($row, 'fileExists'),
				'inProgress' => Row::bool($row, 'inProgress'),
				'error' => Row::bool($row, 'error'),
				// Without a requested format Craft picks one and names the file after it
				'outputFormat' => Fill::text(Row::value($row, 'format')) ?? Fill::text(strtolower(pathinfo(Row::string($row, 'filename'), PATHINFO_EXTENSION))),
				'dateIndexed' => Row::date($row, 'dateIndexed'),
			];
		}

		return $grouped;
	}

	/**
	 * Deletes generated transforms of the file, along with the transformed images Craft's transformer created.
	 * Transforms of other files are left alone, so IDs passed along with a file can't delete those. Craft tells of no
	 * transforms deleted this way, so they're recorded in the activity log here.
	 *
	 * @param int[] $ids
	 * @return int number of transforms deleted
	 */
	public function deleteTransforms(Asset $asset, array $ids): int
	{
		if ($ids === []) {
			return 0;
		}

		$rows = (new Query())
			->select(['id', 'assetId', 'transformer', 'filename', 'format', 'transformString', 'fileExists', 'inProgress', 'error'])
			->from([Table::IMAGETRANSFORMINDEX])
			->where(['id' => $ids, 'assetId' => $asset->id])
			->all();

		if ($rows === []) {
			return 0;
		}

		$transforms = $this->craftTransforms;

		foreach ($rows as $row) {
			$index = new ImageTransformIndex([
				...$row,
				'fileExists' => Row::bool($row, 'fileExists'),
				'inProgress' => Row::bool($row, 'inProgress'),
				'error' => Row::bool($row, 'error'),
			]);

			// Other transformers, like those of image services, keep no files of their own to delete.
			if ($index->fileExists && is_a($index->transformer, ImageTransformer::class, true)) {
				/** @var ImageTransformer $transformer */
				$transformer = $transforms->getImageTransformer($index->transformer);
				$transformer->deleteImageTransformFile($asset, $index);
			}
		}

		$this->db->createCommand()
			->delete(Table::IMAGETRANSFORMINDEX, ['id' => array_map(Fill::int(...), array_column($rows, 'id'))])
			->execute();

		$activity = $this->activity;
		$activity->record(
			ActivityAction::TransformsDeleted,
			ActivitySubject::Asset,
			$asset->id,
			$asset->getUiLabel(),
			['transforms' => array_values(array_unique(array_map(static fn(array $row): string => Row::string($row, 'transformString'), $rows)))],
			$asset->siteId,
		);

		return count($rows);
	}

	/**
	 * Folders the current user may move files to, by volume and path: those of the volumes they may save files in.
	 *
	 * @return array<int,VolumeFolder> keyed by folder ID
	 */
	public function getFolderTargets(): array
	{
		$user = $this->user?->getIdentity();

		if ($user === null) {
			return [];
		}

		$folders = [];

		foreach ($this->craftVolumes->getAllVolumes() as $volume) {
			if (!$user->can('saveAssets:' . ($volume->uid ?? ''))) {
				continue;
			}

			foreach ($this->craftAssets->findFolders(['volumeId' => $volume->id, 'order' => 'path']) as $folder) {
				$folders[(int) $folder->id] = $folder;
			}
		}

		return $folders;
	}

	/**
	 * Whether the current user may move the file to the folder, as Craft lets them: they may save and delete the file
	 * in its volume, and save files in the folder's volume. Files already in the folder aren't moved.
	 */
	public function canMoveTo(Asset $asset, VolumeFolder $folder): bool
	{
		$user = $this->user?->getIdentity();
		$service = $this->craftElements;
		$volume = $folder->getVolume();

		return $user !== null
			&& $asset->folderId !== $folder->id
			&& $user->can('saveAssets:' . ($volume->uid ?? ''))
			&& $service->canSave($asset)
			&& $service->canDelete($asset);
	}

	/**
	 * Image transforms defined in Craft that its own transformer generates, by name, keyed by their handle. Transforms of
	 * other transformers, like those of image services, keep no files to generate ahead.
	 *
	 * @return array<string,ImageTransform>
	 */
	public function getNamedTransforms(): array
	{
		$transforms = [];

		foreach ($this->craftTransforms->getAllTransforms() as $transform) {
			if ($transform->handle !== null && is_a($transform->getTransformer(), ImageTransformer::class, true)) {
				$transforms[$transform->handle] = $transform;
			}
		}

		uasort($transforms, fn(ImageTransform $a, ImageTransform $b): int => strnatcasecmp((string) $a->name, (string) $b->name));

		return $transforms;
	}

	/**
	 * Files with the IDs that the current user may view and Craft can transform: images it can manipulate.
	 *
	 * @param int[] $ids
	 * @return list<Asset>
	 */
	public function getTransformableFiles(array $ids): array
	{
		$service = $this->craftElements;
		$assets = $ids !== [] ? $this->siteScope->inSiteScope(Asset::find())->id($ids)->kind(Asset::KIND_IMAGE)->all() : [];

		return array_values(array_filter(
			$assets,
			fn(Asset $asset): bool => Image::canManipulateAsImage($asset->getExtension()) && $service->canView($asset),
		));
	}

	/**
	 * Queues generating the transforms of the file that aren't generated yet, as Craft does for those requested before they
	 * exist, so they're there once requested. Craft tells of no transforms generated this way, so they're recorded in the
	 * activity log here.
	 *
	 * @param ImageTransform[] $transforms
	 * @return int number of transforms queued
	 */
	public function generateTransforms(Asset $asset, array $transforms): int
	{
		/** @var ImageTransformer $transformer */
		$transformer = $this->craftTransforms->getImageTransformer(ImageTransformer::class);
		$queued = [];

		foreach ($transforms as $transform) {
			$index = $transformer->getTransformIndex($asset, $transform);

			if (!$index->fileExists && $index->id !== null) {
				Queue::push(new GenerateImageTransform(['transformId' => $index->id]));
				$queued[] = (string) $index->transformString;
			}
		}

		if ($queued === []) {
			return 0;
		}

		$activity = $this->activity;
		$activity->record(ActivityAction::TransformsGenerated, ActivitySubject::Asset, $asset->id, $asset->getUiLabel(), ['transforms' => $queued], $asset->siteId);

		return count($queued);
	}

	/**
	 * Condition limiting a query of files to those the current user may view, as Craft lets them: files of volumes they
	 * may view peer files in, and their own uploads in volumes they may view. Null for no limit: for admins and on the
	 * command line.
	 *
	 * @return array<int,mixed>|null
	 */
	public function viewableCondition(): ?array
	{
		$user = $this->user;

		if ($this->request->getIsConsoleRequest() || $user?->getIsAdmin() === true) {
			return null;
		}

		$peers = [];
		$own = [];

		foreach ($this->craftVolumes->getAllVolumes() as $volume) {
			if ($user?->checkPermission('viewPeerAssets:' . ($volume->uid ?? '')) === true) {
				$peers[] = $volume->id;
			} elseif ($user?->checkPermission('viewAssets:' . ($volume->uid ?? '')) === true) {
				$own[] = $volume->id;
			}
		}

		return ['or', ['assets.volumeId' => $peers], ['assets.volumeId' => $own, 'assets.uploaderId' => Fill::int($user?->getId())]];
	}

	/**
	 * Files that aren't deleted, regardless of sites, to aggregate their columns.
	 *
	 * @return Query<array-key,mixed>
	 */
	private function filesQuery(): Query
	{
		return (new Query())
			->from(['assets' => Table::ASSETS])
			->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[assets.id]]')
			->where(['elements.dateDeleted' => null]);
	}

	/**
	 * Sorting by volume, references and pages uses subqueries, as the asset query joins neither.
	 *
	 * @return array<string,int>
	 */
	private function sortOrder(string $sort, int $direction): array
	{
		$review = $this->review;

		$columns = match ($sort) {
			self::SORT_FILE => ['assets.filename'],
			self::SORT_VOLUME => ['(SELECT [[hubVolumes.name]] FROM ' . Table::VOLUMES . ' [[hubVolumes]] WHERE [[hubVolumes.id]] = [[assets.volumeId]])'],
			self::SORT_KIND => ['assets.kind'],
			self::SORT_DIMENSIONS => ['assets.width', 'assets.height'],
			self::SORT_SIZE => ['assets.size'],
			self::SORT_REFERENCES => [$review->referenceCountSql()],
			self::SORT_PAGES => [UsageService::countSql()],
			default => ['elements.dateCreated'],
		};

		return [...array_fill_keys($columns, $direction), 'elements.id' => $direction];
	}
}
