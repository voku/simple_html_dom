<?php

declare(strict_types=1);

use voku\helper\Html5DomParser;
use voku\helper\HtmlDomParser;
use voku\helper\XmlDomParser;

/**
 * The output has the same structure as the document: the value of an attribute can not end the attribute,
 * and the text of a DOM node can not become an element.
 *
 * INFO: "voku/portable-utf8" (optional) decodes entities more than once, so the CI runs these tests
 *       also with this package.
 *
 * @internal
 */
final class EscapedOutputTest extends \PHPUnit\Framework\TestCase
{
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
    public function testQuoteStaysInTheAttribute(string $class)
    {
        foreach (['href', 'src', 'action', 'name', 'title', 'data-x'] as $attribute) {
            foreach (['x" lang="y', 'x" y=\'z', 'x&quot; lang=&quot;y'] as $value) {
                $html = '<div><a ' . $attribute . '="1">z</a></div>';

                $dom = new $class($html);
                $dom->findOne('a')->setAttribute($attribute, $value);
                $this->assertOnlyAttribute($class, $attribute, $value, $dom);

                $dom = new $class($html);
                $dom->findOne('a')->getNode()->setAttribute($attribute, $value);
                $this->assertOnlyAttribute($class, $attribute, $value, $dom);
            }

            $dom = new $class('<div><a ' . $attribute . "='x\" lang=\"y'>z</a></div>");
            $this->assertOnlyAttribute($class, $attribute, 'x" lang="y', $dom);
        }
    }

    /**
     * @dataProvider parserProvider
     */
    public function testEncodedQuoteStaysInTheAttribute(string $class)
    {
        foreach (['href', 'title'] as $attribute) {
            foreach (['x%2522 lang=%2522y', 'x%26quot; lang=%26quot;y', 'x&amp;quot; lang=y'] as $value) {
                $dom = new $class('<div><a ' . $attribute . '="1">z</a></div>');
                $dom->findOne('a')->getNode()->setAttribute($attribute, $value);
                $this->assertOnlyAttribute($class, $attribute, $value, $dom);
            }
        }
    }

    public function testQuoteInLink()
    {
        $dom = new HtmlDomParser('<div><a href="1">z</a></div>');
        $link = $dom->findOne('a');

        $link->href = 'x" lang="y';
        static::assertSame('<div><a href=\'x" lang="y\'>z</a></div>', $dom->html());
        static::assertSame('<div><a href=\'x" lang="y\'>z</a></div>', $dom->html(true));
        static::assertSame('<a href=\'x" lang="y\'>z</a>', $link->outerhtml);
        static::assertSame('x" lang="y', $link->href);

        $link->href = 'x"y\'z';
        static::assertSame('<div><a href="x&quot;y\'z">z</a></div>', $dom->html());
        static::assertSame('x"y\'z', $link->href);
    }

    public function testLinkIsNotChanged()
    {
        foreach (['/a%20b?c=%22d%22&e=%26%25', '/ä?b=c d', '/?a={{ b }}&c=[d]', '/a%', '%3Cb%3E'] as $link) {
            $html = '<div><a href="' . $link . '" title="' . $link . '">z</a></div>';
            static::assertSame($html, (new HtmlDomParser($html))->html());

            $dom = new HtmlDomParser('<div><a href="1" title="1">z</a></div>');
            $dom->findOne('a')->href = $link;
            $dom->findOne('a')->title = $link;
            static::assertSame($html, $dom->html());
        }
    }

    public function testPercentOfDomNodeValueIsNotDecoded()
    {
        $dom = new HtmlDomParser('<div><a title="1">z</a></div>');
        $node = $dom->findOne('a')->getNode();
        $node->setAttribute('title', '100%25 %41');
        $node->textContent = '100%25 %41';

        static::assertSame('<div><a title="100%25 %41">100%25 %41</a></div>', $dom->html());
        static::assertSame('100%25 %41', $dom->findOne('a')->text());
    }

