<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

/**
 * HTML allowlist sanitizer (ticketcheck HtmlSanitizerService pattern,
 * plancheck tag set). DOMDocument-based, no dependencies. Disallowed
 * tags are unwrapped (text kept) except script/style/iframe/object/
 * embed/form which are removed with their content. Links: http/https/
 * mailto only, target=_blank gains rel=noopener. Images are stripped
 * (card attachments are the file channel — no remote image fetching,
 * which also keeps imported markdown out of SSRF/tracking territory).
 */
class HtmlSanitizerService
{
	private const ALLOWED_TAGS = [
		'p', 'br', 'strong', 'em', 'u', 's', 'code', 'pre', 'blockquote',
		'h1', 'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'a', 'table', 'thead',
		'tbody', 'tr', 'th', 'td', 'hr', 'div', 'span',
	];

	private const DROP_WITH_CONTENT = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'svg', 'math', 'title', 'link', 'meta'];

	public function sanitize(string $html): string
	{
		if (trim($html) === '') {
			return '';
		}
		$dom = new \DOMDocument();
		$previous = libxml_use_internal_errors(true);
		$wrapped = '<div id="__plc_root">' . $html . '</div>';
		$dom->loadHTML('<?xml encoding="utf-8" ?>' . $wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);

		$root = $dom->getElementById('__plc_root');
		if ($root === null) {
			return htmlspecialchars($html, ENT_QUOTES, 'UTF-8');
		}
		$this->cleanNode($root);
		$out = '';
		foreach (iterator_to_array($root->childNodes) as $child) {
			$out .= $dom->saveHTML($child);
		}
		return trim($out);
	}

	private function cleanNode(\DOMNode $node): void
	{
		// Iterate a snapshot: we mutate the tree while walking.
		foreach (iterator_to_array($node->childNodes) as $child) {
			if ($child instanceof \DOMElement) {
				$tag = strtolower($child->tagName);
				if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
					$node->removeChild($child);
					continue;
				}
				if (!in_array($tag, self::ALLOWED_TAGS, true)) {
					// Unwrap: keep children, drop the tag itself.
					$this->cleanNode($child);
					while ($child->firstChild !== null) {
						$node->insertBefore($child->firstChild, $child);
					}
					$node->removeChild($child);
					continue;
				}
				$this->cleanAttributes($child, $tag);
				$this->cleanNode($child);
			} elseif ($child instanceof \DOMComment) {
				$node->removeChild($child);
			}
		}
	}

	private function cleanAttributes(\DOMElement $el, string $tag): void
	{
		$allowed = ['class'];
		if ($tag === 'a') {
			$allowed = ['href', 'title'];
		} elseif ($tag === 'td' || $tag === 'th') {
			$allowed = ['class', 'colspan', 'rowspan'];
		}
		foreach (iterator_to_array($el->attributes ?? []) as $attr) {
			/** @var \DOMAttr $attr */
			if (!in_array(strtolower($attr->nodeName), $allowed, true)) {
				$el->removeAttribute($attr->nodeName);
			}
		}
		if ($tag === 'a') {
			$href = trim($el->getAttribute('href'));
			if ($href !== '' && !preg_match('#^(https?://|mailto:)#i', $href)) {
				$el->removeAttribute('href');
			} elseif ($href !== '') {
				$el->setAttribute('rel', 'noopener noreferrer');
				if (preg_match('#^https?://#i', $href)) {
					$el->setAttribute('target', '_blank');
				}
			}
		}
	}
}
