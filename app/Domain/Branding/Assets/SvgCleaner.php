<?php

declare(strict_types=1);

namespace App\Domain\Branding\Assets;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * Doc 16 SEC-06 (B7-S11 K05): a drawing that comes from outside is code. What comes out of here
 * can only draw: known elements, known attributes, and references to a part of the same file.
 * It is a list of what may stay, not of what must go, so a new trick is not on it.
 */
final class SvgCleaner
{
    private const ELEMENTS = [
        'svg', 'g', 'defs', 'title', 'desc', 'symbol', 'use', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'lineargradient', 'radialgradient', 'stop', 'clippath', 'mask', 'pattern', 'text', 'tspan',
        'filter', 'fegaussianblur', 'feoffset', 'feblend', 'fecolormatrix', 'femerge', 'femergenode', 'feflood', 'fecomposite',
    ];

    private const ATTRIBUTES = [
        'id', 'class', 'viewbox', 'width', 'height', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'fx', 'fy', 'd', 'points', 'transform',
        'fill', 'fill-rule', 'fill-opacity', 'clip-rule', 'clip-path', 'mask', 'filter', 'opacity', 'color', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin',
        'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'stop-color', 'stop-opacity', 'offset', 'gradientunits', 'gradienttransform',
        'spreadmethod', 'clippathunits', 'maskunits', 'maskcontentunits', 'patternunits', 'patterncontentunits', 'patterntransform', 'preserveaspectratio',
        'font-family', 'font-size', 'font-weight', 'font-style', 'letter-spacing', 'text-anchor', 'dominant-baseline', 'dx', 'dy', 'style', 'version', 'href',
        'in', 'in2', 'result', 'mode', 'values', 'type', 'stddeviation', 'filterunits', 'flood-color', 'flood-opacity', 'operator', 'k1', 'k2', 'k3', 'k4',
        'color-interpolation-filters', 'enable-background', 'role', 'aria-label', 'aria-hidden', 'vector-effect', 'shape-rendering', 'display', 'visibility', 'overflow',
    ];

    /**
     * @return array{svg: string, stripped: list<string>, width: ?int, height: ?int}|null null when it is no drawing at all
     */
    public function clean(string $source): ?array
    {
        if (trim($source) === '') {
            return null;
        }
        $stripped = [];
        // A document type can define entities, and an entity can read a file or grow without end.
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $source) === 1) {
            if (preg_match('/<!ENTITY/i', $source) === 1) {
                $stripped['<!ENTITY>'] = true;
            }
            $source = (string) preg_replace('/<!DOCTYPE[^>\[]*(\[.*?\])?\s*>/is', '', $source);
        }
        $document = new DOMDocument;
        $before = libxml_use_internal_errors(true);
        $read = $document->loadXML($source, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        $root = $document->documentElement;
        if (! $read || $root === null || strtolower($root->localName ?? '') !== 'svg') {
            return null;
        }

        $this->walk($root, $stripped);
        foreach (iterator_to_array((new DOMXPath($document))->query('//comment()|//processing-instruction()') ?: []) as $node) {
            if ($node instanceof DOMNode) {
                $node->parentNode?->removeChild($node);
            }
        }
        [$width, $height] = $this->size($root);
        $svg = $document->saveXML($root);

        return $svg === false ? null : ['svg' => $svg, 'stripped' => array_map(strval(...), array_keys($stripped)), 'width' => $width, 'height' => $height];
    }

    /** @param array<string, true> $stripped */
    private function walk(DOMElement $element, array &$stripped): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            $name = strtolower($attribute->localName ?? $attribute->nodeName);
            $value = $attribute->nodeValue ?? '';
            $why = match (true) {
                str_starts_with($name, 'on') => $name,
                $name === 'href' && ! str_starts_with(trim($value), '#') => 'href',
                ! in_array($name, self::ATTRIBUTES, true) => '',
                self::reachesOut($value) => $name === 'style' ? 'style' : 'url()',
                default => null,
            };
            if ($why !== null) {
                if ($why !== '') {
                    $stripped[$why] = true;
                }
                $element->removeAttributeNode($attribute);
            }
        }
        // A link leads somewhere, and what it wraps is still a part of the drawing.
        while (($link = $this->link($element)) !== null) {
            $stripped['<a>'] = true;
            while ($link->firstChild !== null) {
                $element->insertBefore($link->firstChild, $link);
            }
            $element->removeChild($link);
        }
        foreach (iterator_to_array($element->childNodes) as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            $name = strtolower($child->localName ?? '');
            if (in_array($name, self::ELEMENTS, true)) {
                $this->walk($child, $stripped);

                continue;
            }
            // Editors leave their own notes in a drawing (metadata, namedview): gone without a word about them.
            if (in_array($name, ['script', 'foreignobject', 'style', 'image', 'animate', 'set', 'animatetransform', 'animatemotion', 'iframe', 'video', 'audio', 'handler', 'feimage'], true)) {
                $stripped['<'.$child->localName.'>'] = true;
            }
            $element->removeChild($child);
        }
    }

    private function link(DOMElement $element): ?DOMElement
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->localName ?? '') === 'a') {
                return $child;
            }
        }

        return null;
    }

    private static function reachesOut(string $value): bool
    {
        $plain = strtolower((string) preg_replace('/\\\\|\/\*.*?\*\/|\s+/s', '', $value));

        return str_contains($plain, 'javascript:') || str_contains($plain, 'expression(') || str_contains($plain, '@import') || str_contains($plain, 'data:')
            || preg_match('/url\((?!["\']?#)/', $plain) === 1;
    }

    /** @return array{0: ?int, 1: ?int} */
    private function size(DOMElement $root): array
    {
        $box = '';
        foreach ($root->attributes as $attribute) {
            /** @var DOMNode $attribute */
            if (strtolower($attribute->nodeName) === 'viewbox') {
                $box = (string) $attribute->nodeValue;
            }
        }
        $numbers = preg_split('/[\s,]+/', trim($box)) ?: [];
        if (count($numbers) === 4 && (float) $numbers[2] > 0 && (float) $numbers[3] > 0) {
            return [(int) round((float) $numbers[2]), (int) round((float) $numbers[3])];
        }
        $number = static fn (string $name): ?int => preg_match('/^\s*(\d+(?:\.\d+)?)(px)?\s*$/', $root->getAttribute($name), $m) === 1 ? (int) round((float) $m[1]) : null;

        return [$number('width'), $number('height')];
    }
}
