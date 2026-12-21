<?php

use voku\helper\Html5DomParser;

/**
 * The HTML parsing tests of web-platform-tests (WPT), the suite browsers are tested with.
 *
 * PHP's own "\Dom\HTMLDocument" does the parsing, so this does not test PHP against the
 * specification. It checks that nothing gets lost or changed on the way from that tree to the
 * "\DOMDocument" of this library.
 *
 * @internal
 */
final class Html5DomParserWebPlatformTest extends \PHPUnit\Framework\TestCase
{
    /**
     * Cases with a different tree, by the shared input preparation of "HtmlDomParser".
     */
    private const KNOWN_DIFFERENCES = [
        // content before a misplaced doctype is dropped
        '<table><!DOCTYPE html></table>',
        '<select><!DOCTYPE html></select>',
        '<table><colgroup><!DOCTYPE html></colgroup></table>',
        '<frameset></frameset><!DOCTYPE html>',
        '<svg><!DOCTYPE html></svg>',
        '<head><noscript><!doctype html><!--foo--></noscript>',
        '<table>a<!doctype html>',
        '<html><frameset></frameset></html><!doctype html>',
        // content after </html> is moved before it
        '<head></html><meta><p>',
        '<!doctype html></html> <head>',
        '<html></html><!-- foo -->',
        '<!doctype html><body></body></html><plaintext></plaintext>',
        '<!doctype html><frameset></frameset></html><noframes>abc',
        '<!doctype html><frameset></frameset></html><noframes>abc</noframes><!--abc-->',
        '<!doctype html><html><frameset></frameset></html><!--foo-->',
        '</html><!--abc-->',
        '<html><body></body></html><!-- Hi there -->',
        '<html><body></body></html><!-- Comment A --><!-- Comment B --><!-- Comment C --><!-- Comment D --><!-- Comment E -->',
        "<html><body></body></html>\n   <!-- Hi there -->",
        '<html><frameset><!--1--><noframes>A</noframes><!--2--></frameset><!--3--><noframes>B</noframes><!--4--></html><!--5--><noframes>C</noframes><!--6-->',
    ];

    protected function setUp(): void
    {
        if (!Html5DomParser::isHtml5ParserSupported()) {
            static::markTestSkipped('The HTML5 parser needs PHP >= 8.4 with "\Dom\HTMLDocument".');
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function fileProvider(): array
    {
        $files = [];
        foreach (\glob(__DIR__ . '/fixtures/third-party/wpt/*.dat') ?: [] as $file) {
            $files[\basename($file)] = [$file];
        }

        return $files;
    }

    /**
     * @dataProvider fileProvider
     */
    public function testTheTreeOfTheHtml5ParserIsKept(string $file)
    {
        foreach (self::readInputs($file) as $html) {
            $native = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR | \Dom\HTML_NO_DEFAULT_NS);
            $dom = Html5DomParser::str_get_html($html);
            $isKept = self::dumpTree($native) === self::dumpTree($dom->getDocument(), $dom);

            if (\in_array($html, self::KNOWN_DIFFERENCES, true)) {
                static::assertFalse($isKept, 'no longer a known difference: ' . $html);

                continue;
            }

            if ($isKept) {
                static::assertTrue($isKept);
            } else {
                static::assertSame(self::dumpTree($native), self::dumpTree($dom->getDocument(), $dom), $html);
            }
        }
    }

    /**
     * @return string[]
     */
    private static function readInputs(string $file): array
    {
        \preg_match_all('/(?:\A|\n\n)#data\n(.*?)\n?#errors\n/s', (string) \file_get_contents($file), $matches);

        return \array_filter($matches[1], static function (string $html): bool {
            return $html !== '';
        });
    }

    /**
     * @param \Dom\Node|\DOMNode $parent
     */
    private static function dumpTree($parent, ?Html5DomParser $parser = null, int $level = 0): string
    {
        $tree = '';
        $indent = \str_repeat('  ', $level);

        foreach ($parent->childNodes as $node) {
            if ($node->nodeType === \XML_ELEMENT_NODE) {
                // names that XML does not allow have a coerced name in the legacy DOM
                $name = \preg_replace_callback('/[^a-z0-9:_.-]/', static function (array $matches): string {
                    return 'u' . \str_pad(\bin2hex($matches[0]), 6, '0', \STR_PAD_LEFT);
                }, \strtolower($node->nodeName));

                $attributes = [];
                foreach ($node->attributes as $attribute) {
                    $attributeName = $parser === null
                        ? $attribute->nodeName
                        : $parser->mapDomAttributeNameToPublic($attribute->nodeName);
                    $attributes[] = $indent . '  ' . $attributeName . '=' . \json_encode($attribute->value) . "\n";
                }
                \sort($attributes);

                $tree .= $indent . '<' . $name . ">\n" . \implode('', $attributes) . self::dumpTree($node, $parser, $level + 1);
            } elseif ($node->nodeType === \XML_COMMENT_NODE) {
                $tree .= $indent . '<!--' . $node->nodeValue . "-->\n";
            } elseif ($node->nodeType !== \XML_DOCUMENT_TYPE_NODE) {
                $tree .= $indent . \json_encode($node->nodeValue) . "\n";
            }
        }

        return $tree;
    }
}
