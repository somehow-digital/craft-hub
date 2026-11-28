<?php

declare(strict_types=1);

namespace SomehowDigital\Craft\Hub\handlers;

use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Node\Node;

/**
 * Calls a method of TemplateTracker as the template runs, like TemplateTracker::enter() as it starts, with the arguments
 * given, followed by the variables of the template, if `$context`.
 *
 * @internal
 */
#[YieldReady]
final class TemplateNode extends Node
{
	/**
	 * @param list<scalar|null> $arguments
	 */
	public function __construct(string $method, array $arguments = [], bool $context = false)
	{
		parent::__construct([], ['method' => $method, 'arguments' => $arguments, 'context' => $context]);
	}

	public function compile(Compiler $compiler): void
	{
		/** @var string $method */
		$method = $this->getAttribute('method');
		/** @var list<scalar|null> $arguments */
		$arguments = $this->getAttribute('arguments');
		$compiler->write(sprintf('$this->env->getExtension(\\%s::class)->%s(', TemplateTracker::class, $method));

		foreach ($arguments as $argument) {
			$compiler->repr($argument)->raw(', ');
		}

		$compiler->raw($this->getAttribute('context') === true ? '$context' : '')->raw(");\n");
	}
}
