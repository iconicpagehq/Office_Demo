<?php

namespace App\Services;

use App\Models\MarketingCampaignRecipient;
use Illuminate\Support\Str;

/**
 * Adds tracking only to HTML that has already been sanitised and merged.
 *
 * The recipient keeps the original destinations. A public redirect therefore
 * forwards to a frozen URL from the database, never to a URL in the request.
 */
final class MarketingTracking
{
    public function decorate(MarketingCampaignRecipient $recipient, string $html): string
    {
        $recipient->forceFill(['tracking_links' => []]);

        $campaign = $recipient->campaign;
        $trackOpens = (bool) $campaign?->openTrackingEnabled();
        $trackClicks = (bool) $campaign?->clickTrackingEnabled();

        if (! $trackOpens && ! $trackClicks) {
            return $html;
        }

        $token = (string) ($recipient->click_token ?: Str::random(48));
        $recipient->forceFill(['click_token' => $token]);

        $document = $this->load($html);

        if ($document === null) {
            return $html;
        }

        $links = [];

        if ($trackClicks) {
            foreach ($document->getElementsByTagName('a') as $anchor) {
                /** @var \DOMElement $anchor */
                $url = $this->safeWebUrl($anchor->getAttribute('href'));

                if ($url === null) {
                    continue;
                }

                $index = count($links);
                $links[] = $url;
                $anchor->setAttribute('href', route('marketing.tracking.click', [
                    'token' => $token,
                    'linkIndex' => $index,
                ]));
            }
        }

        if ($trackOpens) {
            $pixel = $document->createElement('img');
            $pixel->setAttribute('src', route('marketing.tracking.open', ['token' => $token]));
            $pixel->setAttribute('width', '1');
            $pixel->setAttribute('height', '1');
            $pixel->setAttribute('alt', '');
            $pixel->setAttribute('style', 'border:0;width:1px;height:1px;display:block;');

            $body = $document->getElementsByTagName('body')->item(0);
            ($body ?? $document)->appendChild($pixel);
        }

        $recipient->forceFill(['tracking_links' => $links]);

        return $this->serialize($document);
    }

    public function safeWebUrl(?string $url): ?string
    {
        $url = trim((string) $url);

        if ($url === '' || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return null;
        }

        if (str_contains($url, '\\')) {
            return null;
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        if (! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        if (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) {
            return null;
        }

        return $url;
    }

    private function load(string $html): ?\DOMDocument
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument('1.0', 'UTF-8');
        $loaded = $document->loadHTML('<?xml encoding="UTF-8"?>'.$html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return null;
        }

        foreach (iterator_to_array($document->childNodes) as $node) {
            if ($node instanceof \DOMProcessingInstruction || $node instanceof \DOMComment) {
                $document->removeChild($node);
            }
        }

        return $document;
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
