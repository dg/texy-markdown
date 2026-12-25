<?php declare(strict_types=1);

/**
 * This file is part of the Texy! (https://texy.deegee.dev)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Texy\Markdown\Parsing;

use Texy\Nodes\InlineNode;
use Texy\Range;
use function strlen;


/**
 * A run of `*`, `_` or `~` with its left/right-flanking classification, left to EmphasisPass to pair.
 * @internal
 */
final class DelimiterNode extends InlineNode
{
	public string $char;

	/** length as written, which the "rule of three" is judged on even after characters are consumed */
	public int $origLength;
	public int $remaining;
	public bool $canOpen;
	public bool $canClose;


	public function __construct(
		public string $text,
		string $before,
		private string $after,
		public ?Range $range = null,
	) {
		$this->char = $text[0];
		$this->origLength = $this->remaining = strlen($text);
		$this->setBefore($before);
	}


	/** Classifies the run by the character in front of it, which a run parsed apart from it does not see. */
	public function setBefore(string $before): void
	{
		$beforeWs = $before === '' || (bool) preg_match('~^\s$~u', $before);
		$afterWs = $this->after === '' || (bool) preg_match('~^\s$~u', $this->after);
		$beforePunct = !$beforeWs && (bool) preg_match('~^[\p{P}\p{S}]$~u', $before);
		$afterPunct = !$afterWs && (bool) preg_match('~^[\p{P}\p{S}]$~u', $this->after);

		$leftFlanking = !$afterWs && (!$afterPunct || $beforeWs || $beforePunct);
		$rightFlanking = !$beforeWs && (!$beforePunct || $afterWs || $afterPunct);

		// _ is stricter than *, so that snake_case_words are not torn apart
		if ($this->char === '_') {
			$this->canOpen = $leftFlanking && (!$rightFlanking || $beforePunct);
			$this->canClose = $rightFlanking && (!$leftFlanking || $afterPunct);
		} else {
			$this->canOpen = $leftFlanking;
			$this->canClose = $rightFlanking;
		}
	}


	/** An opener gives its last characters to the pair. Returns where they are written. */
	public function takeEnd(int $count): ?Range
	{
		$this->remaining -= $count;
		$this->text = substr($this->text, 0, $this->remaining);
		if ($this->range === null) {
			return null;
		}

		$taken = new Range($this->range->offset + $this->remaining, $count);
		$this->range = new Range($this->range->offset, $this->remaining);
		return $taken;
	}


	/** A closer gives its first characters to the pair. Returns where they are written. */
	public function takeStart(int $count): ?Range
	{
		$this->remaining -= $count;
		$this->text = substr($this->text, $count);
		if ($this->range === null) {
			return null;
		}

		$taken = new Range($this->range->offset, $count);
		$this->range = new Range($this->range->offset + $count, $this->remaining);
		return $taken;
	}
}
