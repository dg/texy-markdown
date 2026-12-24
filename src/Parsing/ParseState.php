<?php declare(strict_types=1);

/**
 * This file is part of the Texy! (https://texy.deegee.dev)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Texy\Markdown\Parsing;

use Texy\Nodes\ContentNode;
use Texy\Nodes\LinkNode;
use function array_key_exists, strlen;


/**
 * Mutable state of one parse: the link reference definitions LinkDefinitionPass collects, and
 * what the links of the inline content being read leave behind by their position. Syntax
 * handlers hold this object and Markdown::parse() resets it, so a Markdown instance is
 * reusable but not reentrant.
 * @internal
 */
final class ParseState
{
	/** Short rows of tables are completed with at most this many cells in a document; a short text could ask for millions. */
	public const MaxAddedCells = 10_000;

	/** @var array<string, array{url: string, title: ?string}> */
	private array $definitions = [];

	/** how many bytes the references may still add to the document */
	private int $expansion = 0;

	/** @var array<string, ContentNode>  texts of links parsed in the inline content being read, by their position */
	private array $linkTexts = [];

	/** @var array<string, ?LinkNode>  links the resolver was asked about in the inline content being read, by their position */
	private array $resolvedLinks = [];

	/** @var array<int, true>  brackets of image references without a definition in the inline content being read, by their position */
	private array $imageBrackets = [];

	private int $addedCells = 0;


	public function reset(): void
	{
		$this->addedCells = 0;
		$this->definitions = [];
		$this->forgetPositions();
	}


	/** Counts the cells completing a row of a table, or refuses them over the limit of the document. */
	public function addCells(int $count): bool
	{
		if ($this->addedCells + $count > self::MaxAddedCells) {
			return false;
		}

		$this->addedCells += $count;
		return true;
	}


	/**
	 * The parsed text of a link, read once however many times the brackets around it are tried:
	 * a refused link is searched again from its next character, which lies inside its text.
	 * @param  \Closure(): ContentNode  $parse
	 */
	public function readLinkText(int $offset, int $length, \Closure $parse): ContentNode
	{
		return $this->linkTexts["$offset:$length"] ??= $parse();
	}


	/**
	 * A link the resolver finishes, or null when it refuses it, asked once however many times the
	 * link is tried: a link inside the text of a refused one is tried again.
	 * @param  \Closure(): ?LinkNode  $resolve
	 */
	public function resolveLink(int $offset, int $length, \Closure $resolve): ?LinkNode
	{
		$key = "$offset:$length";
		return array_key_exists($key, $this->resolvedLinks)
			? $this->resolvedLinks[$key]
			: $this->resolvedLinks[$key] = $resolve();
	}


	/**
	 * The brackets of an image reference without a definition, of its text and of its label,
	 * are no link for the link resolver: the reference stays text.
	 */
	public function addUnresolvedImage(int $text, ?int $label): void
	{
		$this->imageBrackets[$text] = true;
		if ($label !== null) {
			$this->imageBrackets[$label] = true;
		}
	}


	public function isImageBracket(int $offset): bool
	{
		return isset($this->imageBrackets[$offset]);
	}


	/** Positions in another inline content mean other links. */
	public function forgetPositions(): void
	{
		$this->linkTexts = [];
		$this->resolvedLinks = [];
		$this->imageBrackets = [];
	}


	/**
	 * Limits what the URLs and titles of definitions add to the document by being referred to
	 * over and over, to its own length, but at least 100 kB.
	 */
	public function limitExpansion(int $length): void
	{
		$this->expansion = max($length, 100_000);
	}


	/** The first definition of a label wins. */
	public function addDefinition(string $label, string $url, ?string $title): void
	{
		$this->definitions[Escaping::normalizeLabel($label)] ??= ['url' => $url, 'title' => $title];
	}


	/**
	 * The definition of a reference, counted against the limit, or null when there is none or the limit is reached.
	 * @return ?array{url: string, title: ?string}
	 */
	public function findDefinition(string $label): ?array
	{
		$definition = $this->definitions[Escaping::normalizeLabel($label)] ?? null;
		$length = strlen($definition['url'] ?? '') + strlen($definition['title'] ?? '');
		if ($length > $this->expansion) {
			return null;
		}

		$this->expansion -= $length;
		return $definition;
	}
}
