<?php
declare(strict_types=1);

namespace App\Application;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMNodeList;
use DOMXPath;
use InvalidArgumentException;

/** Reads the legacy Safari LastSession.plist structure, in XML plist encoding. */
final class SafariSessionPreview
{
    /** @return array{items:list<array{url:string,title:?string}>,duplicates:int,ignored:int} */
    public static function parse(string $input): array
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
        $xpath = new DOMXPath($document);
        $windows = self::elements($xpath, '/plist/dict/key[.="SessionWindows"]/following-sibling::*[1][self::array]');
        $windowArray = $windows->item(0);
        if ($windows->length !== 1 || $windowArray === null) {
            throw new InvalidArgumentException('Expected a legacy Safari SessionWindows array.');
        }
        $items = [];
        $ignored = $duplicates = $count = 0;
        foreach (self::elements($xpath, './*', $windowArray) as $window) {
            $tabs = self::elements($xpath, './key[.="TabStates"]/following-sibling::*[1][self::array]', $window);
            $tabArray = $tabs->item(0);
            if ($window->nodeName !== 'dict' || $tabs->length !== 1 || $tabArray === null) {
                throw new InvalidArgumentException('Invalid Safari window.');
            }
            $privateWindow = self::isPrivate($xpath, $window);
            foreach (self::elements($xpath, './*', $tabArray) as $tab) {
                if (++$count > 10000) {
                    throw new InvalidArgumentException('Session exceeds 10000 open tabs.');
                }
                $url = !$privateWindow && $tab instanceof DOMElement && $tab->tagName === 'dict' && !self::isPrivate($xpath, $tab)
                    ? self::text($xpath, $tab, 'TabURL') : null;
                $title = $url === null ? null : self::text($xpath, $tab, 'TabTitle');
                SessionPreviewItems::add($items, $ignored, $duplicates, $url, $title);
            }
        }
        return ['items' => array_values($items), 'duplicates' => $duplicates, 'ignored' => $ignored];
    }

    /** @return DOMNodeList<DOMNode> */
    private static function elements(DOMXPath $xpath, string $query, ?DOMNode $node = null): DOMNodeList
    {
        $matches = $xpath->query($query, $node);
        if ($matches === false) {
            throw new InvalidArgumentException('Invalid Safari XML plist structure.');
        }
        return $matches;
    }

    private static function isPrivate(DOMXPath $xpath, DOMNode $node): bool
    {
        return $xpath->evaluate('boolean(./key[.="IsPrivate" or .="PrivateBrowsing" or .="IsPrivateBrowsing"][not(following-sibling::*[1][self::false])])', $node) !== false;
    }

    private static function text(DOMXPath $xpath, DOMNode $node, string $key): ?string
    {
        $matches = self::elements($xpath, './key[.=' . DOMXPath::quote($key) . ']/following-sibling::*[1]', $node);
        $value = $matches->item(0);
        return $matches->length === 1 && $value?->nodeName === 'string' ? $value->textContent : null;
    }
}
