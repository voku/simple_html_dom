<?php

declare(strict_types=1);

use voku\helper\Html5DomParser;
use voku\helper\HtmlDomParser;
use voku\helper\XmlDomParser;

/**
 * "\uXXXX" is an escape of JavaScript / JSON, in HTML and XML it is only text.
 *
 * INFO: "voku/portable-utf8" (optional) decodes it, so the CI runs these tests also with this package.
 *
 * @internal
 */
final class UnicodeEscapeTest extends \PHPUnit\Framework\TestCase
{
    const TEXT = 'ä \u0041 \u00e4 \ud83d\ude00 \\\\u0041 \u12 %u0041 \U0041';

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
    public function testHtml(string $class)
    {
        $documents = [
            '<p>' . self::TEXT . '</p>',
            '<p title="' . self::TEXT . '">x</p>',
            '<textarea>' . self::TEXT . '</textarea>',
            '<script>var a = "' . self::TEXT . '";</script>',
            '<script type="application/json">{"a":"' . self::TEXT . '"}</script>',
            '<script type="text/html"><% a %>' . self::TEXT . '</script>',
        ];
        foreach ($documents as $html) {
            $dom = new $class($html);

            static::assertSame($html, $dom->html());
            static::assertSame($html, $dom->html(true));
            static::assertSame($html, $dom->findOne('p, textarea, script')->outerHtml());
        }
    }

    /**
     * @dataProvider parserProvider
     */
    public function testContentOfAnElement(string $class)
    {
        $element = (new $class('<p title="' . self::TEXT . '">' . self::TEXT . '</p>'))->findOne('p');

        static::assertSame(self::TEXT, $element->innerHtml());
        static::assertSame(self::TEXT, $element->innerHtml(true));
        static::assertSame(self::TEXT, $element->text());
        static::assertSame(self::TEXT, $element->text(true));
        static::assertSame(self::TEXT, $element->getAttribute('title'));
    }

    /**
     * @dataProvider parserProvider
     */
    public function testChangedElement(string $class)
    {
        $dom = new $class('<div><p>x</p></div>');

        $dom->findOne('p')->setAttribute('title', self::TEXT);
        static::assertSame('<div><p title="' . self::TEXT . '">x</p></div>', $dom->html());

        // was an exception: "Not valid HTML fragment!"
        $dom->findOne('p')->innerhtml = '<b>' . self::TEXT . '</b>';
        static::assertSame('<div><p title="' . self::TEXT . '"><b>' . self::TEXT . '</b></p></div>', $dom->html());

        $dom->findOne('p')->outerhtml = '<i>' . self::TEXT . '</i>';
        static::assertSame('<div><i>' . self::TEXT . '</i></div>', $dom->html());
    }

    /**
     * @dataProvider parserProvider
     */
    public function testFile(string $class)
    {
        $html = '<p title="' . self::TEXT . '">' . self::TEXT . '</p>';
        $file = (string) \tempnam(\sys_get_temp_dir(), 'shd');
        \file_put_contents($file, $html);

        try {
            static::assertSame($html, (new $class())->loadHtmlFile($file)->html());
        } finally {
            \unlink($file);
        }
    }

    /**
     * @dataProvider parserProvider
     */
    public function testEscapeWithAnEntityOrPercentEncoding(string $class)
    {
        // an escape that is the result of the decoding is not decoded either, also not by "html(true)"
        foreach (['<!--&#92;u0041-->', '<!--%5Cu0041-->', '<!--%25u0041-->', '<p>&#92;u0041</p>', '<p>%5Cu0041</p>', '<p>%25u0041</p>'] as $html) {
            $dom = new $class($html);

            foreach ([$dom->html(), $dom->html(true)] as $result) {
                static::assertSame(1, \preg_match('/u0041(?:-->|<\/p>)$/', $result), $html . ' => ' . $result);
            }
        }
    }

    /**
     * @dataProvider parserProvider
     */
    public function testTextOfTheDomNode(string $class)
    {
        $dom = new $class('<div><p>x</p></div>');
        $dom->findOne('p')->getNode()->nodeValue = self::TEXT;

        static::assertSame('<div><p>' . self::TEXT . '</p></div>', $dom->html());
        static::assertSame('<div><p>' . self::TEXT . '</p></div>', $dom->html(true));
    }

    public function testXml()
    {
        $xml = '<r><a t="' . self::TEXT . '">' . self::TEXT . '</a></r>';
        $dom = new XmlDomParser($xml);

        static::assertSame($xml, \trim($dom->xml()));
        static::assertSame($xml, \trim($dom->html()));
        static::assertSame(self::TEXT, $dom->findOne('a')->innerXml());
        static::assertSame(self::TEXT, $dom->findOne('a')->text());
    }
}
