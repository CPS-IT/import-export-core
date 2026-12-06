<?php

declare(strict_types=1);

/*
 * This file is part of the package cpsit/import-export-core.
 *
 * It is free software; you can redistribute it and/or modify it under the terms
 * of the GNU General Public License, either version 2 of the License, or (at
 * your option) any later version.
 *
 * For the full license information, please read the LICENSE file that was
 * distributed with this source code.
 */

namespace CPSIT\ImportExportCore\File;

/**
 * Converts an XML element into an array.
 *
 * - Attributes are collected in `@attributes` (local name => value).
 * - Child elements are fields, named by their local name. Repeated elements
 *   become a list, and elements named in `$lists` always do, on every level
 *   of the record, not only as direct children of the record element. An
 *   element with only text becomes a string, untrimmed; an empty element ''.
 * - Every name in `$lists` that is not a field of the record element is
 *   added to the record as empty list, also if the elements of this name
 *   occur only deeper in the record.
 * - Text of an element that also has attributes or child elements is kept
 *   in `@value`, trimmed, if it is not only whitespace.
 *
 * Namespace prefixes are not part of the names. Attributes with the same
 * local name in different namespaces (e.g. `xml:lang` and `lang`) collide:
 * the last one in the document order wins.
 *
 * @internal
 */
final class XmlElementConverter
{
    public const string KEY_ATTRIBUTES = '@attributes';
    public const string KEY_VALUE = '@value';

    /**
     * @param list<string> $lists names of elements that are always lists
     * @return array<string, mixed>
     */
    public function toRecord(\DOMElement $element, array $lists = []): array
    {
        $lists = array_fill_keys($lists, true);
        $value = $this->convert($element, $lists);
        $record = \is_array($value) ? $value : ($value === '' ? [] : [self::KEY_VALUE => $value]);
        foreach (array_keys($lists) as $name) {
            $record[$name] ??= [];
        }

        return $record;
    }

    /**
     * @param array<string, true> $lists
     * @return array<string, mixed>|string
     */
    private function convert(\DOMElement $element, array $lists): array|string
    {
        $result = [];
        $attributes = [];
        foreach ($element->attributes as $attribute) {
            /** @var \DOMAttr $attribute */
            $attributes[$attribute->localName ?? $attribute->name] = $attribute->value;
        }
        if ($attributes !== []) {
            $result[self::KEY_ATTRIBUTES] = $attributes;
        }

        $text = '';
        $hasChildElements = false;
        $repeated = [];
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $hasChildElements = true;
                $name = (string)($child->localName ?? $child->nodeName);
                $value = $this->convert($child, $lists);
                if (isset($lists[$name])) {
                    $result[$name] ??= [];
                    $result[$name][] = $value;
                } elseif (!\array_key_exists($name, $result)) {
                    $result[$name] = $value;
                } elseif (isset($repeated[$name]) && \is_array($result[$name])) {
                    $result[$name][] = $value;
                } else {
                    $result[$name] = [$result[$name], $value];
                    $repeated[$name] = true;
                }
            } elseif ($child instanceof \DOMText) {
                // includes CDATA sections
                $text .= $child->data;
            }
        }

        if (!$hasChildElements && $attributes === []) {
            return $text;
        }
        if (trim($text) !== '') {
            $result[self::KEY_VALUE] = trim($text);
        }

        return $result;
    }
}
