<?php

declare(strict_types=1);

use voku\helper\AbstractDomParser;
use voku\helper\Html5DomParser;
use voku\helper\HtmlDomParser;

/**
 * The parsers replace e.g. the code of template scripts by a placeholder.
 *
 * @internal
 */
final class PlaceholderTest extends \PHPUnit\Framework\TestCase
{
    const HTML = '<div><script type="text/html"><% if (a) { %><b>x</b><% } %></script></div>';

    /**
     * @return array<string, array{0: class-string<HtmlDomParser>}>
     */
    public function parserProvider(): array
    {
        $parsers = ['HtmlDomParser' => [HtmlDomParser::class]];
        if (Html5DomParser::isHtml5ParserSupported()) {
            $parsers['Html5DomParser'] = [Html5DomParser::class];
        }

        return $parsers;
    }

    /**
     * @dataProvider parserProvider
     */
    public function testTextIsNotTakenForAPlaceholder(string $class)
    {
        $template = '<% a %><img src=x onerror=alert(1)>';
        $script = '<script type="text/html">' . $template . '</script>';
        $signed = (new $class($script))->findOne('script')->getNode()->nodeValue;

        $texts = [
            'simplevokubroken' . \crc32($template),
            'simplevokubroken' . \str_repeat('0', 64) . \base64_encode('<img src=x>') . '~',
        ];
        if (\strpos($signed, 'simplevokubroken') === 0 && \strlen($signed) > 81) {
            $texts[] = \substr($signed, 0, 80) . ($signed[80] === 'A' ? 'B' : 'A') . \substr($signed, 81);
        }
        foreach ($texts as $text) {
            $dom = new $class('<div>' . $script . '<p>' . $text . '</p></div>');

            static::assertSame('<p>' . $text . '</p>', $dom->findOne('p')->outerHtml());
        }
    }

    /**
     * @dataProvider parserProvider
     */
    public function testDifferentTemplatesAreNotMixedUp(string $class)
    {
        // both have the same crc32()
        $contents = [];
        for ($i = 0; $i < 400000; ++$i) {
            $content = '<% ' . $i . ' ' . \substr(\md5((string) $i), 0, 6) . ' %>';
            $hash = \crc32($content);
            if (isset($contents[$hash])) {
                $html = '<script type="text/html">' . $contents[$hash] . '</script><script type="text/html">' . $content . '</script>';
                static::assertSame($html, (new $class($html))->html());

                return;
            }
            $contents[$hash] = $content;
        }

        static::markTestSkipped('no collision found');
    }

    /**
     * @dataProvider parserProvider
     */
    public function testContentIsKeptWithoutTheOriginalParser(string $class)
    {
        $dom = new $class(self::HTML);
        $element = $dom->findOne('div');
        $fromDocument = new $class($dom->getDocument());
        $fromNode = new $class($element->getNode());
        $dom->loadHtml('<p>other</p>');

        static::assertSame(self::HTML, $element->outerHtml());
        static::assertStringContainsString(self::HTML, $fromDocument->html());
        static::assertSame(self::HTML, $fromNode->html());
        static::assertSame('<p>other</p>', $dom->html());
    }

    /**
     * @dataProvider parserProvider
     */
    public function testContentIsKeptIfTheCallbackThrows(string $class)
    {
        $dom = new $class(self::HTML);
        $dom->setCallbackBeforeCreateDom(static function () {
            throw new \RuntimeException('callback');
        });

        try {
            $dom->loadHtml('<p>other</p>');
            static::fail('no exception');
        } catch (\RuntimeException $e) {
            static::assertSame('callback', $e->getMessage());
        }

        static::assertSame(self::HTML, $dom->html());
    }

