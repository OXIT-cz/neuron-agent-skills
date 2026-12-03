<?php

declare(strict_types=1);

namespace NeuronAI\AgentSkills;

use stdClass;

/**
 * Strict parser for the YAML subset that skill frontmatter needs.
 *
 * Supported: block and flow mappings and sequences, plain, single-quoted,
 * double-quoted, literal and folded scalars, comments, anchors, aliases and
 * the !!str tag. Plain scalars resolve with the YAML 1.2 core schema, except
 * that integers with leading zeros stay strings, as with symfony/yaml. Mappings
 * become stdClass objects and sequences become lists. Anything else, such as
 * explicit keys, complex keys, other tags or directives, is a parse error.
 *
 * @internal
 */
final class YamlParser
{
    private const MAX_DEPTH = 64;
    private const FLOW_INDICATORS = ',[]{}';

    private string $yaml = '';
    private int $pos = 0;
    private int $length = 0;
    private int $depth = 0;
    /** @var array<string, mixed> */
    private array $anchors = [];

    /** @throws YamlParseException */
    public function parse(string $yaml): mixed
    {
        if (!mb_check_encoding($yaml, 'UTF-8')) {
            throw new YamlParseException('The document is not valid UTF-8.');
        }

        $this->yaml = str_replace(["\r\n", "\r"], "\n", $yaml);
        $this->pos = 0;
        $this->length = strlen($this->yaml);
        $this->depth = 0;
        $this->anchors = [];

        $value = $this->parseBlockNode(-1, false);
        $this->skipEmptyLines();
        if ($this->pos < $this->length) {
            $this->fail('Unexpected content');
        }

        return $value;
    }

    /** Parses the node on the following lines, indented deeper than its owner. Starts and ends at a line start. */
    private function parseBlockNode(int $ownerIndent, bool $sequenceAtOwner): mixed
    {
        $this->skipEmptyLines();
        if ($this->pos >= $this->length) {
            return null;
        }

        $lineStart = $this->pos;
        $indent = $this->indentation();
        $this->pos += $indent;
        if ($indent > $ownerIndent) {
            if ($this->atSequenceEntry()) {
                return $this->parseBlockSequence($indent);
            }
            if ($this->isMappingKey()) {
                return $this->parseBlockMapping($indent);
            }

            return $this->parseValue($ownerIndent, false);
        }
        if ($sequenceAtOwner && $indent === $ownerIndent && $this->atSequenceEntry()) {
            return $this->parseBlockSequence($indent);
        }
        $this->pos = $lineStart;

        return null;
    }

    private function parseBlockMapping(int $indent): stdClass
    {
        $this->enter();
        $mapping = new stdClass();
        while (true) {
            $key = $this->parseBlockKey();
            $this->assertNewKey($mapping, $key);
            $mapping->{$key} = $this->parseValue($indent, true);

            $this->skipEmptyLines();
            if ($this->pos >= $this->length) {
                break;
            }
            $lineStart = $this->pos;
            $lineIndent = $this->indentation();
            if ($lineIndent < $indent) {
                break;
            }
            $this->pos += $lineIndent;
            if ($lineIndent > $indent) {
                $this->fail('Unexpected indentation');
            }
            if (!$this->isMappingKey()) {
                if ($this->atSequenceEntry()) {
                    $this->pos = $lineStart;
                    break;
                }
                $this->fail('Expected a mapping key');
            }
        }
        $this->depth--;

        return $mapping;
    }

    /** @return list<mixed> */
    private function parseBlockSequence(int $indent): array
    {
        $this->enter();
        $sequence = [];
        while (true) {
            $this->pos++;
            $this->skipSpaces();
            if (!$this->atLineEnd()) {
                $column = $this->column();
                if ($this->atSequenceEntry()) {
                    $sequence[] = $this->parseBlockSequence($column);
                } elseif ($this->isMappingKey()) {
                    $sequence[] = $this->parseBlockMapping($column);
                } else {
                    $sequence[] = $this->parseValue($indent, false);
                }
            } else {
                $sequence[] = $this->parseValue($indent, false);
            }

            $this->skipEmptyLines();
            if ($this->pos >= $this->length) {
                break;
            }
            $lineStart = $this->pos;
            $lineIndent = $this->indentation();
            if ($lineIndent < $indent) {
                break;
            }
            $this->pos += $lineIndent;
            if ($lineIndent > $indent) {
                $this->fail('Unexpected indentation');
            }
            if (!$this->atSequenceEntry()) {
                $this->pos = $lineStart;
                break;
            }
        }
        $this->depth--;

        return $sequence;
    }

