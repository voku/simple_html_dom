<?php

use PHPUnit\Framework\TestCase;
use voku\helper\HtmlDomParser;

/**
 * @internal
 */
final class PreserveLinksTest extends TestCase
{
    public function testLinkThatIsTheStartOfALongerLink()
    {
        static::assertSame(
            'https://a.b/SHDOM_SQUARE_BRACKET_LEFT1SHDOM_SQUARE_BRACKET_RIGHT https://a.b/SHDOM_SQUARE_BRACKET_LEFT1SHDOM_SQUARE_BRACKET_RIGHT?x=SHDOM_BRACKET_LEFT2SHDOM_BRACKET_RIGHT',
            HtmlDomParser::replaceToPreserveHtmlEntities('https://a.b/[1] https://a.b/[1]?x={2}')
        );

        $html = '<p><a href="https://a.b/[1]">a</a><a href="https://a.b/[1]?x={2}">b</a></p>';
        $dom = new HtmlDomParser($html);

        static::assertSame($html, $dom->html());
        static::assertSame(['https://a.b/[1]', 'https://a.b/[1]?x={2}'], $dom->find('a')->href);
    }

    public function testLessThanBeforeALinkInBrackets()
    {
        static::assertSame(
            'a SHDOM_LESS_THANSHDOM_SQUARE_BRACKET_LEFThttps://a.b/cSHDOM_SQUARE_BRACKET_RIGHT <https://a.b/c [x]',
            HtmlDomParser::replaceToPreserveHtmlEntities('a <[https://a.b/c] <https://a.b/c [x]')
        );
    }

    public function testManyLinks()
    {
        $html = '';
        for ($i = 0; $i < 30000; ++$i) {
            $html .= '<a href="https://example.com/a/' . $i . '?b=[x]">' . $i . '</a>';
        }
        $html = '<div>' . $html . '</div>';

        // about 0.1 seconds, but it was more than a minute with a search for each link in the whole document
        $start = \microtime(true);
        $dom = new HtmlDomParser($html);
        static::assertLessThan(10, \microtime(true) - $start);

        static::assertTrue($dom->html() === $html);
    }
}