    /**
     * @dataProvider parserProvider
     */
    public function testEscapedTextOfDomNodeIsNoMarkup(string $class)
    {
        $texts = ['a < b', '&lt;b&gt;x', '&lt;/div&gt;x', '&amp;lt;b&amp;gt;x', '%3Cb%3Ex', '%26lt;b%26gt;x'];
        if ($class === Html5DomParser::class) {
            $texts = \array_merge($texts, ['<b>x</b>', 'a <b', '</div>x', '<!--x-->']);
        }

        foreach ($texts as $text) {
            $dom = new $class('<div><p>z</p></div>');
            $dom->findOne('p')->getNode()->textContent = $text;

            foreach ([false, true] as $multiDecode) {
                $newDom = new $class($dom->html($multiDecode));
                static::assertCount(1, $newDom->findOne('div')->getNode()->childNodes, $text);
                static::assertSame('p', $newDom->findOne('div')->getNode()->firstChild->nodeName, $text);
                static::assertCount(0, $newDom->find('b'), $text);
                static::assertCount(1, $newDom->findOne('p')->getNode()->childNodes, $text);
                static::assertSame(\XML_TEXT_NODE, $newDom->findOne('p')->getNode()->firstChild->nodeType, $text);
            }

            static::assertStringNotContainsStringIgnoringCase('<b', $dom->findOne('p')->innerhtml);
            static::assertSame($text, $dom->findOne('p')->text());
        }
    }

    /**
     * "voku/html-min" writes its placeholders in this way and replaces them in the output.
     */
    public function testMarkupThatIsWrittenToTheDomNode()
    {
        $dom = new HtmlDomParser('<div><code>x</code></div>');
        $dom->findOne('code')->getNode()->nodeValue = '<my-placeholder data-id="1"></my-placeholder>';

        $expected = '<code><my-placeholder data-id="1"></my-placeholder></code>';
        static::assertSame('<div>' . $expected . '</div>', $dom->html());
        static::assertSame('<div>' . $expected . '</div>', $dom->html(true));
        static::assertSame($expected, $dom->findOne('div')->innerhtml);

        $dom = new HtmlDomParser('<div><script type="text/html"><code>x</code></script></div>');
        $dom->findOne('code')->getNode()->nodeValue = '<my-placeholder data-id="1"></my-placeholder>';
        static::assertSame('<div><script type="text/html">' . $expected . '</script></div>', $dom->html());
    }

    public function testNonAsciiCharactersOfTheSourceAreNotEncoded()
    {
        $contents = [
            '<!-- ä € 😀 -->',
            '<script>a("ä € 😀 &auml; &lt; %C3%A4");</script>',
            '<style>a:after { content: "ä € 😀"; }</style>',
            '<script type="text/html"><p title="ä">€ <%= "😀" %></p></script>',
            '<iframe>ä € 😀</iframe>',
            '<p title="ä € 😀"><a href="/ä?€=😀">ä € 😀 &auml;</a></p>',
            '<svg><title>ä <b>€</b> 😀</title></svg>',
        ];
        foreach ($contents as $content) {
            $html = "<!DOCTYPE html>\n" . '<html><head><title>ä</title></head><body>' . $content . '</body></html>';
            foreach ([$html, '<div>' . $content . '</div>'] as $source) {
                $dom = new HtmlDomParser($source);
                static::assertSame($source, $dom->html());
                static::assertSame($source, $dom->html(true));
            }

            // an end tag at the start
            static::assertSame($content, (new HtmlDomParser('</b>' . $content))->html());
        }
    }

    public function testCustomElementIsNoRawTextElement()
    {
        foreach (['script-x', 'style-guide', 'iframe-x', 'title-bar', 'math-field'] as $tag) {
            $html = '<div><' . $tag . '><a href="/ä b?a=1&amp;b=2" title=\'"q"\'>x &lt; y</a></' . $tag . '></div>';
            static::assertSame($html, (new HtmlDomParser($html))->html());

            $dom = new HtmlDomParser('<div><' . $tag . '>x</' . $tag . '></div>');
            $dom->findOne($tag)->textContent = '<b>';
            static::assertSame('<div><' . $tag . '>&lt;b></' . $tag . '></div>', $dom->html());
        }
    }

    public function testCodeOfTemplateScriptKeepsItsWhitespace()
    {
        $code = "\n  <p><%= x %></p>\n  ";
        $html = '<div><script type="text/x-custom-template">' . $code . '</script><script> a(); </script></div>';
        $dom = new HtmlDomParser($html);

        static::assertSame($code, $dom->find('script', 0)->innerhtml);
        static::assertSame($code, $dom->find('script', 0)->innerHtml());
        static::assertSame('a();', $dom->find('script', 1)->innerhtml);
        static::assertSame($html, $dom->html());
    }

    public function testTextOfNewDomNodes()
    {
        $dom = new HtmlDomParser('<div><p title="z">z</p></div>');
        $node = $dom->findOne('p')->getNode();
        $node->appendChild($dom->getDocument()->createTextNode('&lt;b>1&lt;/b>'));
        $node->appendChild($dom->getDocument()->createElement('i'))->appendChild(
            $dom->getDocument()->createTextNode('2 < 3 %3Cb>')
        );
        $node->attributes->getNamedItem('title')->nodeValue = '<b>';

        static::assertSame('<div><p title="<b>">z&lt;b>1&lt;/b><i>2 < 3 %3Cb></i></p></div>', $dom->html());
    }