    /** Parses the value after a ':' or '-' indicator, or at the start of a node, and ends at a line start. */
    private function parseValue(int $ownerIndent, bool $sequenceAtOwner): mixed
    {
        $this->skipSpaces();
        [$anchor, $tag] = $this->parseProperties(false);

        if ($this->atLineEnd()) {
            $this->finishLine();
            $value = $this->parseBlockNode($ownerIndent, $sequenceAtOwner);
        } else {
            $value = $this->parseInlineNode($ownerIndent, $tag !== null);
        }

        return $this->applyProperties($value, $anchor, $tag);
    }

    private function parseInlineNode(int $ownerIndent, bool $raw): mixed
    {
        $char = $this->char();
        if ($char === '|' || $char === '>') {
            return $this->parseBlockScalar($ownerIndent);
        }
        if ($char === '*' || $char === '[' || $char === '{' || $char === '"' || $char === "'") {
            $value = match ($char) {
                '*' => $this->parseAlias(),
                '[' => $this->parseFlowSequence(),
                '{' => $this->parseFlowMapping(),
                default => $this->parseQuoted(),
            };
            $this->finishLine();

            return $value;
        }

        $text = $this->parseBlockPlain($ownerIndent);

        return $raw ? $text : $this->resolve($text);
    }

    private function parseBlockKey(): string
    {
        $char = $this->char();
        if ($char === '"' || $char === "'") {
            $key = $this->parseQuoted();
            $this->skipSpaces();
        } else {
            $start = $this->pos;
            while (!$this->atMappingIndicator()) {
                $this->pos++;
            }
            $key = rtrim(substr($this->yaml, $start, $this->pos - $start), " \t");
        }
        $this->pos++;

        return $key;
    }

    /** Whether the current line, from the current position, starts with an implicit mapping key. Does not move. */
    private function isMappingKey(): bool
    {
        $char = $this->char();
        if (($char === '?' || $char === ':') && $this->isSeparator($this->char(1))) {
            $this->fail('Explicit mapping keys are not supported');
        }
        if ($char === '' || str_contains('[{*&!|>%@`#,]}', $char)) {
            return false;
        }

        $start = $this->pos;
        try {
            if ($char === '"' || $char === "'") {
                $end = $this->quotedEndOnLine();
                if ($end === null) {
                    return false;
                }
                $this->pos = $end;
                $this->skipSpaces();

                return $this->atMappingIndicator();
            }
            while ($this->pos < $this->length && $this->char() !== "\n") {
                if ($this->atMappingIndicator()) {
                    return true;
                }
                if ($this->atComment()) {
                    return false;
                }
                $this->pos++;
            }

            return false;
        } finally {
            $this->pos = $start;
        }
    }

    /** Position after the closing quote of a quoted scalar that ends on the current line, or null. */
    private function quotedEndOnLine(): ?int
    {
        $quote = $this->char();
        $position = $this->pos + 1;
        while ($position < $this->length && $this->yaml[$position] !== "\n") {
            $char = $this->yaml[$position];
            if ($quote === '"' && $char === '\\') {
                if (($this->yaml[$position + 1] ?? "\n") === "\n") {
                    return null;
                }
                $position += 2;
                continue;
            }
            if ($char === $quote) {
                if ($quote === "'" && ($this->yaml[$position + 1] ?? '') === "'") {
                    $position += 2;
                    continue;
                }

                return $position + 1;
            }
            $position++;
        }

        return null;
    }

