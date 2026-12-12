<?php

declare(strict_types=1);

namespace SfDupeScan\Config;

use NoDiscard;
use RuntimeException;

/**
 * Lightweight zero-dependency YAML subset parser for flat/nested config profiles
 * (maps, lists of maps, strings, numbers, booleans, null) when ext-yaml is unavailable.
 */
final readonly class SimpleYamlParser
{
    /**
     * @return array<string, mixed>
     */
    #[NoDiscard]
    public static function parse(string $yaml): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $yaml);
        if ($lines === false) {
            return [];
        }

        $cleanLines = [];
        foreach ($lines as $rawLine) {
            $trimmed = trim($rawLine);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || $trimmed === '---') {
                continue;
            }
            $indent = strlen($rawLine) - strlen(ltrim($rawLine, ' '));
            $cleanLines[] = ['indent' => $indent, 'text' => ltrim($rawLine, ' ')];
        }

        $index = 0;
        $result = self::parseBlock($cleanLines, $index, 0);

        /** @var array<string, mixed> $result */
        return $result;
    }

    /**
     * @param list<array{indent: int, text: string}> $lines
     * @return array<int|string, mixed>
     */
    private static function parseBlock(array $lines, int &$index, int $minIndent): array
    {
        $result = [];
        $count = count($lines);

        while ($index < $count) {
            $line = $lines[$index];
            if ($line['indent'] < $minIndent) {
                break;
            }

            $text = $line['text'];
            $indent = $line['indent'];

            // List item: "- ..."
            if (str_starts_with($text, '- ')) {
                $afterDash = trim(substr($text, 2));
                $index++;

                if ($afterDash === '') {
                    $result[] = self::parseBlock($lines, $index, $indent + 2);
                    continue;
                }

                // Inline key: value inside a list of maps (e.g., "- field: Custom_External_ID__c")
                if (self::hasKeyValue($afterDash)) {
                    [$k, $v] = self::splitKeyValue($afterDash);
                    $item = [$k => self::parseScalar($v)];
                    if ($index < $count && $lines[$index]['indent'] > $indent) {
                        $nested = self::parseBlock($lines, $index, $lines[$index]['indent']);
                        $item = array_merge($item, $nested);
                    }
                    $result[] = $item;
                } else {
                    $result[] = self::parseScalar($afterDash);
                }
                continue;
            }

            if (!self::hasKeyValue($text)) {
                $index++;
                continue;
            }

            [$key, $valStr] = self::splitKeyValue($text);
            $index++;

            if ($valStr === '' || $valStr === '[]' || $valStr === '{}') {
                if ($valStr === '[]' || $valStr === '{}') {
                    $result[$key] = [];
                } elseif ($index < $count && $lines[$index]['indent'] > $indent) {
                    $result[$key] = self::parseBlock($lines, $index, $lines[$index]['indent']);
                } else {
                    $result[$key] = null;
                }
            } else {
                $result[$key] = self::parseScalar($valStr);
            }
        }

        return $result;
    }

    private static function hasKeyValue(string $text): bool
    {
        return preg_match('/^[A-Za-z0-9_.\-]+\s*:/', $text) === 1;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function splitKeyValue(string $text): array
    {
        $pos = strpos($text, ':');
        if ($pos === false) {
            return [$text, ''];
        }

        $key = trim(substr($text, 0, $pos));
        $val = trim(substr($text, $pos + 1));

        // Strip trailing inline comments outside quotes
        if ($val !== '' && !str_starts_with($val, '"') && !str_starts_with($val, "'")) {
            $commentPos = strpos($val, ' #');
            if ($commentPos !== false) {
                $val = trim(substr($val, 0, $commentPos));
            }
        }

        return [$key, $val];
    }

    private static function parseScalar(string $raw): string|int|float|bool|null
    {
        if (
            (str_starts_with($raw, '"') && str_ends_with($raw, '"') && strlen($raw) >= 2)
            || (str_starts_with($raw, "'") && str_ends_with($raw, "'") && strlen($raw) >= 2)
        ) {
            return substr($raw, 1, -1);
        }

        $lower = strtolower($raw);
        if ($lower === 'true') {
            return true;
        }
        if ($lower === 'false') {
            return false;
        }
        if ($lower === 'null' || $lower === '~') {
            return null;
        }
        if (preg_match('/^-?\d+$/', $raw) === 1) {
            return (int) $raw;
        }
        if (preg_match('/^-?\d+\.\d+$/', $raw) === 1) {
            return (float) $raw;
        }

        return $raw;
    }
}
