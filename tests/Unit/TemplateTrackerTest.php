<?php

declare(strict_types=1);

use craft\elements\Entry;
use SomehowDigital\Craft\Hub\handlers\TemplateTracker;
use Twig\Environment;
use Twig\Error\Error;
use Twig\Extension\StringLoaderExtension;
use Twig\Loader\ArrayLoader;

/**
 * Renders the page template with the entry, telling what's running as `probe.now()` is printed.
 *
 * @param array<string,string> $templates
 * @return array{0:TemplateTracker,1:list<?string>}
 */
function trackTemplates(array $templates): array
{
	$tracker = new TemplateTracker();
	$probe = new class ($tracker) {
		/** @var list<?string> */
		public array $seen = [];

		public ?Environment $twig = null;

		public function __construct(
			private readonly TemplateTracker $tracker,
		) {}

		public function now(): string
		{
			$this->seen[] = $this->tracker->current();

			return '';
		}

		/**
		 * Renders a template like plugins do, carrying on if it fails.
		 */
		public function attempt(string $name): string
		{
			try {
				$this->twig?->render($name, ['probe' => $this]);
			} catch (Error) {
				// The page goes on without it.
			}

			return '';
		}

		public function fail(): never
		{
			throw new RuntimeException('Failing');
		}
	};

	$twig = new Environment(new ArrayLoader($templates));
	$twig->addExtension($tracker);
	$twig->addExtension(new StringLoaderExtension());

	$probe->twig = $twig;
	$twig->render('page', ['entry' => new Entry(['id' => 5]), 'probe' => $probe]);

	return [$tracker, $probe->seen];
}

it('tells the innermost template running, by its blocks and macros too', function (): void {
	[$tracker, $seen] = trackTemplates([
		'page' => "{% extends 'layout' %}{% import 'macros' as m %}{% block main %}{{ probe.now() }}{% include 'partial' %}{{ m.show(probe) }}{% endblock %}",
		'layout' => '{{ probe.now() }}{% block main %}{% endblock %}{{ probe.now() }}',
		'partial' => '{{ probe.now() }}',
		'macros' => '{% macro show(probe) %}{{ probe.now() }}{% endmacro %}',
	]);

	expect($seen)->toBe(['layout', 'page', 'partial', 'macros', 'layout'])
		->and($tracker->current())->toBeNull();
});

it('tells the templates an element was passed to, other than the layouts they extend', function (): void {
	[$tracker] = trackTemplates([
		'page' => "{% include 'entry' %}{% include 'partial' only %}",
		'entry' => "{% extends 'layout' %}{% block main %}{% include 'card' with {item: entry} only %}{% endblock %}",
		'layout' => "{% extends 'base' %}",
		'base' => '{% block main %}{% endblock %}',
		'partial' => '',
		'card' => '',
	]);

	expect($tracker->passedTo(5))->toBe(['page', 'entry', 'card'])
		->and($tracker->passedTo(6))->toBe([]);
});

it('carries on telling the template running once one that failed was caught', function (): void {
	[$tracker, $seen] = trackTemplates([
		'page' => "{{ probe.attempt('failing') }}{{ probe.now() }}{% block main %}{{ probe.attempt('failing') }}{{ probe.now() }}{% endblock %}",
		'failing' => "{% include 'partial' %}",
		'partial' => '{{ probe.now() }}{{ probe.fail() }}',
	]);

	expect($seen)->toBe(['partial', 'page', 'partial', 'page'])
		->and($tracker->current())->toBeNull();
});

it('counts templates rendered from strings as the template rendering them', function (): void {
	[$tracker, $seen] = trackTemplates([
		'page' => "{{ include(template_from_string('{{ probe.now() }}')) }}",
	]);

	expect($seen)->toBe(['page'])
		->and($tracker->passedTo(5))->toBe(['page']);
});
