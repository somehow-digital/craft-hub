<?php

declare(strict_types=1);

namespace SomehowDigital\Craft\Hub\handlers;

use craft\base\ElementInterface;
use craft\web\twig\nodes\CacheNode;
use SomehowDigital\Craft\Hub\helpers\Fill;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Node\BlockNode;
use Twig\Node\BodyNode;
use Twig\Node\MacroNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\Node\Nodes;
use Twig\NodeVisitor\NodeVisitorInterface;

/**
 * Keeps track of the template running, like an included partial, which Craft only knows of the template it was asked to
 * render: templates, and their blocks and macros, which run in the templates calling them, tell it as they start and
 * end, see TemplateNode. Templates also tell the elements they're passed, so the templates an element was passed to are
 * known, other than the layouts they extend, which share their variables. Registered by UsageTracker, as templates are
 * compiled.
 *
 * @internal
 */
final class TemplateTracker extends AbstractExtension implements NodeVisitorInterface
{
	/** @var list<string> names of the templates running, the innermost last */
	private array $running = [];

	/** @var array<string,array<int,true>> IDs of the elements passed to each template, by its name, in the order they started */
	private array $passed = [];

	/** whether the next template starting is the layout of the one before */
	private bool $layout = false;

	/** `{% cache %}` tags started whose bodies didn't run, served from the cache */
	private int $cached = 0;

	/**
	 * A template, or one of its blocks or macros, starts, along with the variables of a template, which extends a layout
	 * if `$extends`.
	 *
	 * @param array<mixed>|null $context
	 */
	public function enter(string $name, bool $extends = false, ?array $context = null): void
	{
		$this->running[] = $name;

		if ($context === null) {
			return;
		}

		if (!$this->layout) {
			foreach ($context as $value) {
				if ($value instanceof ElementInterface && $value->id !== null) {
					$this->passed[$name][(int) $value->getCanonicalId()] = true;
				}
			}
		}

		$this->layout = $extends;
	}

	public function leave(): void
	{
		array_pop($this->running);
	}

	/**
	 * A `{% cache %}` tag starts, served from the cache unless its body runs, see miss().
	 */
	public function cache(): void
	{
		$this->cached++;
	}

	public function miss(): void
	{
		$this->cached--;
	}

	/**
	 * Whether a part of the page came from a `{% cache %}` tag, so the elements it shows weren't loaded.
	 */
	public function isCached(): bool
	{
		return $this->cached > 0;
	}

	/**
	 * Name of the innermost template running, null outside templates.
	 */
	public function current(): ?string
	{
		return $this->running[array_key_last($this->running) ?? -1] ?? null;
	}

	/**
	 * Names of the templates the element was passed to, other than layouts, the first one first.
	 *
	 * @return list<string>
	 */
	public function passedTo(int $elementId): array
	{
		return array_keys(array_filter($this->passed, fn(array $ids): bool => isset($ids[$elementId])));
	}

	/**
	 * @return list<NodeVisitorInterface>
	 */
	public function getNodeVisitors(): array
	{
		return [$this];
	}

	public function enterNode(Node $node, Environment $env): Node
	{
		return $node;
	}

	public function leaveNode(Node $node, Environment $env): Node
	{
		// Craft renders the template of the site's root, `index`, by an empty name.
		$name = Fill::text($node->getTemplateName()) ?? pathinfo($node->getSourceContext()?->getPath() ?? '', PATHINFO_FILENAME);

		if ($node instanceof ModuleNode) {
			$node->setNode('display_start', new Nodes([new TemplateNode('enter', [$name, $node->hasNode('parent')], true), $node->getNode('display_start')]));
			$node->setNode('display_end', new Nodes([new TemplateNode('leave'), $node->getNode('display_end')]));
		} elseif ($node instanceof BlockNode || $node instanceof MacroNode) {
			$node->setNode('body', new BodyNode([new TemplateNode('enter', [$name]), $node->getNode('body'), new TemplateNode('leave')]));
		} elseif ($node instanceof CacheNode) {
			$node->setNode('body', new Nodes([new TemplateNode('miss'), $node->getNode('body')]));

			return new Nodes([new TemplateNode('cache'), $node]);
		}

		return $node;
	}

	public function getPriority(): int
	{
		return 0;
	}
}
