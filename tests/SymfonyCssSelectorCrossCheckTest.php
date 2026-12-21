<?php

use Symfony\Component\CssSelector\CssSelectorConverter;
use Symfony\Component\CssSelector\Exception\ExceptionInterface;
use voku\helper\Html5DomParser;
use voku\helper\HtmlDomParser;

/**
 * The selector tests of symfony/css-selector, run through our parsers.
 *
 * @internal
 */
final class SymfonyCssSelectorCrossCheckTest extends \PHPUnit\Framework\TestCase
{
    private const FIXTURES = __DIR__ . '/fixtures/third-party/symfony-css-selector/';

    /**
     * Selectors with a different result, and why.
     */
    private const KNOWN_DIFFERENCES = [
        HtmlDomParser::class => [
            // entities are kept as they were written, so the value ends with "&eacute;"
            'a[title$="é"]' => [],
        ],
        Html5DomParser::class => [
            // the fixture closes a <p> that <ol> already closed, which creates a second one in HTML5
            'p:only-of-type' => [],
        ],
    ];

    /**
     * @return array<string, array{0: class-string<HtmlDomParser>}>
     */
    public static function parserProvider(): array
    {
        return [
            'HtmlDomParser'  => [HtmlDomParser::class],
            'Html5DomParser' => [Html5DomParser::class],
        ];
    }

    /**
     * @dataProvider parserProvider
     */
    public function testSelectorsFindTheExpectedIds(string $parserClass)
    {
        $dom = $this->load($parserClass, 'ids.html');
        $reference = self::loadReference('ids.html');
        $checked = 0;

        foreach (self::selectors()['ids'] as [$selector, $expectedIds]) {
            \sort($expectedIds);
            $referenceElements = self::findInReference($reference, $selector);
            if ($referenceElements === null || self::ids($referenceElements) !== $expectedIds) {
                continue; // the installed version of symfony/css-selector does not support it
            }

            static::assertSame(
                self::KNOWN_DIFFERENCES[$parserClass][$selector] ?? $expectedIds,
                self::ids($dom->findMulti($selector)),
                $selector
            );
            ++$checked;
        }

        static::assertGreaterThan(100, $checked);
    }

    /**
     * @dataProvider parserProvider
     */
    public function testSelectorsFindTheExpectedNumberOfElements(string $parserClass)
    {
        $body = $this->load($parserClass, 'shakespear.html')->findOne('body');
        $reference = self::loadReference('shakespear.html');
        $checked = 0;

        foreach (self::selectors()['counts'] as [$selector, $expectedCount]) {
            $referenceElements = self::findInReference($reference, $selector);
            if ($referenceElements === null || \count($referenceElements) !== $expectedCount) {
                continue; // the installed version of symfony/css-selector does not support it
            }

            static::assertCount($expectedCount, $body->findMulti($selector), $selector);
            ++$checked;
        }

        static::assertGreaterThan(30, $checked);
    }

    /**
     * @param iterable<\DOMElement|\voku\helper\SimpleHtmlDomInterface> $elements
     *
     * @return string[]
     */
    private static function ids($elements): array
    {
        $ids = [];
        foreach ($elements as $element) {
            $ids[] = $element->hasAttribute('id') ? $element->getAttribute('id') : 'nil';
        }

        \sort($ids);

        return $ids;
    }

    /**
     * @return array{ids: array<int, array{0: string, 1: string[]}>, counts: array<int, array{0: string, 1: int}>}
     */
    private static function selectors(): array
    {
        static $selectors = null;

        if ($selectors === null) {
            $selectors = require_once self::FIXTURES . 'selectors.php';
        }

        return $selectors;
    }

    private static function loadReference(string $file): \DOMXPath
    {
        $document = new \DOMDocument();
        $internalErrors = \libxml_use_internal_errors(true);
        $loaded = $document->loadHTMLFile(self::FIXTURES . $file);
        \libxml_clear_errors();
        \libxml_use_internal_errors($internalErrors);

        static::assertTrue($loaded, 'The reference document could not be loaded.');

        return new \DOMXPath($document);
    }

    /**
     * Use symfony/css-selector without our library.
     *
     * @return \DOMElement[]|null <p>NULL if the installed version does not support the selector.</p>
     */
    private static function findInReference(\DOMXPath $reference, string $selector)
    {
        try {
            $xPath = (new CssSelectorConverter())->toXPath($selector);
        } catch (ExceptionInterface $e) {
            return null;
        }

        // like Symfony's own tests, "ids.html" from the root and "shakespear.html" from <body>
        $isIdFile = $reference->query('//*[@id="outer-div"]')->length > 0;
        $nodes = $reference->query($xPath, $reference->query($isIdFile ? '/html' : '//body')->item(0));

        return $nodes === false ? null : \iterator_to_array($nodes);
    }

    private function load(string $parserClass, string $file): HtmlDomParser
    {
        if ($parserClass === Html5DomParser::class && !Html5DomParser::isHtml5ParserSupported()) {
            static::markTestSkipped('The HTML5 parser needs PHP >= 8.4 with "\Dom\HTMLDocument".');
        }

        return $parserClass::file_get_html(self::FIXTURES . $file);
    }
}