    public function testCodeOfDomNodeIsNotEscaped()
    {
        $code = 'if (a<b && c>1) { x("&lt;%41"); }';
        foreach (['script', 'style', 'iframe'] as $tag) {
            $dom = new HtmlDomParser('<div><' . $tag . '>z</' . $tag . '></div>');
            $dom->findOne($tag)->getNode()->textContent = $code;

            static::assertSame('<div><' . $tag . '>' . $code . '</' . $tag . '></div>', $dom->html());
            static::assertSame($code, $dom->findOne($tag)->innerhtml);
            static::assertSame($code, $dom->findOne($tag)->text());
        }
    }

    public function testEndTagInText()
    {
        foreach (['textarea', 'title'] as $tag) {
            $dom = new HtmlDomParser('<div><br><' . $tag . '>z</' . $tag . '></div>');
            $dom->findOne($tag)->textContent = 'a</' . $tag . '><i>b</i>';

            static::assertStringContainsString('a&lt;/' . $tag . '>', $dom->html());
            static::assertSame(1, \substr_count($dom->html(), '</' . $tag));
            static::assertSame('a</' . $tag . '><i>b</i>', $dom->findOne($tag)->text());
        }

        // in SVG a "<title>" can have child elements
        $dom = new HtmlDomParser('<svg><br><title>z</title></svg><p>z</p>');
        $dom->findOne('title')->textContent = '<i>b</i>';
        static::assertStringContainsString('<title>&lt;i>b&lt;/i></title>', $dom->html());
    }

    public function testSourceIsNotChanged()
    {
        foreach (
            [
                '<div><br><textarea>a < b <b>x</b> <!-- c --> {% if a < b %}</textarea></div>',
                '<div><br><title>a <b>x</b> &lt;i&gt; &amp;lt;</title></div>',
                '<div><br><iframe><p>a &amp; b</p></iframe></div>',
                '<div><br><!-- &lt;b&gt; "%41" --></div>',
                '<div><br><p title="&lt;b&gt; &quot;%41&quot; &amp;quot;">&lt;b&gt; %41 &amp;lt;</p></div>',
                '<div><br><p title=\'"a"\' data-x="\'b\'">"c" \'d\'</p></div>',
            ] as $html
        ) {
            $dom = new HtmlDomParser($html);

            static::assertSame($html, $dom->html());
            static::assertSame($html, $dom->html(true));
            static::assertSame(\substr($html, 5, -6), $dom->findOne('div')->innerhtml);
        }
    }

    public function testXmlIsStillValid()
    {
        $values = ['x" y="z', 'x" y=\'z', '<b>', '<!--', '&lt;b>', '&quot;x', '%22 y=%22', '%3Cb%3E', '&amp;lt;b>'];
        foreach ($values as $value) {
            $xml = new XmlDomParser('<r><a href="1" title="1">z</a></r>');
            $xml->findOne('//a')->setAttribute('href', $value);
            $xml->findOne('//a')->setAttribute('title', $value);
            $this->assertOnlyXmlElement($xml->xml());

            $xml = new XmlDomParser('<r><a href="1" title="1">z</a></r>');
            $node = $xml->findOne('//a')->getNode();
            $node->setAttribute('href', $value);
            $node->setAttribute('title', $value);
            $node->textContent = $value;
            $this->assertOnlyXmlElement($xml->xml());
            $this->assertOnlyXmlElement($xml->xml(true));
            static::assertSame($value, $xml->findOne('//a')->text());
        }
    }

    /**
     * @param class-string<HtmlDomParser> $class
     */
    private function assertOnlyAttribute(string $class, string $attribute, string $value, HtmlDomParser $dom)
    {
        foreach ([$dom->html(), $dom->html(true), $dom->findOne('a')->outerhtml, $dom->findOne('div')->innerhtml] as $html) {
            $link = (new $class($html))->findOne('a');

            static::assertSame([$attribute], \array_keys((array) $link->getAllAttributes()), $value . ' => ' . $html);
            static::assertSame('z', $link->text(), $value . ' => ' . $html);
        }
    }

    private function assertOnlyXmlElement(string $xml)
    {
        $document = new \DOMDocument();
        static::assertTrue($document->loadXML($xml), $xml);

        $elements = $document->getElementsByTagName('*');
        static::assertSame(2, $elements->length, $xml);
        static::assertSame(2, $elements->item(1)->attributes->length, $xml);
        static::assertCount(1, $elements->item(1)->childNodes, $xml);
    }
}
