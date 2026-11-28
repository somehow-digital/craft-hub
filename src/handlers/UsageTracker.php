<?php

declare(strict_types=1);

namespace SomehowDigital\Craft\Hub\handlers;

use craft\base\ElementInterface;
use craft\elements\db\ElementQuery;
use craft\events\PopulateElementsEvent;
use craft\services\Sites;
use craft\web\Request;
use craft\web\Response;
use craft\web\UrlManager;
use craft\web\View;
use SomehowDigital\Craft\Hub\services\UsageService;
use yii\base\Event;

/**
 * Records the entries and assets the pages of the site load, and the templates loading them, while Settings::$enableUsage is on, see UsageService. Only
 * HTML pages served successfully count: not previews, actions like GraphQL, feeds or sitemaps, nor error pages.
 *
 * @internal
 */
final readonly class UsageTracker
{
	public function __construct(
		private UsageService $usages,
		private Request $request,
		private Response $response,
		private UrlManager $urlManager,
		private Sites $sites,
		private View $view,
		private TemplateTracker $templates = new TemplateTracker(),
	) {}

	public function register(): void
	{
		$this->view->registerTwigExtension($this->templates);
		Event::on(ElementQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENTS, fn(PopulateElementsEvent $event) => $this->usages->load($event->elements, $this->template(...)));
		// Once sent, as Craft sets the type of a rendered template only then, and the page isn't held up.
		$this->response->on(Response::EVENT_AFTER_SEND, fn() => $this->sent());
	}

	/**
	 * The innermost template running, told by the tracker Twig runs with, which is the first one registered.
	 */
	private function template(): ?string
	{
		return $this->tracker()->current();
	}

	private function tracker(): TemplateTracker
	{
		return $this->view->getTwig()->getExtension(TemplateTracker::class);
	}

	private function sent(): void
	{
		$request = $this->request;

		if (
			!$request->getIsGet()
			|| $request->getIsActionRequest()
			|| $request->getIsPreview()
			|| $request->getToken() !== null
			|| $this->response->getStatusCode() !== 200
			// Templates like `sitemap.xml` are sent as their own type.
			|| !str_contains((string) $this->response->getHeaders()->get('content-type'), 'text/html')
		) {
			return;
		}

		$page = $this->urlManager->getMatchedElement();
		$pageId = $page instanceof ElementInterface ? $page->getCanonicalId() : null;
		// Craft loads the element of the page before any template, which it's passed to, like an entry template.
		$pageTemplates = $pageId !== null ? implode(' → ', $this->tracker()->passedTo($pageId)) : '';

		// By its path in the site, rather than the host requested, which anyone may make up. Query strings are left out,
		// so searches and filters of a page count as the page.
		$this->usages->record((int) $this->sites->getCurrentSite()->id, $request->getPathInfo(), $pageId, $pageTemplates !== '' ? mb_substr($pageTemplates, 0, 255) : null, $this->tracker()->isCached());
	}
}