    public function testContentIsNotKeptInMemory()
    {
        $property = new \ReflectionProperty(AbstractDomParser::class, 'domBrokenReplaceHelper');
        if (\PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $before = $property->getValue();

        $html = '<script>if (a < b) { c(); }</script>' . self::HTML
                . '<p style="background: url(\'data:image/svg+xml;utf8,<svg><path/></svg>\')">x</p>';
        static::assertSame($html, HtmlDomParser::str_get_html($html)->html());

        static::assertSame($before, $property->getValue());
    }

    /**
     * @dataProvider parserProvider
     */
    public function testBrokenHtmlInATagIsKept(string $class)
    {
        $dom = new $class();
        $dom->useKeepBrokenHtml(true);
        $dom->loadHtml('<div><span </b >>x</span></div>');

        static::assertStringNotContainsString('simplevokubroken', $dom->html());
    }

    public function testTextWithManyPlaceholderNamesIsNotSlow()
    {
        $html = '<div><script type="text/html"><% a %></script><p>' . \str_repeat('simplevokubroken', 20000) . '~</p></div>';
        $start = \microtime(true);

        static::assertSame($html, HtmlDomParser::str_get_html($html)->html());
        static::assertLessThan(5, \microtime(true) - $start);
    }

    public function testDamagedContentIsNotRestored()
    {
        $html = '<script type="text/html"><% a %></script>';
        $signed = HtmlDomParser::str_get_html($html)->findOne('script')->getNode()->nodeValue;
        static::assertStringEndsWith('~~', $signed);

        static::assertSame('<% a %>TAIL', HtmlDomParser::putReplacedBackToPreserveHtmlEntities($signed . 'TAIL'));

        $damaged = \substr($signed, 0, -1) . 'TAIL';
        static::assertSame($damaged, HtmlDomParser::putReplacedBackToPreserveHtmlEntities($damaged));

        // a known start of the content must not be slow either
        $prefix = \substr($signed, 0, 48);
        $start = \microtime(true);
        foreach (['', '~'] as $end) {
            $text = \str_repeat($prefix, 50000) . $end;
            static::assertSame($text . '<% a %>', HtmlDomParser::putReplacedBackToPreserveHtmlEntities($text . $signed));
        }
        static::assertLessThan(5, \microtime(true) - $start);
    }

    public function testCopiesOfADocumentDoNotGrow()
    {
        // too long for libxml, so that every copy needs a placeholder for it
        $dom = new HtmlDomParser('<script>' . \str_repeat('a', 9100000) . '</script>');
        $length = \strlen((string) $dom->getDocument()->saveHTML());
        for ($i = 0; $i < 2; ++$i) {
            $dom = new HtmlDomParser($dom->getDocument());
        }

        static::assertLessThan($length + 1000, \strlen((string) $dom->getDocument()->saveHTML()));
        static::assertStringEndsWith('aaa</script>', \trim($dom->html()));
    }

    /**
     * @dataProvider parserProvider
     */
    public function testTemplateScriptInACopyOfADocument(string $class)
    {
        $dom = new $class(self::HTML);
        $copy = new $class($dom->getDocument());

        static::assertSame($dom->findOne('script')->outerHtml(), $copy->findOne('script')->outerHtml());
        static::assertSame('<% if (a) { %><b>x</b><% } %>', $copy->findOne('script')->innerHtml());
    }

    public function testBigTemplateScriptInACopyOfADocument()
    {
        // the signed content is too long for libxml, the content itself is not
        $html = '<div><script type="text/html"><% a %>' . \str_repeat('<b>x</b>', 1000000) . '</script><p>after</p></div>';
        $dom = new HtmlDomParser($html);
        $copy = new HtmlDomParser($dom->getDocument());

        // not "assertSame()", because the diff of long strings needs too much memory
        static::assertTrue(\trim($copy->html()) === $html);
    }

    /**
     * @dataProvider parserProvider
     */
    public function testEndTagOfAScriptWithWhitespace(string $class)
    {
        foreach (['</script >', "</SCRIPT\n>", '</script/>', '</script a="b">'] as $endTag) {
            $dom = new $class('<div><script>a' . $endTag . '<p>x</p><script>b</script><p>y</p></div>');

            static::assertSame('<div><script>a</script><p>x</p><script>b</script><p>y</p></div>', $dom->html(), $endTag);
        }
    }

    public function testBigDocumentAfterAnEndTagWithWhitespace()
    {
        $dom = new HtmlDomParser('<script>a</script >' . \str_repeat('<p>' . \str_repeat('x', 10000) . '</p>', 1000));

        static::assertSame(1000, $dom->getDocument()->getElementsByTagName('p')->length);
    }

    public function testBigScriptWithoutEndTag()
    {
        $dom = new HtmlDomParser('<p>a</p><script>' . \str_repeat('a', 11000000) . 'end');

        static::assertStringEndsWith('aend</script>', $dom->html());
    }
}
