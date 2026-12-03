<?php

declare(strict_types=1);

namespace NeuronAI\AgentSkills\Tests;

use NeuronAI\AgentSkills\YamlParseException;
use NeuronAI\AgentSkills\YamlParser;
use PHPUnit\Framework\TestCase;
use stdClass;

class YamlParserTest extends TestCase
{
    /** @dataProvider documents */
    public function test_parses_supported_yaml(string $yaml, mixed $expected): void
    {
        $this->assertSame($expected, self::normalize((new YamlParser())->parse($yaml)));
    }

    /** @return array<string, array{string, mixed}> */
    public static function documents(): array
    {
        return [
            'core schema scalars' => [
                "a: 1\nb: -2.5\nc: 0x1F\nd: 0o17\ne: ~\nf: .inf\ng: 1e3\nh: 0123\ni: TRUE\nj: null\nk:\n",
                ['a' => 1, 'b' => -2.5, 'c' => 31, 'd' => 15, 'e' => null, 'f' => INF, 'g' => 1000.0, 'h' => '0123', 'i' => true, 'j' => null, 'k' => null],
            ],
            'block sequences' => [
                "list:\n- a\n- b: 1\n  c: 2\n- - x\n  - y\n-\n  z\nafter: end\n",
                ['list' => ['a', ['b' => 1, 'c' => 2], ['x', 'y'], 'z'], 'after' => 'end'],
            ],
            'nested mappings' => [
                "k:\n  nested:\n    deep: true\n  other: null\n",
                ['k' => ['nested' => ['deep' => true], 'other' => null]],
            ],
            'folded with more indented lines' => [
                "k: >\n  one\n  two\n\n  three\n    more\n  four\n\nnext: x\n",
                ['k' => "one two\nthree\n  more\nfour\n", 'next' => 'x'],
            ],
            'kept trailing lines' => ["k: |+\n  keep\n\n\nn: 1\n", ['k' => "keep\n\n\n", 'n' => 1]],
            'indentation indicator' => ["k: |2\n    indented\n  base\n", ['k' => "  indented\nbase\n"]],
            'double quoted escapes' => [
                "k: \"esc \\t \\u00e9 \\x41 \\\"q\\\" line\\\n   continued\"\n",
                ['k' => "esc \t é A \"q\" linecontinued"],
            ],
            'quoted line folding' => ["k: 'a\n\n  b'\n", ['k' => "a\nb"]],
            'plain folding over blank line' => ["k: plain\n\n  continued\n", ['k' => "plain\ncontinued"]],
            'flow collections' => [
                "k: [a, b, [c, d], {e: f}, ]\nm: {a: 1,\n  b: [x,\n y], c}\n",
                ['k' => ['a', 'b', ['c', 'd'], ['e' => 'f']], 'm' => ['a' => 1, 'b' => ['x', 'y'], 'c' => null]],
            ],
            'anchored collection' => ["k: &x {a: 1}\nm: *x\n", ['k' => ['a' => 1], 'm' => ['a' => 1]]],
            'quoted keys' => ["\"quoted key\": v\n'single key': w\n", ['quoted key' => 'v', 'single key' => 'w']],
            'comments' => ["# head\nk: value # trailing\n  # indented\nl: x#not-comment\n", ['k' => 'value', 'l' => 'x#not-comment']],
            'colons inside plain scalars' => ["url: http://example.com/a:b\n", ['url' => 'http://example.com/a:b']],
            'tagged null' => ["k: !!str\n", ['k' => '']],
            'windows line endings' => ["a: 1\r\nb: |\r\n  x\r\n", ['a' => 1, 'b' => "x\n"]],
        ];
    }

    /** @dataProvider invalidDocuments */
    public function test_rejects_unsupported_or_invalid_yaml(string $yaml, string $message): void
    {
        $this->expectException(YamlParseException::class);
        $this->expectExceptionMessage($message);
        (new YamlParser())->parse($yaml);
    }

    /** @return array<string, array{string, string}> */
    public static function invalidDocuments(): array
    {
        return [
            'colon in plain value' => ["k: Write: clearly\n", 'colon cannot be used'],
            'unterminated flow' => ["k: [a, b\n", 'Unterminated flow collection'],
            'unterminated quote' => ["k: 'open\n", 'Unterminated quoted scalar'],
            'duplicate key' => ["a: 1\na: 2\n", 'Duplicate key "a" at line 2'],
            'custom tag' => ["k: !custom x\n", 'Unsupported tag "!custom"'],
            'unknown alias' => ["k: *missing\n", 'Unknown alias "missing"'],
            'bad indentation' => ["a:\n  b: 1\n c: 2\n", 'Unexpected indentation at line 3'],
            'bad escape' => ["k: \"bad \\q\"\n", 'Invalid escape sequence'],
            'tab indentation' => ["a: 1\n\tb: 2\n", 'Tabs cannot be used'],
            'complex flow key' => ["k: {[a]: b}\n", 'Unsupported flow mapping key'],
            'trailing content' => ["{a: b}: c\n", 'Unexpected content'],
            'directive' => ["%YAML 1.2\n", 'Unexpected character'],
            'invalid utf-8' => ["k: \xC3\x28\n", 'not valid UTF-8'],
            'deep nesting' => [str_repeat('[', 65).str_repeat(']', 65), 'Nesting is too deep'],
        ];
    }

    private static function normalize(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        return is_array($value) ? array_map(self::normalize(...), $value) : $value;
    }
}
