<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Service\HtmlSanitizerService;
use OCA\PlanCheck\Service\MarkdownRenderer;
use PHPUnit\Framework\TestCase;

final class HtmlSanitizerMarkdownTest extends TestCase
{
	private HtmlSanitizerService $sanitizer;
	private MarkdownRenderer $renderer;

	protected function setUp(): void
	{
		$this->sanitizer = new HtmlSanitizerService();
		$this->renderer = new MarkdownRenderer($this->sanitizer);
	}

	public function testScriptTagRemovedWithContent(): void
	{
		$out = $this->sanitizer->sanitize('<p>ok</p><script>alert(1)</script>');
		self::assertStringContainsString('<p>ok</p>', $out);
		self::assertStringNotContainsString('alert', $out);
		self::assertStringNotContainsString('<script', $out);
	}

	public function testEventHandlerAttributesStripped(): void
	{
		$out = $this->sanitizer->sanitize('<p onclick="evil()">hi</p>');
		self::assertStringNotContainsString('onclick', $out);
		self::assertStringContainsString('hi', $out);
	}

	public function testJavascriptHrefRemovedHttpsKeptWithNoopener(): void
	{
		$bad = $this->sanitizer->sanitize('<a href="javascript:alert(1)">x</a>');
		self::assertStringNotContainsString('javascript:', $bad);

		$good = $this->sanitizer->sanitize('<a href="https://example.org/page">x</a>');
		self::assertStringContainsString('href="https://example.org/page"', $good);
		self::assertStringContainsString('noopener', $good);
	}

	public function testMarkdownEscapesRawHtmlAndRendersSubset(): void
	{
		$out = $this->renderer->render("Hello **world** <script>x</script>\n\n- [ ] task");
		self::assertStringContainsString('<strong>world</strong>', $out);
		self::assertStringContainsString('&lt;script&gt;', $out);
		self::assertStringNotContainsString('<script>', $out);
	}

	public function testMarkdownLinkRendered(): void
	{
		$out = $this->renderer->render('See [docs](https://example.org/docs)');
		self::assertStringContainsString('<a href="https://example.org/docs"', $out);
		self::assertStringContainsString('>docs</a>', $out);
	}

	public function testEmptyMarkdownRendersEmpty(): void
	{
		self::assertSame('', $this->renderer->render(null));
		self::assertSame('', $this->renderer->render(''));
		self::assertSame('', $this->sanitizer->sanitize(''));
	}
}
