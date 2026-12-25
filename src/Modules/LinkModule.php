<?php declare(strict_types=1);

/**
 * This file is part of the Texy! (https://texy.deegee.dev)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Texy\Markdown\Modules;

use Texy;
use Texy\Markdown\Parsing\Escaping;
use Texy\Markdown\Parsing\ParseState;
use Texy\Markdown\Parsing\Patterns;
use Texy\Markdown\Parsing\PendingImageNode;
use Texy\Markdown\Parsing\Titles;
use Texy\Markdown\Syntax;
use Texy\Nodes;
use Texy\Parsing\Engine;
use Texy\Parsing\ParseContext;
use Texy\Range;
use function strlen;


/**
 * `[text](/url "title")`, `[text][ref]`, `[ref]` and their `!` image variants.
 * References resolve at match time; an unresolvable one refuses the match.
 * @internal
 */
final class LinkModule extends Texy\Module
{
	public function __construct(
		private ParseState $state,
		private Texy\Config $config,
	) {
	}


	public function register(Engine $engine): void
	{
		// a destination written without pointy brackets may not begin with one either
		$dest = '(?:<(?:[^<>\n\\\]++|\\\.)*+>|(?!<)(?:[^ \t\n()\\\[:cntrl:]]++|\\\.|' . Patterns::buildNested('\(', '\)') . ')*+)';
		// only the last of the leading spaces can be given back, as the one between a missing destination and a title
		$tail = '(?:\((?<inl>(?>[ \t\n]*(?=[ \t\n]))?+[ \t\n]?(?<dest>' . $dest . ')(?:[ \t\n]++(?<ttl>' . Patterns::LinkTitle . '))?[ \t\n]*+)\)'
			. '|(?<ref>\[(?:[^\[\]\\\]++|\\\.)*+\])?)';
		$text = '(?<brk>' . Patterns::buildNested('\[', '\]') . ')';

		// The image is registered first and starts one character earlier, so for `![x]`
		// it wins on both counts; the link pattern needs no lookbehind to stay out of
		// its way. A lookbehind would in fact be harmful - it inspects the source byte,
		// which is still `!` after an escape has consumed `\!`, and the inline parser
		// never re-searches a pattern whose candidate came back empty.
		$engine->addInline(Syntax::Image, '~!' . $text . $tail . '~', $this->parseImage(...));
		$engine->addInline(Syntax::Link, '~' . $text . $tail . '~', $this->parseLink(...));
	}


	/**
	 * @param  array{0: string, brk: string, inl: ?string, dest: ?string, ttl: ?string, ref: ?string, ...}  $m
	 * @param  array{0: int, brk: int, ...}  $offsets
	 */
	private function parseImage(ParseContext $ctx, array $m, array $offsets): ?Nodes\InlineNode
	{
		$label = substr($m['brk'], 1, -1);
		$range = new Range($offsets[0], strlen($m[0]));

		if ($m['inl'] !== null) {
			return new PendingImageNode(
				Escaping::cleanDestination($m['dest'] ?? ''),
				$ctx->parseInline($label, $offsets['brk'] + 1),
				Escaping::cleanTitle($m['ttl']),
				$range,
				self::locateTarget($m, $offsets),
			);
		}

		$definition = $this->state->findDefinition(self::getReference($m['ref'], $label));
		if ($definition === null) {
			$this->state->addUnresolvedImage($offsets['brk'], $offsets['ref'] ?? null);
			return null;
		}

		return new PendingImageNode(
			$definition['url'],
			$ctx->parseInline($label, $offsets['brk'] + 1),
			$definition['title'],
			$range,
			self::locateTarget($m, $offsets),
		);
	}


	/**
	 * @param  array{0: string, brk: string, inl: ?string, dest: ?string, ttl: ?string, ref: ?string, ...}  $m
	 * @param  array{0: int, brk: int, ...}  $offsets
	 */
	private function parseLink(ParseContext $ctx, array $m, array $offsets): ?Nodes\InlineNode
	{
		$label = substr($m['brk'], 1, -1);

		// code spans, autolinks and raw HTML take precedence: refuse, the position goes back
		if (substr_count($label, '`') % 2 || substr_count($label, '<') !== substr_count($label, '>')) {
			return null;
		}

		if ($m['inl'] !== null) {
			$ref = null;
			$url = Escaping::cleanDestination($m['dest'] ?? '');
			$title = Escaping::cleanTitle($m['ttl']);
		} else {
			$ref = self::getReference($m['ref'], $label);
			['url' => $url, 'title' => $title] = $this->state->findDefinition($ref) ?? ['url' => null, 'title' => null];
			// a reference neither the document nor the resolver can resolve is refused before its text is read
			if ($url === null && !$this->isResolvable($ref, $offsets['brk'])) {
				return null;
			}
		}

		$textOffset = $offsets['brk'] + 1;
		$content = $this->state->readLinkText($textOffset, strlen($label), fn() => $ctx->parseInline($label, $textOffset));
		if ($content->findFirst(Nodes\LinkNode::class)) {
			return null; // links may not nest
		}

		$link = new Nodes\LinkNode(
			$url,
			$content,
			Titles::forLink($title),
			new Range($offsets[0], strlen($m[0])),
			isBareRef: $ref !== null && strlen($m['ref'] ?? '') <= 2, // [page] or [page][]
			ref: $ref,
			syntax: Syntax::Link,
			textRange: new Range($textOffset, strlen($label)),
			urlRange: self::locateTarget($m, $offsets),
		);

		if ($ref === null || $url !== null) {
			return $link;
		}

		return $this->state->resolveLink($offsets[0], strlen($m[0]), function () use ($ref, $link): ?Nodes\LinkNode {
			$link->url = $this->config->resolveLink($ref, $link);
			return $link->url === null ? null : $link;
		});
	}


	/**
	 * The label a reference is looked up by: a full reference uses its own, a collapsed
	 * or shortcut one the link text.
	 */
	private static function getReference(?string $ref, string $label): string
	{
		return $ref !== null && $ref !== '' && $ref !== '[]' ? substr($ref, 1, -1) : $label;
	}


	/**
	 * Is a reference without a definition offered to the link resolver? Only one whose name
	 * could be the label of a definition, and never the brackets of an image.
	 */
	private function isResolvable(string $ref, int $offset): bool
	{
		return $this->config->linkResolver !== null
			&& !$this->state->isImageBracket($offset)
			&& trim($ref) !== ''
			&& preg_match('~' . Patterns::LinkLabel . '$~AD', $ref);
	}


	/**
	 * Where the target is written: the destination, the label of a full reference, or the text.
	 * @param  array{0: string, brk: string, inl: ?string, dest: ?string, ttl: ?string, ref: ?string, ...}  $m
	 * @param  array{0: int, brk: int, ...}  $offsets
	 */
	private static function locateTarget(array $m, array $offsets): Range
	{
		return match (true) {
			$m['inl'] !== null => new Range($offsets['dest'] ?? $offsets[0], strlen($m['dest'] ?? '')),
			$m['ref'] !== null && strlen($m['ref']) > 2 => new Range(($offsets['ref'] ?? $offsets[0]) + 1, strlen($m['ref']) - 2),
			default => new Range($offsets['brk'] + 1, strlen($m['brk']) - 2),
		};
	}
}