    private function parseBlockScalar(int $ownerIndent): string
    {
        $folded = $this->char() === '>';
        $this->pos++;
        $chomping = null;
        $indicator = null;
        for ($i = 0; $i < 2; $i++) {
            $char = $this->char();
            if ($chomping === null && ($char === '-' || $char === '+')) {
                $chomping = $char;
            } elseif ($indicator === null && $char !== '' && str_contains('123456789', $char)) {
                $indicator = (int) $char;
            } else {
                break;
            }
            $this->pos++;
        }
        if (!$this->isSeparator($this->char())) {
            $this->fail('Invalid block scalar header');
        }
        $this->finishLine();

        $contentIndent = $indicator === null ? null : max($ownerIndent, 0) + $indicator;
        $lines = [];
        while ($this->pos < $this->length) {
            $end = strpos($this->yaml, "\n", $this->pos);
            $end = $end === false ? $this->length : $end;
            $line = substr($this->yaml, $this->pos, $end - $this->pos);
            $spaces = strspn($line, ' ');
            if ($spaces === strlen($line)) {
                $lines[] = $contentIndent !== null && $spaces > $contentIndent ? substr($line, $contentIndent) : '';
            } else {
                if ($contentIndent === null) {
                    if ($spaces <= $ownerIndent) {
                        break;
                    }
                    $contentIndent = $spaces;
                }
                if ($spaces < $contentIndent) {
                    break;
                }
                $lines[] = substr($line, $contentIndent);
            }
            $this->pos = min($end + 1, $this->length);
        }

        $last = count($lines) - 1;
        while ($last >= 0 && $lines[$last] === '') {
            $last--;
        }
        $trailing = count($lines) - $last - 1;
        if ($last < 0) {
            return $chomping === '+' ? str_repeat("\n", $trailing) : '';
        }
        $content = array_slice($lines, 0, $last + 1);
        $text = $folded ? $this->fold($content) : implode("\n", $content);

        return match ($chomping) {
            '-' => $text,
            '+' => $text."\n".str_repeat("\n", $trailing),
            default => $text."\n",
        };
    }

    /** @param non-empty-list<string> $lines */
    private function fold(array $lines): string
    {
        $text = $lines[0];
        $count = count($lines);
        for ($i = 1; $i < $count; $i++) {
            $previous = $lines[$i - 1];
            $line = $lines[$i];
            $separator = "\n";
            if ($previous !== '' && !$this->isMoreIndented($previous)) {
                $next = $i;
                while ($lines[$next] === '') {
                    $next++;
                }
                if (!$this->isMoreIndented($lines[$next])) {
                    $separator = $line === '' ? '' : ' ';
                }
            }
            $text .= $separator.$line;
        }

        return $text;
    }

    private function isMoreIndented(string $line): bool
    {
        return $line !== '' && ($line[0] === ' ' || $line[0] === "\t");
    }

    private function parseBlockPlain(int $ownerIndent): string
    {
        $this->assertPlainStart(false);
        [$text, $commented] = $this->readPlainLine();

        while (!$commented && $this->pos < $this->length) {
            $position = $this->pos + 1;
            $breaks = 0;
            while (true) {
                $spaces = strspn($this->yaml, ' ', $position);
                $content = $position + $spaces + strspn($this->yaml, " \t", $position + $spaces);
                if ($content < $this->length && $this->yaml[$content] === "\n") {
                    $breaks++;
                    $position = $content + 1;
                    continue;
                }
                break;
            }
            if ($content >= $this->length || $spaces <= $ownerIndent || $this->yaml[$content] === '#') {
                break;
            }
            $this->pos = $content;
            [$segment, $commented] = $this->readPlainLine();
            $text .= ($breaks > 0 ? str_repeat("\n", $breaks) : ' ').$segment;
        }
        $this->finishLine();

        return $text;
    }

    /** @return array{string, bool} The trimmed text up to the line end or a comment, and whether a comment ended it. */
    private function readPlainLine(): array
    {
        $start = $this->pos;
        $commented = false;
        while ($this->pos < $this->length && $this->char() !== "\n") {
            if ($this->atMappingIndicator()) {
                $this->fail('A colon cannot be used in an unquoted mapping value');
            }
            if ($this->atComment()) {
                $commented = true;
                break;
            }
            $this->pos++;
        }

        return [rtrim(substr($this->yaml, $start, $this->pos - $start), " \t"), $commented];
    }

