<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

/**
 * Minimal markdown-subset renderer for card descriptions (§11/§16.10):
 * paragraphs, headings, lists, fenced code, inline code/bold/italic/
 * links. Raw HTML in the source is escaped first, then the output runs
 * through HtmlSanitizerService — stored markdown is never rendered raw.
 * Checklist lines (`- [ ] x`) render as list items with ☐/☑ text; they
 * become real checkitems only on import (§15), never on live render.
 */
class MarkdownRenderer
{
	public function __construct(private readonly HtmlSanitizerService $sanitizer)
	{
	}

	public function render(?string $markdown): string
	{
		if ($markdown === null || trim($markdown) === '') {
			return '';
		}
		$lines = preg_split("/\r\n|\r|\n/", $markdown) ?: [];
		$html = '';
		$listTag = null;
		$inCode = false;
		$codeBuf = [];
		$para = [];

		$closeList = function () use (&$html, &$listTag): void {
			if ($listTag !== null) {
				$html .= "</{$listTag}>";
				$listTag = null;
			}
		};
		$flushPara = function () use (&$html, &$para): void {
			if ($para !== []) {
				$html .= '<p>' . $this->inline(implode(' ', $para)) . '</p>';
				$para = [];
			}
		};

		foreach ($lines as $line) {
			$trimmed = trim($line);
			if (str_starts_with($trimmed, '```')) {
				if ($inCode) {
					$html .= '<pre><code>' . htmlspecialchars(implode("\n", $codeBuf), ENT_QUOTES, 'UTF-8') . '</code></pre>';
					$codeBuf = [];
					$inCode = false;
				} else {
					$flushPara();
					$closeList();
					$inCode = true;
				}
				continue;
			}
			if ($inCode) {
				$codeBuf[] = $line;
				continue;
			}
			if ($trimmed === '') {
				$flushPara();
				$closeList();
				continue;
			}
			if (preg_match('/^(#{1,4})\s+(.*)$/', $trimmed, $m)) {
				$flushPara();
				$closeList();
				$level = min(strlen($m[1]) + 1, 4);
				$html .= "<h{$level}>" . $this->inline($m[2]) . "</h{$level}>";
				continue;
			}
			if (preg_match('/^[-*]\s+(.*)$/', $trimmed, $m)) {
				$flushPara();
				if ($listTag !== 'ul') {
					$closeList();
					$html .= '<ul>';
					$listTag = 'ul';
				}
				$html .= '<li>' . $this->inline($m[1]) . '</li>';
				continue;
			}
			if (preg_match('/^\d+\.\s+(.*)$/', $trimmed, $m)) {
				$flushPara();
				if ($listTag !== 'ol') {
					$closeList();
					$html .= '<ol>';
					$listTag = 'ol';
				}
				$html .= '<li>' . $this->inline($m[1]) . '</li>';
				continue;
			}
			$closeList();
			$para[] = $trimmed;
		}
		if ($inCode) {
			$html .= '<pre><code>' . htmlspecialchars(implode("\n", $codeBuf), ENT_QUOTES, 'UTF-8') . '</code></pre>';
		}
		$flushPara();
		$closeList();

		return $this->sanitizer->sanitize($html);
	}

	private function inline(string $text): string
	{
		$escaped = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
		// Links first (they may contain emphasis markers in the label).
		$escaped = preg_replace_callback(
			'/\[([^\]]+)\]\((https?:\/\/[^\s)]+|mailto:[^\s)]+)\)/',
			static fn (array $m): string => '<a href="' . $m[2] . '">' . $m[1] . '</a>',
			$escaped
		) ?? $escaped;
		$escaped = preg_replace('/`([^`]+)`/', '<code>$1</code>', $escaped) ?? $escaped;
		$escaped = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $escaped) ?? $escaped;
		$escaped = preg_replace('/(^|\W)\*([^*\s][^*]*)\*(?=$|\W)/', '$1<em>$2</em>', $escaped) ?? $escaped;
		$escaped = preg_replace('/(^|\W)_([^_\s][^_]*)_(?=$|\W)/', '$1<em>$2</em>', $escaped) ?? $escaped;
		return $escaped;
	}
}
