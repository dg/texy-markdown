<?php declare(strict_types=1);

/**
 * Test: links without pointy brackets and the emphasis around them.
 */

use Tester\Assert;
use Texy\Markdown\Markdown;

require __DIR__ . '/../bootstrap.php';


test('an emphasis ends right behind a link', function () {
	$markdown = Markdown::gfm();
	$link = '<a href="http://www.a.b">www.a.b</a>';

	Assert::same("<p><strong>$link</strong> x</p>\n", $markdown->toHtml('**www.a.b** x'));
	Assert::same("<p><em>$link</em></p>\n", $markdown->toHtml('_www.a.b_'));
	Assert::same("<p><del>$link</del></p>\n", $markdown->toHtml('~~www.a.b~~'));
	Assert::same("<p>(<strong>$link</strong>).</p>\n", $markdown->toHtml('(**www.a.b**).'));
	Assert::same("<p><em><strong>$link</strong> c</em></p>\n", $markdown->toHtml('***www.a.b** c*'));
	Assert::same("<p><strong>see $link.</strong> x</p>\n", $markdown->toHtml('**see www.a.b.** x'));
	Assert::same(
		"<p><strong><a href=\"http://a.b/č\">http://a.b/č</a></strong></p>\n",
		$markdown->toHtml('**http://a.b/č**'),
	);
});


test('a delimiter behind a link does not open an emphasis', function () {
	$markdown = Markdown::gfm();
	Assert::same("<p><a href=\"http://www.a.b\">www.a.b</a>* c*</p>\n", $markdown->toHtml('www.a.b* c*'));
	Assert::same("<p><a href=\"http://www.a.b*c\">www.a.b*c</a>*</p>\n", $markdown->toHtml('www.a.b*c*'));
});