    private function parseQuoted(): string
    {
        $quote = $this->char();
        $this->pos++;
        $text = '';
        $whitespace = '';
        while (true) {
            if ($this->pos >= $this->length) {
                $this->fail('Unterminated quoted scalar');
            }
            $char = $this->yaml[$this->pos];
            if ($char === $quote) {
                if ($quote === "'" && $this->char(1) === "'") {
                    $text .= $whitespace."'";
                    $whitespace = '';
                    $this->pos += 2;
                    continue;
                }
                $this->pos++;

                return $text.$whitespace;
            }
            if ($quote === '"' && $char === '\\') {
                if ($this->char(1) === "\n") {
                    $this->pos += 2;
                    $this->skipSpaces();
                    $text .= $whitespace;
                    $whitespace = '';
                    continue;
                }
                $text .= $whitespace.$this->parseEscape();
                $whitespace = '';
                continue;
            }
            if ($char === ' ' || $char === "\t") {
                $whitespace .= $char;
                $this->pos++;
                continue;
            }
            if ($char === "\n") {
                $whitespace = '';
                $breaks = 0;
                $this->pos++;
                $this->skipSpaces();
                while ($this->char() === "\n") {
                    $breaks++;
                    $this->pos++;
                    $this->skipSpaces();
                }
                $text .= $breaks > 0 ? str_repeat("\n", $breaks) : ' ';
                continue;
            }
            $text .= $whitespace.$char;
            $whitespace = '';
            $this->pos++;
        }
    }

    private function parseEscape(): string
    {
        $char = $this->char(1);
        $this->pos += 2;
        $simple = [
            '0' => "\0", 'a' => "\x07", 'b' => "\x08", 't' => "\t", "\t" => "\t", 'n' => "\n", 'v' => "\x0B",
            'f' => "\x0C", 'r' => "\r", 'e' => "\x1B", ' ' => ' ', '"' => '"', '/' => '/', '\\' => '\\',
            'N' => "\u{85}", '_' => "\u{A0}", 'L' => "\u{2028}", 'P' => "\u{2029}",
        ];
        if (isset($simple[$char])) {
            return $simple[$char];
        }

        $digits = ['x' => 2, 'u' => 4, 'U' => 8][$char] ?? null;
        if ($digits === null) {
            $this->pos -= 2;
            $this->fail('Invalid escape sequence');
        }
        $hex = substr($this->yaml, $this->pos, $digits);
        $character = strlen($hex) === $digits && ctype_xdigit($hex) ? mb_chr((int) hexdec($hex), 'UTF-8') : false;
        if ($character === false) {
            $this->fail('Invalid escape sequence');
        }
        $this->pos += $digits;

        return $character;
    }

    private function parseFlowNode(): mixed
    {
        $this->skipFlowSpace();
        [$anchor, $tag] = $this->parseProperties(true);
        $char = $this->char();
        $value = match (true) {
            $char === '' || str_contains(',]}', $char) => $this->fail('Missing flow value'),
            $char === '{' => $this->parseFlowMapping(),
            $char === '[' => $this->parseFlowSequence(),
            $char === '"' || $char === "'" => $this->parseQuoted(),
            $char === '*' => $this->parseAlias(),
            $tag !== null => $this->parseFlowPlain(),
            default => $this->resolve($this->parseFlowPlain()),
        };

        return $this->applyProperties($value, $anchor, $tag);
    }

    /** @return list<mixed> */
    private function parseFlowSequence(): array
    {
        $this->enter();
        $this->pos++;
        $sequence = [];
        while (true) {
            $this->skipFlowSpace();
            $char = $this->char();
            if ($char === ']') {
                $this->pos++;
                break;
            }
            if ($char === '?' && $this->isFlowSeparator($this->char(1))) {
                $this->fail('Explicit mapping keys are not supported');
            }
            $sequence[] = $this->parseFlowNode();
            $this->skipFlowSpace();
            $this->expectFlowEnd(']');
        }
        $this->depth--;

        return $sequence;
    }

    private function parseFlowMapping(): stdClass
    {
        $this->enter();
        $this->pos++;
        $mapping = new stdClass();
        while (true) {
            $this->skipFlowSpace();
            $char = $this->char();
            if ($char === '}') {
                $this->pos++;
                break;
            }
            if ($char === '?' && $this->isFlowSeparator($this->char(1))) {
                $this->fail('Explicit mapping keys are not supported');
            }
            if ($char === '' || str_contains('[{*&!', $char)) {
                $this->fail('Unsupported flow mapping key');
            }
            $key = $char === '"' || $char === "'" ? $this->parseQuoted() : $this->parseFlowPlain();
            $this->assertNewKey($mapping, $key);

            $this->skipFlowSpace();
            $value = null;
            if ($this->char() === ':') {
                $this->pos++;
                $this->skipFlowSpace();
                $next = $this->char();
                if ($next !== ',' && $next !== '}') {
                    $value = $this->parseFlowNode();
                    $this->skipFlowSpace();
                }
            }
            $mapping->{$key} = $value;
            $this->expectFlowEnd('}');
        }
        $this->depth--;

        return $mapping;
    }

