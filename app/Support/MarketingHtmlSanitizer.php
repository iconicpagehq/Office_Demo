<?php

namespace App\Support;

/**
 * Allow-list HTML sanitiser for stored email bodies.
 *
 * Template HTML is written by a person in this app and mailed to a customer's
 * inbox, so it must not carry script, iframe, form or event-handler markup.
 * Everything not in config/marketing.php is removed rather than escaped, because
 * a pasted export from a drag-and-drop builder is otherwise free to arrive in
 * the mailbox looking like the app.
 *
 * Written directly against DOMDocument instead of pulling in a dependency: the
 * rule set this app needs is small (tags + attributes + href scheme), and an
 * HTML purifier cache directory on shared Hostinger hosting is a thing I would
 * rather not debug remotely.
 */
final class MarketingHtmlSanitizer
{
    /** Schemes an href may use. Anything else — including javascript: — is dropped. */
    private const ALLOWED_SCHEMES = ['http', 'https', 'mailto', 'tel'];

    /** Attributes whose value is a URL. */
    private const URL_ATTRS = ['href', 'src'];

    /**
     * @return array{html: string, removed: list<string>}
     */
    public function sanitize(?string $html): array
    {
        $removed = [];
        $html = (string) $html;

        if (trim($html) === '') {
            return ['html' => '', 'removed' => []];
        }

        $allowedTags = (array) config('marketing.allowed_tags', []);
        $allowedAttrs = (array) config('marketing.allowed_attrs', []);

        $document = $this->load($html);

        if ($document === null) {
            // Unparseable input is not a reason to mail raw HTML.
            return ['html' => htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true), 'removed' => ['*']];
        }

        $this->stripUnsafeNodes($document, $allowedTags, $removed);

        foreach ($document->getElementsByTagName('*') as $element) {
            /** @var \DOMElement $element */
            $this->sanitizeAttributes($element, $allowedAttrs, $removed);
        }

        return ['html' => $this->serialize($document), 'removed' => array_values(array_unique($removed))];
    }

    public function clean(?string $html): string
    {
        return $this->sanitize($html)['html'];
    }

    private function load(string $html): ?\DOMDocument
    {
        $previous = libxml_use_internal_errors(true);

        $document = new \DOMDocument('1.0', 'UTF-8');

        // The UTF-8 BOM declaration makes DOMDocument treat the input as UTF-8
        // rather than mangling every non-ASCII character into Windows-1252.
        $loaded = $document->loadHTML('<?xml encoding="UTF-8"?>'.$html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return null;
        }

        // Drop the encoding declaration node and any stray comments/PIs.
        foreach (iterator_to_array($document->childNodes) as $node) {
            if ($node instanceof \DOMProcessingInstruction || $node instanceof \DOMComment) {
                $document->removeChild($node);
            }
        }

        return $document;
    }

    /**
     * @param  list<string>  $allowedTags
     * @param  list<string>  $removed
     */
    private function stripUnsafeNodes(\DOMDocument $document, array $allowedTags, array &$removed): void
    {
        $allowed = array_flip(array_map('strtolower', $allowedTags));

        // Collect first, mutate second: removing a node invalidates the live list.
        $candidates = [];

        foreach ($document->getElementsByTagName('*') as $element) {
            $name = strtolower($element->nodeName);

            if (isset($allowed[$name])) {
                continue;
            }

            $candidates[] = $element;
            $removed[] = $name;
        }

        foreach ($candidates as $element) {
            /** @var \DOMElement $element */
            $parent = $element->parentNode;

            if ($parent === null) {
                continue;
            }

            // A <script> loses its contents; a <font> or <o:p> keeps them, so a
            // pasted Word export does not silently eat the email body.
            if (in_array(strtolower($element->nodeName), ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'link', 'meta'], true)) {
                $parent->removeChild($element);

                continue;
            }

            while ($element->firstChild) {
                $parent->insertBefore($element->firstChild, $element);
            }

            $parent->removeChild($element);
        }
    }

    /**
     * @param  array<string, list<string>>  $allowedAttrs
     * @param  list<string>  $removed
     */
    private function sanitizeAttributes(\DOMElement $element, array $allowedAttrs, array &$removed): void
    {
        $tag = strtolower($element->nodeName);
        $perTag = array_map('strtolower', (array) ($allowedAttrs[$tag] ?? []));
        $global = array_map('strtolower', (array) ($allowedAttrs['*'] ?? []));
        $allowed = array_unique(array_merge($perTag, $global));

        foreach (iterator_to_array($element->attributes) as $attribute) {
            $name = strtolower($attribute->nodeName);

            // An event handler or a data- attribute is dropped before the
            // allow-list is consulted, so adding a tag cannot re-open them.
            if (str_starts_with($name, 'on') || str_starts_with($name, 'data-')) {
                $element->removeAttribute($attribute->nodeName);
                $removed[] = $tag.'@'.$name;

                continue;
            }

            if (in_array($name, ['srcdoc', 'formaction', 'xlink:href', 'background', 'action', 'method'], true)) {
                $element->removeAttribute($attribute->nodeName);
                $removed[] = $tag.'@'.$name;

                continue;
            }

            if (! in_array($name, $allowed, true)) {
                $element->removeAttribute($attribute->nodeName);
                $removed[] = $tag.'@'.$name;

                continue;
            }

            if (in_array($name, self::URL_ATTRS, true) && ! $this->isSafeUrl($attribute->nodeValue)) {
                $element->removeAttribute($attribute->nodeName);
                $removed[] = $tag.'@'.$name.':scheme';
            }

            if ($name === 'style' && $this->isUnsafeStyle($attribute->nodeValue)) {
                $element->removeAttribute($attribute->nodeName);
                $removed[] = $tag.'@style:expression';
            }
        }
    }

    private function isSafeUrl(?string $url): bool
    {
        $url = trim((string) $url);

        if ($url === '' || str_starts_with($url, '#')) {
            return true;
        }

        // A relative or protocol-relative path can still be an redirect surface.
        if (! preg_match('/^([a-z][a-z0-9+.\-]*):/i', $url, $matches)) {
            return ! str_starts_with($url, '//');
        }

        return in_array(strtolower($matches[1]), self::ALLOWED_SCHEMES, true);
    }

    private function isUnsafeStyle(?string $style): bool
    {
        $style = strtolower((string) $style);

        // expression() is the IE one, but url(javascript:) is the live risk and
        // @import fetches a remote stylesheet into a mail client that allows it.
        return str_contains($style, 'expression(')
            || str_contains($style, 'javascript:')
            || str_contains($style, '@import')
            || str_contains($style, 'behavior:')
            || preg_match('/url\s*\(\s*["\']?\s*(javascript|data):/i', $style) === 1;
    }

    private function serialize(\DOMDocument $document): string
    {
        $previous = libxml_use_internal_errors(true);
        $html = $document->saveHTML();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return trim((string) $html);
    }
}
