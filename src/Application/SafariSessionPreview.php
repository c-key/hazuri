<?php
declare(strict_types=1);

namespace App\Application;

use DOMDocument;
use DOMElement;
use DOMXPath;
use InvalidArgumentException;

/** Reads the legacy Safari LastSession.plist structure, in XML plist encoding. */
final class SafariSessionPreview
{
    /** @return array{items:list<array{url:string,title:?string}>,duplicates:int,ignored:int} */
    public static function parse(string $input): array
    {
        $xpath = new DOMXPath(self::loadDocument($input));
        $windows = self::singleElement($xpath, '/plist/dict/key[.="SessionWindows"]/following-sibling::*[1][self::array]');
        if ($windows === null) {
            throw new InvalidArgumentException('Expected a legacy Safari SessionWindows array.');
        }
        $items = [];
        $ignored = $duplicates = $count = 0;
        foreach (self::children($xpath, $windows) as $window) {
            $tabs = self::tabArray($xpath, $window);
            $privateWindow = self::isPrivate($xpath, $window);
            foreach (self::children($xpath, $tabs) as $tab) {
                if (++$count > 10000) {
                    throw new InvalidArgumentException('Session exceeds 10000 open tabs.');
                }
                $url = $privateWindow ? null : self::publicTabUrl($xpath, $tab);
                $title = $url === null ? null : self::text($xpath, $tab, 'TabTitle');
                SessionPreviewItems::add($items, $ignored, $duplicates, $url, $title);
            }
        }
        return ['items' => array_values($items), 'duplicates' => $duplicates, 'ignored' => $ignored];
    }

    private static function loadDocument(string $input): DOMDocument
    {
        if (strlen($input) > FirefoxSessionPreview::MAX_BYTES || str_contains($input, "\0")) {
            throw new InvalidArgumentException('Expected an XML plist of at most 8 MiB. Convert a binary plist locally first.');
        }
        // Apple plists may declare the standard external DTD. Do not load it, or accept internal subsets.
        if (preg_match('/<!DOCTYPE(?!\s+plist\s+PUBLIC\s+"-\/\/Apple(?: Computer)?\/\/DTD PLIST 1\.0\/\/EN"\s+"http:\/\/www\.apple\.com\/DTDs\/PropertyList-1\.0\.dtd"\s*>)/i', $input)) {
            throw new InvalidArgumentException('Unexpected plist document type.');
        }
        $document = new DOMDocument();
        $document->resolveExternals = false;
        $document->substituteEntities = false;
        $flags = LIBXML_NONET;
        // NO_XXE depends on the linked libxml version, not just the PHP version.
        if (defined('LIBXML_NO_XXE')) {
            $flags |= (int) constant('LIBXML_NO_XXE');
        }
        if ($input === '' || !@$document->loadXML($input, $flags)
            || ($document->doctype->internalSubset ?? '') !== '') {
            throw new InvalidArgumentException('Invalid Safari XML plist.');
        }
        return $document;
    }

    private static function tabArray(DOMXPath $xpath, DOMElement $window): DOMElement
    {
        $tabs = self::singleElement($xpath, './key[.="TabStates"]/following-sibling::*[1][self::array]', $window);
        if ($window->tagName !== 'dict' || $tabs === null) {
            throw new InvalidArgumentException('Invalid Safari window.');
        }
        return $tabs;
    }

    /** @return iterable<DOMElement> */
    private static function children(DOMXPath $xpath, DOMElement $parent): iterable
    {
        $matches = $xpath->query('./*', $parent);
        if ($matches === false) {
            throw new InvalidArgumentException('Invalid Safari XML plist structure.');
        }
        foreach ($matches as $match) {
            if ($match instanceof DOMElement) {
                yield $match;
            }
        }
    }

    private static function singleElement(DOMXPath $xpath, string $query, ?DOMElement $parent = null): ?DOMElement
    {
        $matches = $xpath->query($query, $parent);
        if ($matches === false) {
            throw new InvalidArgumentException('Invalid Safari XML plist structure.');
        }
        $match = $matches->item(0);
        return $matches->length === 1 && $match instanceof DOMElement ? $match : null;
    }

    private static function publicTabUrl(DOMXPath $xpath, DOMElement $tab): ?string
    {
        return $tab->tagName === 'dict' && !self::isPrivate($xpath, $tab) ? self::text($xpath, $tab, 'TabURL') : null;
    }

    private static function isPrivate(DOMXPath $xpath, DOMElement $node): bool
    {
        return $xpath->evaluate('boolean(./key[.="IsPrivate" or .="PrivateBrowsing" or .="IsPrivateBrowsing"][not(following-sibling::*[1][self::false])])', $node) !== false;
    }

    private static function text(DOMXPath $xpath, DOMElement $node, string $key): ?string
    {
        $value = self::singleElement($xpath, './key[.=' . DOMXPath::quote($key) . ']/following-sibling::*[1]', $node);
        return $value?->tagName === 'string' ? $value->textContent : null;
    }
}
