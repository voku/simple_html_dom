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

        $element = $dom->findOne('p, svg, script');
        static::assertStringStartsWith($element->outerHtml(), $expected);
        static::assertStringContainsString($element->innerHtml(), $expected);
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

    private function requireHtml5()
    {
        if (!Html5DomParser::isHtml5ParserSupported()) {
            static::markTestSkipped('The HTML5 parser needs PHP >= 8.4 with "\Dom\HTMLDocument".');
        }
    }
}
