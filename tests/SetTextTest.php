<?php

declare(strict_types=1);

use voku\helper\Html5DomParser;
use voku\helper\HtmlDomParser;
use voku\helper\SimpleHtmlDom;
use voku\helper\XmlDomParser;

/**
 * A text that is set via "plaintext", "nodeValue", etc. is text and not HTML.
 *
 * INFO: "voku/portable-utf8" (optional) decodes entities more than once, so the CI runs these tests
 *       also with this package.
 *
 * @internal
 */
final class SetTextTest extends \PHPUnit\Framework\TestCase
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
     * @return array<string, array{0: string}>
     */
    public function propertyProvider(): array
    {
        return [
            'plaintext'   => ['plaintext'],
            'nodeValue'   => ['nodeValue'],
            'textContent' => ['textContent'],
        ];
    }

    /**
     * @dataProvider parserProvider
     */
    public function testTextIsNoMarkup(string $class)
    {
        $texts = [
            '<b>x</b>',
            'a <b',
            '<!--x-->',
            '</div>x',
            '<?x?>',
            '&lt;b&gt;x',
            '&amp;lt;b&amp;gt;x',
            '&#60;b&#62;x',
            '%3Cb%3Ex',
            '%253Cb%253Ex',
            'a && b < c 100%25 &euro; "d" \'e\'',
            'https://domain.tld/?a[]=1&b=%3C <b> | x+y@domain.tld <% x %>',
        ];
        foreach ($texts as $text) {
            foreach ($this->propertyProvider() as [$property]) {
                // PHP parses the entities of a "nodeValue", and "Html5DomParser" does not change that
                if ($class === Html5DomParser::class && $property === 'nodeValue') {
                    continue;
                }

                $dom = new $class('<div><p title="y">x</p></div>');
                $element = $dom->findOne('p');
                $element->{$property} = $text;

                $message = $property . ': ' . $text;
                static::assertSame($text, $element->{$property}, $message);
                static::assertSame($text, $element->text(), $message);
                static::assertSame($text, $dom->findOne('div')->text(), $message);
                static::assertSame($text, $dom->text(), $message);

                // there is no new element, comment, etc. and the text is still the same
                foreach ([$dom->html(), $dom->findOne('div')->html(), $dom->xml()] as $html) {
                    $copy = new $class($html);
                    $tags = [];
                    foreach ($copy->getDocument()->getElementsByTagName('*') as $node) {
                        $tags[] = $node->nodeName;
                    }

                    static::assertSame(
                        $property === 'plaintext' ? ['div'] : ['div', 'p'],
                        \array_values(\array_diff($tags, ['html', 'head', 'body'])),
                        $message . ' => ' . $html
                    );
                    static::assertCount(0, $copy->find('comment'), $message . ' => ' . $html);
                }
            }
        }
    }

    /**
     * @dataProvider propertyProvider
     */
    public function testOnlyTheLessThanSignOfATagIsEscaped(string $property)
    {
        $texts = [
            '<b>x</b>'     => '&lt;b>x&lt;/b>',
            'a < b && c'   => 'a < b && c',
            '&lt;b&gt;x'   => '&lt;b&gt;x',
            '&amp;lt;b'    => '&amp;lt;b',
            'a &amp; b'    => 'a &amp; b',
            '5 &euro; 5 €' => '5 &euro; 5 €',
            '%3Cb%3E 5%'   => '%3Cb%3E 5%',
            '<% x %>'      => '&lt;% x %>',
        ];
        foreach ($texts as $text => $expected) {
            $expected = $property === 'plaintext' ? $expected : '<p>' . $expected . '</p>';

            $dom = new HtmlDomParser('<div><p>x</p></div>');
            $dom->findOne('p')->{$property} = $text;
            static::assertSame('<div>' . $expected . '</div>', $dom->html());
            static::assertSame('<div>' . $expected . '</div>', $dom->html(true));
            static::assertSame('<div>' . $expected . '</div>', $dom->xml());

            // in XML it always has to be escaped
            $expected = \str_replace('a < b', 'a &lt; b', $expected);
            $dom = new XmlDomParser('<div><p>x</p></div>');
            $dom->findOne('p')->{$property} = $text;
            static::assertSame('<div>' . $expected . '</div>', \trim($dom->xml()));
            static::assertSame('<div>' . $expected . '</div>', \trim($dom->html()));
            static::assertSame($text, $dom->text());
            static::assertSame($text, $dom->findOne('div')->text());
        }
    }

    /**
     * @dataProvider parserProvider
     */
    public function testCopyTheTextOfAnotherElement(string $class)
    {
        foreach (['Tom &amp; Jerry', '&lt;b&gt;x', '&amp;lt;b', '100%25 &euro;', 'a &#60;b&#62;'] as $html) {
            $dom = new $class('<div><p>' . $html . '</p><i>x</i></div>');
            $dom->findOne('i')->textContent = $dom->findOne('p')->plaintext;

            static::assertSame($dom->findOne('p')->innerhtml, $dom->findOne('i')->innerhtml);
        }

        foreach (['Tom &amp; Jerry', '&lt;b&gt;x', '&amp;lt;b'] as $xml) {
            $dom = new XmlDomParser('<r><p>' . $xml . '</p><i>x</i></r>');
            $dom->findOne('i')->nodeValue = $dom->findOne('p')->nodeValue;

            static::assertSame('<r><p>' . $xml . '</p><i>' . $xml . '</i></r>', \trim($dom->xml()));
        }
    }

    /**
     * @dataProvider parserProvider
     */
    public function testTextarea(string $class)
    {
        $dom = new $class('<form><textarea>5% &lt;b&gt;</textarea></form>');
        $textarea = $dom->findOne('textarea');
        static::assertSame($textarea->text(), $textarea->val());

        $textarea->val('</textarea><b>5% x');
        static::assertSame('</textarea><b>5% x', $textarea->val());
        static::assertSame('<form><textarea>&lt;/textarea>&lt;b>5% x</textarea></form>', $dom->html());

        $dom = new XmlDomParser('<form><textarea>5% &lt;b&gt;</textarea></form>');
        $textarea = $dom->findOne('textarea');
        static::assertSame('5% &lt;b&gt;', $textarea->val());

        $textarea->val('</textarea><b>5% x');
        static::assertSame('</textarea><b>5% x', $textarea->val());
        static::assertSame('<form><textarea>&lt;/textarea>&lt;b>5% x</textarea></form>', \trim($dom->xml()));
    }

    /**
     * @dataProvider parserProvider
     */
    public function testRawTextIsNotEscaped(string $class)
    {
        $code = 'if (a < b || c > 1) { x("<i>%3C</i>"); }';

        foreach (['script', 'style'] as $tag) {
            $dom = new $class('<div><' . $tag . '>x</' . $tag . '></div>');
            $expected = '<div><' . $tag . '>' . $code . '</' . $tag . '></div>';

            $dom->findOne($tag)->textContent = $code;
            static::assertSame($expected, $dom->html());
            static::assertSame($code, $dom->findOne($tag)->textContent);

            // the text node instead of the element
            $dom->findOne($tag)->firstChild()->plaintext = $code;
            static::assertSame($expected, $dom->html());
        }

        $dom = new $class('<div><!--x--></div>');
        $dom->findOne('comment')->nodeValue = $code . ' &lt;';
        static::assertSame('<div><!--' . $code . ' &lt;--></div>', $dom->html());
    }

    public function testTemplateScript()
    {
        $dom = new HtmlDomParser('<div><script type="text/html"><p>x</p></script></div>');
        $dom->findOne('[type]')->textContent = '<p>{{ x }}</p>';

        static::assertSame('<div><script type="text/html"><p>{{ x }}</p></script></div>', $dom->html());

        // but an element of the template contains ordinary text
        $dom = new HtmlDomParser('<div><script type="text/html"><p>x</p></script></div>');
        $dom->findOne('p')->textContent = '<b>';
        static::assertSame('<div><script type="text/html"><p>&lt;b></p></script></div>', $dom->html());
    }

    public function testNodeWithoutElement()
    {
        $dom = new HtmlDomParser('<div title="x">x</div>');
        $dom->findOne('div')->firstChild()->data = '<b> &lt;';
        static::assertSame('<div title="x">&lt;b> &lt;</div>', $dom->html());

        $attribute = new SimpleHtmlDom($dom->findOne('div')->getNode()->attributes->item(0));
        $attribute->nodeValue = '<b> & %3C';
        static::assertSame('<b> & %3C', $dom->findOne('div')->getAttribute('title'));
        static::assertSame('<div title="<b> & %3C">&lt;b> &lt;</div>', $dom->html());

        $document = new \DOMDocument();
        $document->loadXML('<div><p>x</p></div>');
        $element = new SimpleHtmlDom($document->documentElement->firstChild);
        $element->nodeValue = '<b>';
        static::assertSame('<p>&lt;b></p>', $element->html());
    }

    /**
     * @dataProvider parserProvider
     */
    public function testChangeTheHtmlAfterwards(string $class)
    {
        $dom = new $class('<div><p>x</p></div>');
        $element = $dom->findOne('p');
        $element->textContent = 'a <b';

        // was an exception: "Not valid HTML fragment!"
        $element->innerhtml .= '<i>y</i>';
        static::assertSame('<div><p>a &lt;b<i>y</i></p></div>', $dom->html());
        static::assertSame('<p>a &lt;b<i>y</i></p>', (string) $element);
        static::assertSame('<div><p>a &lt;b<i>y</i></p></div>', (clone $dom)->html());
    }

    public function testXmlCdataAndCallback()
    {
        $dom = new XmlDomParser('<r><a><![CDATA[x]]></a><b>&lt;x</b></r>');
        $dom->findOne('a')->firstChild()->nodeValue = '<i>&amp;</i>';
        static::assertSame('<r><a><![CDATA[<i>&amp;</i>]]></a><b>&lt;x</b></r>', \trim($dom->xml()));

        $texts = [];
        $callback = static function (string $text) use (&$texts): string {
            $texts[] = $text;

            return $text . ' <i>';
        };
        $dom->replaceTextWithCallback($callback);
        static::assertSame(['&lt;x'], $texts);
        static::assertSame('<r><a><![CDATA[<i>&amp;</i>]]></a><b>&lt;x &lt;i></b></r>', \trim($dom->xml()));

        // the text of the first callback is the same text for the next one
        $texts = [];
        $dom->replaceTextWithCallback($callback);
        static::assertSame(['&lt;x <i>'], $texts);
        static::assertSame('<r><a><![CDATA[<i>&amp;</i>]]></a><b>&lt;x &lt;i> &lt;i></b></r>', \trim($dom->xml()));
    }

    /**
     * @dataProvider propertyProvider
     */
    public function testTheTextCanBeFound(string $property)
    {
        foreach ([HtmlDomParser::class => 'a < b', XmlDomParser::class => 'a < b <c>'] as $class => $value) {
            $dom = new $class('<div><p>x</p></div>');
            $dom->findOne('p')->{$property} = $value;
            $text = $dom->findOne('//text()[. = "' . $value . '"]');

            static::assertSame($value, $text->nodeValue);
            static::assertSame(\strlen($value), $text->length);
        }

        $dom = new HtmlDomParser('<div title="x">x</div>');
        $attribute = new SimpleHtmlDom($dom->findOne('div')->getNode()->attributes->item(0));
        $attribute->firstChild()->data = '<b>';
        static::assertSame('<b>', $dom->findOne('div')->getAttribute('title'));
        static::assertSame('<div title="<b>">x</div>', $dom->html());
    }
}
