<?php

use voku\helper\Html5DomParser;
use voku\helper\HtmlDomParser;

/**
 * Content must not get lost or change its meaning on the way through the parsers.
 *
 * Found by cross-checking with third-party test suites, see "tests/fixtures/third-party".
 *
 * @internal
 */
final class ContentPreservationTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function unchangedByBothParsersProvider(): array
    {
        return [
            'doctype in a script'      => ['<p>keep</p><script>var a = "<!DOCTYPE html>";</script><p>b</p>'],
            'doctype in a comment'     => ['<p>keep</p><!-- <!DOCTYPE html> --><p>b</p>'],
            'doctype in a style'       => ['<p>keep</p><style>/* <!DOCTYPE html> */</style><p>b</p>'],
            'html end tag in comment'  => ['<p>a</p><!-- </html> --><p>b</p>'],
            'html tags in a comment'   => ['<p>a</p><!-- <html><head><body> --><p>b</p>'],
            'body tag in a script'     => ['<p>a</p><script>var a = "<html><body>";</script>'],
            'percent sign after "<"'   => ['<p>a <% b %> c</p>'],
            'template syntax'          => ['<ul><% foreach ($a as $b) { %><li><%= $b %></li><% } %></ul>'],
            'at and plus after "<"'    => ['<p>1 <@x <+1 <|3</p>'],
            'comment before the end'   => ['<!DOCTYPE html>' . "\n" . '<html><body><p>a</p><!-- </html> --><p>b</p></body></html>'],
            'xlink without a xmlns'    => ['<svg><use xlink:href="#a"></use></svg>'],
        ];
    }

    /**
     * @dataProvider unchangedByBothParsersProvider
     */
    public function testHtmlDomParserKeepsContent(string $html)
    {
        static::assertSame($html, HtmlDomParser::str_get_html($html)->html());
    }

    /**
     * @dataProvider unchangedByBothParsersProvider
     */
    public function testHtml5DomParserKeepsContent(string $html)
    {
        $this->requireHtml5();

        static::assertSame($html, Html5DomParser::str_get_html($html)->html());
    }

    public function testDoctypeInAnAttributeValueIsNotADoctype()
    {
        $html = '<html><body><p title="<!DOCTYPE html>">keep</p></body></html>';

        static::assertSame($html, HtmlDomParser::str_get_html($html)->html());
    }

    public function testContentBeforeTheDoctypeIsOnlyRemovedOnce()
    {
        // every "x" of the document was removed
        static::assertSame(
            '<!DOCTYPE html>' . "\n" . '<html><body>xax</body></html>',
            HtmlDomParser::str_get_html('x<!DOCTYPE html><html><body>xax</body></html>')->html()
        );
    }

    public function testContentAfterTheHtmlEndTagIsStillKept()
    {
        $dom = HtmlDomParser::str_get_html('<html><body><script>var a = "</html>";</script></body></html><p>after</p>');

        static::assertSame('after', $dom->findOne('p')->text());
        static::assertStringEndsWith('</html>', $dom->html());
    }

    public function testVeryLongCommentsDoNotBreakTheDetection()
    {
        $comment = '<!-- ' . \str_repeat('x ', 1000000) . '-->';
        $html = HtmlDomParser::str_get_html('<html><body>' . $comment . '<p>a</p></body></html>')->html();

        static::assertStringStartsWith('<html><body><!-- x', $html);
        static::assertStringEndsWith('--><p>a</p></body></html>', $html);
    }

    public function testNamespacedAttributesKeepTheirName()
    {
        $dom = HtmlDomParser::str_get_html(
            '<svg xmlns:xlink="http://www.w3.org/1999/xlink"><a href="#1" xlink:href="#2">x</a></svg>'
        );

        // "xlink:href" was reported as "href" and replaced the real one
        static::assertSame(['href' => '#1', 'xlink:href' => '#2'], $dom->findOne('a')->getAllAttributes());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function escapedTextProvider(): array
    {
        return [
            'element'               => ['<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>', '<p>&lt;script>alert(1)&lt;/script></p>'],
            'numeric entities'      => ['<p>&#60;img src=x&#x3E;</p>', '<p>&lt;img src=x></p>'],
            'escaped twice'         => ['<p>&amp;lt;b&amp;gt; &amp;nbsp;</p>', '<p>&amp;lt;b&amp;gt; &amp;nbsp;</p>'],
            'percent-encoded'       => ['<p>&#37;3Cscript&#37;3E</p>', '<p>%3Cscript%3E</p>'],
            'attribute'             => ['<p title="&lt;b&gt;">a</p>', '<p title="&lt;b>">a</p>'],
            'style inside of svg'   => ['<svg><style>&lt;img onerror=x&gt;</style></svg>', '<svg><style>&lt;img onerror=x></style></svg>'],
            'entities in a script'  => ['<script>var a = "&quot;&lt;b&amp;";</script>', '<script>var a = "&quot;&lt;b&amp;";</script>'],
            'entities in a comment' => ['<p>a</p><!-- &lt;b&gt; -->', '<p>a</p><!-- &lt;b&gt; -->'],
            'carriage return'       => ['<p>a&#13;b</p>', '<p>a&#13;b</p>'],
            'harmless entities'     => ['<p>a &amp; b &lt; c &copy;</p>', '<p>a & b < c ©</p>'],
        ];
    }

    /**
     * @dataProvider escapedTextProvider
     */
    public function testHtml5DomParserNeverTurnsTextIntoMarkup(string $html, string $expected)
    {
        $this->requireHtml5();

        $dom = Html5DomParser::str_get_html($html);

        static::assertSame($expected, $dom->html());
        static::assertSame($expected, Html5DomParser::str_get_html($dom->html())->html());

        // the comment behind the element is the only content outside of the first element
        $expectedElement = \explode('<!--', $expected)[0];
        \preg_match('~^<[^\s>]+(?: [^"]*"[^"]*")?>(.*)</[^>]+>$~s', $expectedElement, $matches);

        $element = $dom->findOne('p, svg, script');
        static::assertSame($expectedElement, $element->outerHtml());
        static::assertSame($matches[1], $element->innerHtml());
        static::assertNotSame('', $matches[1]);
    }

    public function testHtml5DomParserResolvesEntitiesInTextOnlyOnce()
    {
        $this->requireHtml5();

        $dom = Html5DomParser::str_get_html('<p>&lt;b&gt; &amp;lt;i&amp;gt;</p>');

        static::assertSame('<b> &lt;i&gt;', $dom->findOne('p')->text());
        static::assertSame('<b> &lt;i&gt;', $dom->text());
    }

    /**
     * @return array<string, array{0: string, 1?: string}>
     */
    public static function notRepresentableInXmlProvider(): array
    {
        return [
            'double hyphen in a comment' => ['<p>x</p><!-- a -- b --><p>y</p>'],
            'comment ends with a hyphen' => ['<p>x</p><!-- a ---><p>y</p>'],
            'form feed'                  => ["<p>a\fb</p>"],
            'control character'          => ["<p title=\"a\x01b\">a\x0bb</p>"],
            'control character + entity' => ["<p title=\"\x01&amp; \">a\x01 & b</p>", "<p title=\"\x01& \">a\x01 & b</p>"],
            'noncharacter'               => ["<p>a\u{FFFF}b</p>"],
            'quote in a tag name'        => ['<div">x</div">'],
            'less-than in a tag name'    => ['<a<b>x</a<b>'],
            'doctype without a name'     => ['<!DOCTYPE><html><head></head><body>x</body></html>', '<html><head></head><body>x</body></html>'],
            'deep nesting'               => [\str_repeat('<div>', 400) . 'x' . \str_repeat('</div>', 400)],
        ];
    }

    /**
     * @dataProvider notRepresentableInXmlProvider
     */
    public function testHtml5DomParserAcceptsContentXmlCannotRepresent(string $html, ?string $expected = null)
    {
        $this->requireHtml5();

        static::assertSame(self::asSerialized($expected ?? $html), Html5DomParser::str_get_html($html)->html());
    }

    public function testHtml5DomParserKeepsControlCharactersInTheDom()
    {
        $this->requireHtml5();

        $dom = Html5DomParser::str_get_html("<p title=\"a\x01b\">a\x0b\fb</p>");

        static::assertSame("a\x0b\fb", $dom->getDocument()->textContent);
        static::assertSame("a\x01b", $dom->findOne('p')->getAttribute('title'));
    }

    public function testHtml5DomParserAcceptsContentXmlCannotRepresentInMutations()
    {
        $this->requireHtml5();

        $dom = Html5DomParser::str_get_html('<div>x</div>');
        $dom->findOne('div')->innerhtml = "<!-- a -- b --><i\">a\fb</i\">";

        static::assertSame(self::asSerialized("<div><!-- a -- b --><i\">a\fb</i\"></div>"), $dom->html());
        static::assertSame("a\fb", $dom->getDocument()->textContent);
    }

    public function testHtml5DomParserReadsCharsetsTheSystemCannotWrite()
    {
        $this->requireHtml5();

        // "EUC-KR" for the two syllables of "Hangul"
        $dom = Html5DomParser::str_get_html("<meta charset=\"euc-kr\"><p>\xc7\xd1\xb1\xdb &euro;</p>");

        static::assertSame("\u{d55c}\u{ae00} \u{20ac}", $dom->findOne('p')->text());
    }

    /**
     * libxml2 < 2.14 keeps control characters in the DOM, but drops them when it writes HTML.
     */
    private static function asSerialized(string $html): string
    {
        $document = new \DOMDocument();
        $element = $document->appendChild($document->createElement('p'));
        $element->appendChild($document->createTextNode("\x01"));

        return $document->saveHTML($element) === "<p>\x01</p>"
            ? $html
            : (string) \preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', '', $html);
    }

    /**
     * The names that the parsers use internally are ordinary text, if they are part of the content.
     *
     * @return array<string, array{0: string}>
     */
    public static function internalNamesProvider(): array
    {
        return [
            'less-than'             => ['SHDOM_LESS_THANimg src=x onerror=alert(1)>'],
            'less-than + unknown'   => ['SHDOM_LESS_THANSHDOM_x onclick=alert(1)>'],
            'escaped less-than'     => ['SHDOM_ESCAPED_LESS_THANimg src=x onerror=alert(1)>'],
            'less-than as entities' => ['&#83;HDOM_LESS_THANimg src=x onerror=alert(1)>'],
            'less-than in a tag'    => ['&lt;SHDOM_AT&lt;img src=x onerror=alert(1)>'],
            'less-than + symbol'    => ['SHDOM_LESS_THANSHDOM_ATimg src=x onerror=alert(1)>'],
        ];
    }

    /**
     * @dataProvider internalNamesProvider
     */
    public function testInternalNamesInTheContentNeverCreateMarkup(string $text)
    {
        $parserClasses = [HtmlDomParser::class];
        if (Html5DomParser::isHtml5ParserSupported()) {
            $parserClasses[] = Html5DomParser::class;
        }

        foreach ($parserClasses as $parserClass) {
            $dom = $parserClass::str_get_html('<p title="' . $text . '">' . $text . '</p>');
            static::assertCount(0, $parserClass::str_get_html($dom->html())->findMulti('p *'), $dom->html());

            $dom = $parserClass::str_get_html('<p>a</p>');
            $dom->findOne('p')->innerhtml = $text;
            static::assertCount(0, $parserClass::str_get_html($dom->html())->findMulti('p *'), $dom->html());
        }
    }

    public function testInternalEndTagsInTheContentNeverCreateMarkup()
    {
        $this->requireHtml5();

        // the internal end tag is removed from the output, so the "<" would be in front of "img>"
        $html = Html5DomParser::str_get_html('<simplevokuwrapperimg>&lt;</simplevokuwrapperimg>')->html();

        static::assertCount(0, Html5DomParser::str_get_html($html)->findMulti('img'), $html);
    }

    public function testManyUnclosedElementsDoNotSlowDownTheDetection()
    {
        // only the detection, older libxml2 versions need a lot of time for such input themselves
        $findMarkupPosition = new \ReflectionMethod(HtmlDomParser::class, 'findMarkupPosition');
        if (\PHP_VERSION_ID < 80100) {
            $findMarkupPosition->setAccessible(true);
        }

        foreach (['<script>', '<title>', '<textarea>'] as $tag) {
            $html = '</scripts><script></script>' . \str_repeat($tag, 100000) . '</html>';
            $start = \microtime(true);

            static::assertSame(\strlen($html) - 7, $findMarkupPosition->invoke(null, $html, '</html>'));
            // the time per element was proportional to the size of the input
            static::assertLessThan(5, \microtime(true) - $start, $tag);
        }
    }

    public function testHtml5DomParserReturnsTheTextOfAForeignStyleElement()
    {
        $this->requireHtml5();

        $dom = Html5DomParser::str_get_html('<svg><style>&lt;img&gt;&amp;amp;</style></svg>');

        static::assertSame('<img>&amp;', $dom->findOne('style')->text());
        static::assertSame('<img>&amp;', $dom->findOne('style')->childNodes(0)->text());
        static::assertSame('&lt;img>&amp;amp;', $dom->findOne('style')->innerHtml());
        static::assertSame('<svg><style>&lt;img>&amp;amp;</style></svg>', $dom->html());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function foreignRawTextProvider(): array
    {
        return [
            'style'           => ['style'],
            'script'          => ['script'],
            'xmp'             => ['xmp'],
            'iframe'          => ['iframe'],
        ];
    }

    /**
     * @dataProvider foreignRawTextProvider
     */
    public function testHtml5DomParserEscapesTheTextOfChildElementsInForeignContent(string $tagName)
    {
        $this->requireHtml5();

        $content = '<g title=\'"&gt;&lt;img src=x&gt;\'>&lt;img src=x></g>'
            . '<foreignObject><p>&lt;img src=x></p><script>a<b&&"&lt;"</script></foreignObject>';
        $html = '<svg><' . $tagName . '>' . $content . '</' . $tagName . '></svg>';

        $dom = Html5DomParser::str_get_html($html);

        static::assertCount(0, Html5DomParser::str_get_html($dom->html())->findMulti('img'), $dom->html());
        // libxml2 decides if the ">" in the text of the child elements is escaped
        static::assertSame(\str_replace('&gt;', '>', $html), \str_replace('&gt;', '>', $dom->html()));
        static::assertCount(0, Html5DomParser::str_get_html('<svg>' . $dom->findOne($tagName)->innerHtml() . '</svg>')->findMulti('img'));
        static::assertStringContainsString('<p>&lt;img src=x', $dom->findOne($tagName)->innerHtml());
        static::assertStringContainsString('<img src=x>', $dom->findOne($tagName)->text());
    }

    public function testHtml5DomParserRestoresElementNamesOnlyInTags()
    {
        $this->requireHtml5();

        $html = '<div" title="a &lt;divU000022>">x</div"><script>var a = "<divU000022>";</script><!-- <divU000022> -->';

        static::assertSame($html, Html5DomParser::str_get_html($html)->html());
    }

    public function testHtml5DomParserKeepsTheMarkerOfParkedCharactersInMutations()
    {
        $this->requireHtml5();

        $dom = Html5DomParser::str_get_html('<div>x</div>');
        $dom->findOne('div')->innerhtml = '&#115;implevokuchar41;';

        static::assertSame('<div>simplevokuchar41;</div>', $dom->html());
    }

    public function testABracketInFrontOfALinkSchemeIsKept()
    {
        foreach (['<[https]>', '<[http]> x', '<[httpfoo https://example.com]>', '<[https://example.com]>', '<[https://example.com/a] and [https://example.com/a]b'] as $text) {
            $dom = HtmlDomParser::str_get_html('<p>' . $text . '</p>');

            static::assertSame('<p>' . $text . '</p>', $dom->html());
            static::assertSame($text, $dom->findOne('p')->text());
        }
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function foreignContentProvider(): array
    {
        return [
            'svg'                             => ['<svg>|</svg>', true],
            'math'                            => ['<math>|</math>', true],
            'svg > desc'                      => ['<svg><desc>|</desc></svg>', false],
            'math > desc'                     => ['<math><desc>|</desc></math>', true],
            'math > title'                    => ['<math><title>|</title></math>', true],
            'math > svg > desc'               => ['<math><svg><desc>|</desc></svg></math>', true],
            'math > mtext'                    => ['<math><mtext>|</mtext></math>', false],
            'math > mtext > mglyph'           => ['<math><mtext><mglyph>|</mglyph></mtext></math>', true],
            'math > mi > malignmark'          => ['<math><mi><malignmark>|</malignmark></mi></math>', true],
            'svg > mi'                        => ['<svg><mi>|</mi></svg>', true],
            'svg > foreignObject'             => ['<svg><foreignObject><p>|</p></foreignObject></svg>', false],
            'svg > foreignObject > math'      => ['<svg><foreignObject><math><desc>|</desc></math></foreignObject></svg>', true],
            'svg > annotation-xml'            => ['<svg><annotation-xml encoding="text/html">|</annotation-xml></svg>', true],
            'annotation-xml'                  => ['<math><annotation-xml>|</annotation-xml></math>', true],
            'annotation-xml (unknown)'        => ['<math><annotation-xml encoding="foo">|</annotation-xml></math>', true],
            'annotation-xml (HTML)'           => ['<math><annotation-xml encoding="Text/HTML">|</annotation-xml></math>', false],
            'annotation-xml (HTML) > mglyph'  => ['<math><annotation-xml encoding="text/html"><mglyph>|</mglyph></annotation-xml></math>', false],
            'annotation-xml (XHTML)'          => ['<math><annotation-xml encoding="application/xhtml+xml">|</annotation-xml></math>', false],
            'annotation-xml > svg'            => ['<math><annotation-xml><svg>|</svg></annotation-xml></math>', true],
            'annotation-xml > svg > desc'     => ['<math><annotation-xml><svg><desc>|</desc></svg></annotation-xml></math>', false],
        ];
    }

    /**
     * Only in SVG / MathML the content of "<style>" has entities.
     *
     * @dataProvider foreignContentProvider
     */
    public function testHtml5DomParserKnowsIfAStyleElementIsForeign(string $markup, bool $isForeign)
    {
        $this->requireHtml5();

        $html = \str_replace('|', $isForeign ? '<style>&lt;img src=x></style>' : '<style>a<b && c>d</style>', $markup);

        $document = Html5DomParser::str_get_html($html);
        $mutation = Html5DomParser::str_get_html('<div>x</div>');
        $mutation->findOne('div')->innerhtml = $html;

        foreach ([$document->html(), $mutation->html()] as $output) {
            static::assertCount(0, Html5DomParser::str_get_html($output)->findMulti('img'), $output);
            // a mutation writes MathML in SVG, and the other way around, with the prefix "default:"
            static::assertStringContainsString(
                $isForeign ? 'style>&lt;img src=x' : '<style>a<b && c>d</style>',
                $output
            );
        }
    }

    public function testHtml5DomParserFindsHtmlInsideOfInsertedSvg()
    {
        $this->requireHtml5();

        $dom = Html5DomParser::str_get_html('<div>x</div>');
        $dom->findOne('div')->innerhtml = '<svg><foreignObject><p>a <b>c</b></p></foreignObject></svg><p>d</p>';

        static::assertCount(2, $dom->findMulti('p'));
        static::assertStringContainsString('<foreignObject><p>a <b>c</b></p></foreignObject>', $dom->html());
        static::assertStringNotContainsString('xmlns=""', $dom->html());
    }

    public function testHtml5DomParserKeepsTheXmlnsAttributeOfInsertedHtmlNextToSvg()
    {
        $this->requireHtml5();

        $dom = Html5DomParser::str_get_html('<div>x</div>');
        $dom->findOne('div')->innerhtml = '<svg></svg><p xmlns="urn:user">a</p>';

        static::assertStringContainsString('<p xmlns="urn:user">a</p>', $dom->html());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function encodedDocumentProvider(): array
    {
        $html = '<!doctype html><html><head></head><body><svg><style>&lt;img src=x></style></svg><p>&#13;a</p></body></html>';

        return [
            'UTF-16LE'    => ["\xFF\xFE" . \mb_convert_encoding($html, 'UTF-16LE', 'UTF-8')],
            'UTF-16BE'    => ["\xFE\xFF" . \mb_convert_encoding($html, 'UTF-16BE', 'UTF-8')],
            'ISO-2022-JP' => [\str_replace(['<head>', '<svg>', '<style>'], ['<head><meta charset="iso-2022-jp">', "<s\x1B(Bvg>", "<st\x1B(Byle>"], $html)],
        ];
    }

    /**
     * @dataProvider encodedDocumentProvider
     */
    public function testHtml5DomParserEscapesForeignTextInEveryEncoding(string $html)
    {
        $this->requireHtml5();

        $dom = Html5DomParser::str_get_html($html);

        static::assertCount(1, $dom->findMulti('style'));
        static::assertSame('<img src=x>', $dom->findOne('style')->text());
        static::assertSame("\ra", $dom->findOne('p')->getNode()->textContent);
        static::assertCount(0, Html5DomParser::str_get_html($dom->html())->findMulti('img'), $dom->html());
    }

    public function testHtml5DomParserRestoresNamesInTheChildElementsOfAForeignStyleElement()
    {
        $this->requireHtml5();

        $html = '<svg><style><!-- <g data-simplevokuinvalidattr-62616440="x"> --><g title="data-simplevokuinvalidattr-62616440=" bad@="x">y</g></style></svg>';
        $dom = Html5DomParser::str_get_html($html);

        static::assertSame($html, $dom->html());
        static::assertStringContainsString(' bad@="x">y</g>', $dom->findOne('style')->innerHtml());
        static::assertStringContainsString(' bad@="x">y</g>', $dom->findOne('style')->outerHtml());
    }

    public function testHtml5DomParserFindsAFreeMarkerForParkedCharactersFast()
    {
        $this->requireHtml5();

        $text = 'simplevokuchar';
        for ($i = 1; $i <= 50000; ++$i) {
            $text .= ' simplevokuchar' . $i . 'x';
        }

        $dom = Html5DomParser::str_get_html('<div>x</div>');
        $start = \microtime(true);
        $dom->findOne('div')->innerhtml = '&#1;' . $text;

        // it was about 30 seconds when every number was tried
        static::assertLessThan(5, \microtime(true) - $start);
        static::assertStringEndsWith($text, $dom->findOne('div')->text());
    }

    private function requireHtml5()
    {
        if (!Html5DomParser::isHtml5ParserSupported()) {
            static::markTestSkipped('The HTML5 parser needs PHP >= 8.4 with "\Dom\HTMLDocument".');
        }
    }
}
