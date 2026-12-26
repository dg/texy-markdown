<?php declare(strict_types=1);

/**
 * Test: the time of a conversion grows with the length of the input, not with its square.
 * @phpIni pcre.jit=0
 */

use Tester\Assert;
use Texy\Markdown\Markdown;
use Texy\Markdown\Syntax;

require __DIR__ . '/../bootstrap.php';


/** A linear conversion takes a small fraction of the limit, a quadratic one a multiple of it. */
function convertInTime(string $source, ?string $without = null): string
{
	$markdown = Markdown::gfm();
	if ($without !== null) {
		$markdown->allowedSyntax[$without] = false;
	}

	$time = -hrtime(true);
	$html = $markdown->toHtml($source);
	$time += hrtime(true);
	Assert::true($time < 2e9, sprintf('The conversion took %.1f s.', $time / 1e9));
	return $html;
}


test('a line of many pipes no delimiter row follows', function () {
	$source = str_repeat('|-|', 70_000) . ' a';

	Assert::contains('|-|', convertInTime($source));
});


test('spaces in a delimiter row', function () {
	// split between two repetitions, 1500 of them exceed the backtracking limit of PCRE
	$source = "|a\n|-" . str_repeat(' ', 20_000) . 'a';

	Assert::same("<p>|a |- a</p>\n", convertInTime($source));
	Assert::contains('<table>', convertInTime("|a\n|-" . str_repeat(' ', 20_000) . '|'));
});


test('blank lines inside a list item', function () {
	$source = '- a' . str_repeat("\n", 60_000) . '  b';

	Assert::same(Markdown::gfm()->toHtml("- a\n\n  b"), convertInTime($source));

	// only an item without content is ended by a second blank line
	Assert::same(Markdown::gfm()->toHtml("- b\n\n  c"), convertInTime("-\n  b\n\n  c"));
});


test('deep indentation', function () {
	$source = "- a\n" . str_repeat(' ', 120_000) . 'b';

	Assert::same(Markdown::gfm()->toHtml("- a\nb"), convertInTime($source));
});


test('spaces in front of the destination of a link', function () {
	$source = str_repeat(' ', 50_000) . 'a b)';

	Assert::same("<p>[]( a b)</p>\n", convertInTime('[](' . $source));
	Assert::same("<p>![]( a b)</p>\n", convertInTime('![](' . $source));
});


test('a run of characters an e-mail address may hold', function () {
	// the emphasis delimiters would take most of the time
	$run = str_repeat('_a', 30_000);

	Assert::contains('_a_a', convertInTime($run . ' a.', without: Syntax::Delimiter)); // without a dot, PCRE gives up at once
	Assert::contains('_a_a', convertInTime(str_repeat($run, 10), without: Syntax::Delimiter));
	Assert::contains('_a_a', convertInTime($run . '@example.com_', without: Syntax::Delimiter)); // no domain ends in _
	Assert::contains('mailto:_a_a', convertInTime($run . '@example.com', without: Syntax::Delimiter));
	Assert::contains('href="http://www.b.c">www.b.c</a>', convertInTime($run . '_www.b.c', without: Syntax::Delimiter)); // a link may begin in the run
});


test('what a link does not end with', function () {
	Assert::contains('>http://example.com/</a>&amp;a;', convertInTime('http://example.com/' . str_repeat('&a;', 20_000)));
	Assert::contains('>http://example.com/(.)</a>.)', convertInTime('http://example.com/(' . str_repeat('.)', 200_000)));
});


test('spaces inside a line', function () {
	Assert::same("<p>a b c</p>\n", convertInTime('a' . str_repeat(' ', 70_000) . "b\nc"));
});


test('constructs without an end in an HTML block', function () {
	Assert::contains('&lt;!--&lt;!--', convertInTime("<div>\n" . str_repeat('<!--', 20_000)));
	Assert::contains('&lt;?&lt;?', convertInTime("<div>\n" . str_repeat('<?', 40_000)));
	Assert::contains('&lt;![CDATA[&lt;![CDATA[', convertInTime("<div>\n" . str_repeat('<![CDATA[', 15_000)));
});


test('a construct without an end does not hide those behind it', function () {
	Assert::same("<p>x &lt;!-- <b>y</b></p>\n", convertInTime('x <!-- <b>y</b>'));
	Assert::same("<div>&lt;!-- <b>y</b></div>\n", convertInTime("<div>\n<!-- <b>y</b></div>"));
});


test('constructs of raw HTML without an end in a text', function () {
	Assert::contains('&lt;!--&lt;!--', convertInTime('a ' . str_repeat('<!--', 20_000) . ' >'));
	Assert::contains('&lt;?&lt;?', convertInTime('a ' . str_repeat('<?', 40_000) . '>'));
	Assert::contains('&lt;![CDATA[&lt;![CDATA[', convertInTime('a ' . str_repeat('<![CDATA[', 15_000) . '>'));
});