    private function expectFlowEnd(string $closing): void
    {
        $char = $this->char();
        if ($char === ',') {
            $this->pos++;
        } elseif ($char !== $closing) {
            $this->fail($char === '' ? 'Unterminated flow collection' : 'Expected "," or "'.$closing.'"');
        }
    }

    private function parseFlowPlain(): string
    {
        $this->assertPlainStart(true);
        $text = '';
        while (true) {
            $start = $this->pos;
            while ($this->pos < $this->length) {
                $char = $this->yaml[$this->pos];
                if ($char === "\n" || str_contains(self::FLOW_INDICATORS, $char)
                    || ($char === ':' && $this->isFlowSeparator($this->char(1))) || $this->atComment()) {
                    break;
                }
                $this->pos++;
            }
            $text .= rtrim(substr($this->yaml, $start, $this->pos - $start), " \t");
            if ($this->char() !== "\n") {
                return $text;
            }

            $position = $this->pos;
            $breaks = -1;
            while ($position < $this->length && $this->yaml[$position] === "\n") {
                $breaks++;
                $position++;
                $position += strspn($this->yaml, " \t", $position);
            }
            $char = $this->yaml[$position] ?? '';
            if ($char === '' || $char === '#' || str_contains(self::FLOW_INDICATORS, $char)
                || ($char === ':' && $this->isFlowSeparator($this->yaml[$position + 1] ?? ''))) {
                return $text;
            }
            $text .= $breaks > 0 ? str_repeat("\n", $breaks) : ' ';
            $this->pos = $position;
        }
    }

    private function assertPlainStart(bool $flow): void
    {
        $char = $this->char();
        $next = $this->char(1);
        if (str_contains(',[]{}#&*!|>\'"%@`', $char)
            || (str_contains('-?:', $char) && ($flow ? $this->isFlowSeparator($next) : $this->isSeparator($next)))) {
            $this->fail('Unexpected character "'.$char.'"');
        }
    }

    /** @return array{?string, ?string} */
    private function parseProperties(bool $flow): array
    {
        $anchor = null;
        $tag = null;
        while (true) {
            $char = $this->char();
            if ($char === '&' && $anchor === null) {
                $this->pos++;
                $anchor = $this->readName();
                if ($anchor === '') {
                    $this->fail('Missing anchor name');
                }
            } elseif ($char === '!' && $tag === null) {
                $tag = $this->readName();
                if ($tag !== '!!str') {
                    $this->fail('Unsupported tag "'.$tag.'"');
                }
            } else {
                return [$anchor, $tag];
            }
            $flow ? $this->skipFlowSpace() : $this->skipSpaces();
        }
    }

    private function applyProperties(mixed $value, ?string $anchor, ?string $tag): mixed
    {
        if ($tag !== null) {
            if ($value === null) {
                $value = '';
            } elseif (!is_string($value)) {
                $this->fail('The !!str tag applies only to scalars');
            }
        }
        if ($anchor !== null) {
            $this->anchors[$anchor] = $value;
        }

        return $value;
    }

    private function parseAlias(): mixed
    {
        $this->pos++;
        $name = $this->readName();
        if (!array_key_exists($name, $this->anchors)) {
            $this->fail('Unknown alias "'.$name.'"');
        }

        return $this->anchors[$name];
    }

    private function readName(): string
    {
        $start = $this->pos;
        while ($this->pos < $this->length && !str_contains(" \t\n".self::FLOW_INDICATORS, $this->yaml[$this->pos])) {
            $this->pos++;
        }

        return substr($this->yaml, $start, $this->pos - $start);
    }

    private function resolve(string $text): mixed
    {
        return match (true) {
            in_array($text, ['', '~', 'null', 'Null', 'NULL'], true) => null,
            in_array($text, ['true', 'True', 'TRUE'], true) => true,
            in_array($text, ['false', 'False', 'FALSE'], true) => false,
            preg_match('/\A[-+]?(?:0|[1-9][0-9]*)\z/', $text) === 1 => abs((float) $text) < PHP_INT_MAX ? (int) $text : (float) $text,
            preg_match('/\A[-+]?0[0-9]+\z/', $text) === 1 => $text,
            preg_match('/\A0o[0-7]+\z/', $text) === 1 => octdec(substr($text, 2)),
            preg_match('/\A0x[0-9a-fA-F]+\z/', $text) === 1 => hexdec(substr($text, 2)),
            preg_match('/\A[-+]?(?:\.[0-9]+|[0-9]+(?:\.[0-9]*)?)(?:[eE][-+]?[0-9]+)?\z/', $text) === 1 => (float) $text,
            preg_match('/\A[-+]?\.(?:inf|Inf|INF)\z/', $text) === 1 => $text[0] === '-' ? -INF : INF,
            in_array($text, ['.nan', '.NaN', '.NAN'], true) => NAN,
            default => $text,
        };
    }

    private function assertNewKey(stdClass $mapping, string $key): void
    {
        if ($key === '' || str_starts_with($key, "\0")) {
            $this->fail('Unsupported mapping key');
        }
        if (property_exists($mapping, $key)) {
            $this->fail('Duplicate key "'.$key.'"');
        }
    }

    /** Skips blank and comment-only lines. Starts and ends at a line start. */
    private function skipEmptyLines(): void
    {
        while ($this->pos < $this->length) {
            $position = $this->pos + strspn($this->yaml, " \t", $this->pos);
            $char = $this->yaml[$position] ?? '';
            if ($char === '#') {
                $end = strpos($this->yaml, "\n", $position);
                $position = $end === false ? $this->length : $end;
                $char = $this->yaml[$position] ?? '';
            }
            if ($char === '') {
                $this->pos = $this->length;

                return;
            }
            if ($char !== "\n") {
                return;
            }
            $this->pos = $position + 1;
        }
    }

    /** Consumes trailing whitespace, an optional comment and the line break. */
    private function finishLine(): void
    {
        $this->skipSpaces();
        if ($this->atComment()) {
            $end = strpos($this->yaml, "\n", $this->pos);
            $this->pos = $end === false ? $this->length : $end;
        }
        if ($this->pos < $this->length) {
            if ($this->char() !== "\n") {
                $this->fail('Unexpected content');
            }
            $this->pos++;
        }
    }

    private function skipSpaces(): void
    {
        $this->pos += strspn($this->yaml, " \t", $this->pos);
    }

    private function skipFlowSpace(): void
    {
        while ($this->pos < $this->length) {
            $this->pos += strspn($this->yaml, " \t\n", $this->pos);
            if (!$this->atComment()) {
                return;
            }
            $end = strpos($this->yaml, "\n", $this->pos);
            $this->pos = $end === false ? $this->length : $end;
        }
    }

    private function indentation(): int
    {
        $spaces = strspn($this->yaml, ' ', $this->pos);
        if (($this->yaml[$this->pos + $spaces] ?? '') === "\t") {
            $this->pos += $spaces;
            $this->fail('Tabs cannot be used for indentation');
        }

        return $spaces;
    }

    private function column(): int
    {
        $lineBreak = strrpos(substr($this->yaml, 0, $this->pos), "\n");

        return $lineBreak === false ? $this->pos : $this->pos - $lineBreak - 1;
    }

    private function atLineEnd(): bool
    {
        $start = $this->pos;
        $this->skipSpaces();
        $atEnd = $this->char() === '' || $this->char() === "\n" || $this->atComment();
        $this->pos = $start;

        return $atEnd;
    }

    private function atComment(): bool
    {
        return $this->char() === '#' && ($this->pos === 0 || str_contains(" \t\n", $this->yaml[$this->pos - 1]));
    }

    private function atSequenceEntry(): bool
    {
        return $this->char() === '-' && $this->isSeparator($this->char(1));
    }

    private function atMappingIndicator(): bool
    {
        return $this->char() === ':' && $this->isSeparator($this->char(1));
    }

    private function isSeparator(string $char): bool
    {
        return $char === '' || $char === ' ' || $char === "\t" || $char === "\n";
    }

    private function isFlowSeparator(string $char): bool
    {
        return $this->isSeparator($char) || str_contains(self::FLOW_INDICATORS, $char);
    }

    private function char(int $offset = 0): string
    {
        return $this->yaml[$this->pos + $offset] ?? '';
    }

    private function enter(): void
    {
        if (++$this->depth > self::MAX_DEPTH) {
            $this->fail('Nesting is too deep');
        }
    }

    private function fail(string $message): never
    {
        $line = substr_count($this->yaml, "\n", 0, min($this->pos, $this->length)) + 1;

        throw new YamlParseException($message.' at line '.$line.'.');
    }
}
