<?php

declare(strict_types=1);

namespace voku\helper;

/**
 * HTML5 variant of "HtmlDomParser", built on the HTML5 parser that PHP >= 8.4 ships as
 * "\Dom\HTMLDocument".
 *
 * It is a separate class for the same reason PHP put "\Dom\HTMLDocument" next to
 * "\DOMDocument" instead of adding a mode to it: the parsing rules are different, and that
 * difference is visible in the result. Everything else is deliberately identical - the same
 * methods, the same static entry points, the same "\DOMDocument" behind "getDocument()" - so
 * switching means changing the class name and nothing else.
 *
 * ```php
 * $dom = Html5DomParser::str_get_html('<table><tr><td>x</table>');
 * $dom->html(); // '<table><tbody><tr><td>x</td></tr></tbody></table>'
 * ```
 *
 * What the HTML5 parser does differently, all of it on purpose:
 *
 * - it builds the tree a browser builds: implied "tbody", auto-closed "p" / "li" / "td",
 *   recovery from misnested formatting tags, elements moved out of "head" when they may not
 *   be there, tag names in lower case;
 * - it resolves HTML entities to their characters, so "&nbsp;" and "&amp;" come back as
 *   characters instead of staying entities; in "html()", "<" and "&" stay escaped where they
 *   would otherwise become markup;
 * - it detects the encoding from a byte-order mark or a "meta" charset, like a browser;
 * - it always builds a complete document, so "getDocument()->documentElement" is "<html>"
 *   even for a fragment - "html()" and "innerHtml()" still return the fragment;
 * - boolean attributes are serialized as "checked=\"\"" instead of "checked", an artifact of
 *   the XML bridge below.
 *
 * The parser hands out a legacy "\DOMDocument", because that is what this library is built
 * on, so the HTML5 tree has to be carried over. There is no zero-copy handoff: PHP refuses
 * to pass a node of the new DOM implementation to the old one. The tree is therefore
 * serialized as XML and re-parsed, which is cheap because it is already normalized at that
 * point.
 *
 * Choosing this class is a strict parser choice. If the PHP 8.4 HTML5 backend is not
 * available, or the normalized tree still cannot cross the legacy "\DOMDocument" bridge,
 * parsing throws instead of silently switching to libxml. HTML-valid attribute names that XML
 * cannot represent directly are carried through that bridge under collision-safe internal
 * names and restored by the public HTML wrapper / serialization APIs. The raw legacy
 * "\DOMDocument" necessarily retains the internal names because it cannot represent the
 * original HTML-only names itself. The same goes for element names ('<div">' is the element
 * "divU000022" in the legacy DOM, the name the HTML specification defines for that case). Other
 * content XML does not allow (control characters, "--" in comments) is carried over unchanged;
 * only a malformed doctype is dropped. Call "isHtml5ParserSupported()" before selecting this class
 * when an application supports older runtimes, and choose "HtmlDomParser" explicitly when
 * legacy semantics are the desired fallback.
 *
 * @property-read string $outerText
 *                                 <p>Get dom node's outer html (alias for "outerHtml").</p>
 * @property-read string $outerHtml
 *                                 <p>Get dom node's outer html.</p>
 * @property-read string $innerText
 *                                 <p>Get dom node's inner html (alias for "innerHtml").</p>
 * @property-read string $innerHtml
 *                                 <p>Get dom node's inner html.</p>
 * @property-read string $plaintext
 *                                 <p>Get dom node's plain text.</p>
 *
 * @method string outerText()
 *                                 <p>Get dom node's outer html (alias for "outerHtml()").</p>
 * @method string outerHtml()
 *                                 <p>Get dom node's outer html.</p>
 * @method string innerText()
 *                                 <p>Get dom node's inner html (alias for "innerHtml()").</p>
 * @method Html5DomParser load(string $html)
 *                                 <p>Load HTML from string.</p>
 * @method Html5DomParser load_file(string $html)
 *                                 <p>Load HTML from file.</p>
 * @method static Html5DomParser file_get_html($filePath, $libXMLExtraOptions = null)
 *                                 <p>Load HTML from file.</p>
 * @method static Html5DomParser str_get_html($html, $libXMLExtraOptions = null)
 *                                 <p>Load HTML from string.</p>
 */
class Html5DomParser extends HtmlDomParser
{
    /**
     * Placeholder attribute name used while bridging the parsed document, see
     * "parkXmlnsAttributes()".
     *
     * @var string
     */
    private static $domHtmlXmlnsHelper = 'data-simplevokuxmlns';

    /**
     * @var bool
     */
    protected $isDOMDocumentCreatedWithHtml5Parser = false;

    /**
     * @var bool
     */
    protected $entitiesResolvedByParser = true;

    /**
     * Prefix for XML-safe placeholder attributes used by the legacy DOM bridge.
     *
     * @var string
     */
    private static $domHtmlInvalidAttributeHelperPrefix = 'data-simplevokuinvalidattr-';

    /**
     * @var array<string, string>
     *
     */
    private $invalidAttributeNamePublicToDom = [];

    /**
     * @var array<string, string>
     *
     */
    private $invalidAttributeNameDomToPublic = [];

    /**
     * Element names that XML cannot represent, by the coerced name used in the legacy DOM.
     *
     * @var array<string, string>
     */
    private $invalidElementNameDomToPublic = [];

    /**
     * An SVG / MathML "<style>" etc. of the document has child elements. In HTML it is only text.
     *
     * @var bool
     */
    private $hasElementsInRawText = false;

    /**
     * Protect only input that the shared output cleanup would otherwise change or that the
     * XML transport cannot represent directly.
     *
     * Do not run the full libxml protection pass here: protecting ampersands would suppress
     * native HTML5 entity parsing, and moving the legacy pass before backend selection breaks
     * the existing special-script preprocessing order.
     *
     * @param string $html
     *
     * @return string
     */
    private static function protectHtml5BridgeSensitiveInput(string $html): string
    {
        $search = [];
        $replace = [];

        foreach (self::$domReplaceHelper['orig'] as $index => $original) {
            if ($original !== '%' && $original !== '<html ⚡') {
                continue;
            }

            $search[] = $original;
            $replace[] = self::$domReplaceHelper['tmp'][$index];
        }

        return \str_replace($search, $replace, self::protectLessThanBeforeSymbols($html, ['%']));
    }

    /**
     * Check if the HTML5 parser of PHP >= 8.4 can be used on this runtime.
     *
     * Callers supporting older PHP versions can use this capability check to choose
     * "HtmlDomParser" explicitly. This class itself never silently changes parser backends.
     *
     * @return bool
     */
    public static function isHtml5ParserSupported(): bool
    {
        return \PHP_VERSION_ID >= 80400
               &&
               \class_exists('Dom\HTMLDocument')
               &&
               \defined('Dom\HTML_NO_DEFAULT_NS');
    }

    /**
     * {@inheritdoc}
     */
    public function mapPublicAttributeNameToDom(string $name): string
    {
        return $this->invalidAttributeNamePublicToDom[$name] ?? $name;
    }

    /**
     * {@inheritdoc}
     */
    public function mapPublicAttributeNameToDomForWrite(string $name): string
    {
        $mappedName = $this->mapPublicAttributeNameToDom($name);
        if ($mappedName !== $name) {
            return $mappedName;
        }

        if (
            self::isXmlAttributeNameTransportSafe($name)
            &&
            !isset($this->invalidAttributeNameDomToPublic[$name])
        ) {
            return $name;
        }

        $helper = $this->createInvalidAttributeHelperNameForLegacyDocument($name);
        $this->registerInvalidAttributeName($name, $helper);

        return $helper;
    }

    /**
     * {@inheritdoc}
     */
    public function mapDomAttributeNameToPublic(string $name): string
    {
        return $this->invalidAttributeNameDomToPublic[$name] ?? $name;
    }

    /**
     * Restore HTML-only attribute and element names after the legacy DOM serializer emitted their
     * XML-safe placeholders.
     *
     * @param string $content
     * @param bool   $multiDecodeNewHtmlEntity
     * @param bool   $putBrokenReplacedBack
     *
     * @return string
     */
    public function fixHtmlOutput(
        string $content,
        bool $multiDecodeNewHtmlEntity = false,
        bool $putBrokenReplacedBack = true
    ): string {
        $content = parent::fixHtmlOutput($content, $multiDecodeNewHtmlEntity, $putBrokenReplacedBack);

        $content = $this->restorePublicAttributeNamesInHtml($content);

        // the name of an attribute can be a placeholder for broken HTML
        return $putBrokenReplacedBack ? self::restorePlaceholders($content) : $content;
    }

    /**
     * {@inheritdoc}
     */
    public function restorePublicAttributeNamesInHtml(string $html): string
    {
        if ($this->invalidAttributeNameDomToPublic === [] && $this->invalidElementNameDomToPublic === []) {
            return $html;
        }

        // Only names in real tags: a comment, a script or an attribute value may mention them.
        $restored = \preg_replace_callback(
            '~<!--(?:[^-]++|-(?!->))*+(?:-->|\z)'
            . '|(<(' . \implode('|', self::RAW_TEXT_ELEMENTS) . ')\b' . self::TAG_REST_PATTERN . ')((?:[^<]++|<(?!/\2\b))*+)'
            . '|</?[a-z]' . self::TAG_REST_PATTERN . '~i',
            function (array $matches): string {
                if (isset($matches[1])) {
                    return $this->restoreInvalidNamesInTag($matches[1])
                        . ($this->hasElementsInRawText ? $this->restoreInvalidNamesInMarkup($matches[3]) : $matches[3]);
                }

                return \strpos($matches[0], '<!--') === 0 ? $matches[0] : $this->restoreInvalidNamesInTag($matches[0]);
            },
            $html
        );

        return $restored ?? $html;
    }

    /**
     * @param string $html <p>The content of an SVG / MathML "<style>" etc.</p>
     *
     * @return string
     */
    private function restoreInvalidNamesInMarkup(string $html): string
    {
        $restored = \preg_replace_callback(
            '~<!--(?:[^-]++|-(?!->))*+(?:-->|\z)(*SKIP)(*F)|</?[a-z]' . self::TAG_REST_PATTERN . '~i',
            function (array $matches): string {
                return $this->restoreInvalidNamesInTag($matches[0]);
            },
            $html
        );

        return $restored ?? $html;
    }

    /**
     * @param string $tag <p>A single start or end tag.</p>
     *
     * @return string
     */
    private function restoreInvalidNamesInTag(string $tag): string
    {
        foreach ($this->invalidAttributeNameDomToPublic as $helper => $publicName) {
            if (\stripos($tag, $helper) === false) {
                continue;
            }

            $tag = (string) \preg_replace_callback(
                '/(?:"[^"]*"|\'[^\']*\')(*SKIP)(*F)|(?<=\s)' . \preg_quote($helper, '/') . '(?=\s*=)/i',
                static function () use ($publicName): string {
                    return $publicName;
                },
                $tag
            );
        }

        if ($this->invalidElementNameDomToPublic === []) {
            return $tag;
        }

        return (string) \preg_replace_callback(
            '~^(</?)([^\s/>]+)~',
            function (array $matches): string {
                return $matches[1] . ($this->invalidElementNameDomToPublic[$matches[2]] ?? $matches[2]);
            },
            $tag
        );
    }

    /**
     * Check if the current document was built by the HTML5 parser.
     *
     * @return bool
     */
    public function getIsDOMDocumentCreatedWithHtml5Parser(): bool
    {
        return $this->isDOMDocumentCreatedWithHtml5Parser;
    }

    /**
     * Parse a mutation string as an HTML5 fragment in the supplied element context and bridge
     * the resulting nodes into the legacy DOMDocument used by this library.
     *
     * @param \DOMElement  $contextNode
     * @param string       $html
     * @param \DOMDocument $targetDocument
     *
     * @throws \RuntimeException
     *
     * @return \DOMDocumentFragment|null
     */
    public function createHtmlFragmentForContext(
        \DOMElement $contextNode,
        string $html,
        \DOMDocument $targetDocument
    ): ?\DOMDocumentFragment {
        if (!static::isHtml5ParserSupported()) {
            throw new \RuntimeException(
                'Html5DomParser requires PHP >= 8.4 with "\\\\Dom\\\\HTMLDocument" and "\\\\Dom\\\\HTML_NO_DEFAULT_NS".'
            );
        }

        if (!$this->supportsHtml5MutationContext($contextNode)) {
            return null;
        }

        [$xml, $xmlnsHelper, $token] = $this->serializeHtml5Fragment($contextNode, $html);

        return $this->bridgeHtml5Fragment($xml, $xmlnsHelper, $token, $targetDocument);
    }

    /**
     * Keep contexts with known legacy-bridge side effects on the proven mutation path.
     */
    private function supportsHtml5MutationContext(\DOMElement $contextNode): bool
    {
        $tagName = \strtolower($contextNode->tagName);
        if ($tagName === 'head' || $tagName === 'html' || $tagName === 'template') {
            return false;
        }

        return $contextNode->namespaceURI === null || $contextNode->namespaceURI === '';
    }

    /**
     * Parse through Dom\\Element::innerHTML and serialize the resulting fragment as XML.
     *
     * @param \DOMElement $contextNode
     * @param string      $html
     *
     * @return array{0: string, 1: string|null, 2: string} <p>The XML, the placeholder of "xmlns"
     *                                                     and the marker of parked characters.</p>
     */
    private function serializeHtml5Fragment(\DOMElement $contextNode, string $html): array
    {
        /** @phpstan-ignore class.notFound (PHP >= 8.4 only, guarded by isHtml5ParserSupported()) */
        $html5Document = \Dom\HTMLDocument::createEmpty($this->getEncoding());
        /** @phpstan-ignore method.notFound (Dom\\HTMLDocument of PHP >= 8.4) */
        $context = $html5Document->createElement($contextNode->tagName);
        /** @phpstan-ignore method.notFound (Dom\\HTMLDocument of PHP >= 8.4) */
        $html5Document->appendChild($context);

        /** @phpstan-ignore property.notFound (Dom\\Element::innerHTML of PHP >= 8.4) */
        $context->innerHTML = $html;

        // the parsed content counts too, an entity may resolve to a part of the marker
        /** @phpstan-ignore property.notFound (Dom\\Element::innerHTML of PHP >= 8.4) */
        $token = self::createBridgeToken($html . $context->innerHTML);

        $xmlnsHelper = \stripos($html, 'xmlns') !== false
            ? $this->parkXmlnsAttributes($html5Document)
            : null;

        if (\stripos($html, 'xlink:') !== false) {
            $this->removeXlinkNamespace($html5Document);
        }

        $this->protectForeignRawText($html5Document, $html);

        $this->parkXmlInvalidContent($html5Document, $token);

        // HTML inside of SVG / MathML must not inherit that namespace, see "bridgeHtml5Fragment()"
        $htmlNamespace = \preg_match('~<(?:svg|math)\b~i', $html) === 1 ? ' xmlns=""' : '';
        $xml = '';
        foreach ($context->childNodes as $childNode) {
            /** @phpstan-ignore method.notFound (Dom\\HTMLDocument::saveXml() of PHP >= 8.4) */
            $serialized = $html5Document->saveXml($childNode);
            if ($serialized === false) {
                throw new \RuntimeException(
                    'Html5DomParser could not serialize an HTML5 fragment for the DOMDocument bridge.'
                );
            }

            // innerHTML has no HTML_NO_DEFAULT_NS option. Strip only the namespace PHP adds
            // for ordinary HTML elements; foreign namespaces remain intact.
            $xml .= \preg_replace(
                '~(<[^\s<>/]++) xmlns="http://www\.w3\.org/1999/xhtml"~',
                '$1' . $htmlNamespace,
                $serialized
            );
        }

        return [$xml, $xmlnsHelper, $token];
    }

    /**
     * Rebuild a serialized HTML5 fragment as nodes owned by the target legacy DOMDocument.
     *
     * @param string       $xml
     * @param string|null  $xmlnsHelper
     * @param string       $token
     * @param \DOMDocument $targetDocument
     *
     * @return \DOMDocumentFragment
     */
    private function bridgeHtml5Fragment(
        string $xml,
        ?string $xmlnsHelper,
        string $token,
        \DOMDocument $targetDocument
    ): \DOMDocumentFragment {
        $detail = '';
        $bridgeDocument = $this->loadBridgeXml(
            '<simplevokuhtmlfragment>' . $xml . '</simplevokuhtmlfragment>',
            $detail
        );

        if ($bridgeDocument === null) {
            throw new \RuntimeException(
                'Html5DomParser could not bridge the normalized HTML5 fragment into DOMDocument.' . $detail
            );
        }

        self::restoreXmlInvalidCharacters($bridgeDocument, $token);

        if (\strpos($xml, ' xmlns=""') !== false) {
            // the declaration did its job, and it is not part of the source
            $elements = (new \DOMXPath($bridgeDocument))->query(
                '//*[namespace-uri() = "" and (namespace-uri(..) != "" or parent::simplevokuhtmlfragment)]'
            );
            foreach ($elements === false ? [] : $elements as $element) {
                if ($element instanceof \DOMElement) {
                    $element->removeAttribute('xmlns');
                }
            }
        }

        if ($xmlnsHelper !== null) {
            $this->restoreXmlnsAttributes($bridgeDocument, $xmlnsHelper);
        }

        $fragment = $targetDocument->createDocumentFragment();
        $root = $bridgeDocument->documentElement;
        if (!$root instanceof \DOMElement) {
            return $fragment;
        }

        foreach ($root->childNodes as $childNode) {
            $fragment->appendChild($targetDocument->importNode($childNode, true));
        }

        return $fragment;
    }

    /**
     * Parse the prepared HTML with the HTML5 parser.
     *
     * "keepBrokenHtml" works on top of this: that repair replaced the broken fragments with
     * text placeholders before this point and puts them back after serialization, and the
     * HTML5 parser carries text through. Where text may not be - inside a table, inside the
     * head - HTML5 tree construction moves such a placeholder where a browser would move it,
     * so a preserved fragment can come back in a different position than "HtmlDomParser"
     * returns it. The fragment itself is never lost.
     *
     * @param string $html
     *
     * @throws \RuntimeException <p>If the HTML5 parser is unavailable or its normalized tree
     *                           cannot cross the legacy DOMDocument bridge.</p>
     *
     * @return \DOMDocument
     */
    protected function createDOMDocumentFromPreparedHtml(string $html)
    {
        $this->isDOMDocumentCreatedWithHtml5Parser = false;
        $this->invalidAttributeNamePublicToDom = [];
        $this->invalidAttributeNameDomToPublic = [];
        $this->invalidElementNameDomToPublic = [];
        $this->hasElementsInRawText = false;

        if (!static::isHtml5ParserSupported()) {
            throw new \RuntimeException(
                'Html5DomParser requires PHP >= 8.4 with "\\Dom\\HTMLDocument" and "\\Dom\\HTML_NO_DEFAULT_NS".'
            );
        }

        $html = self::protectHtml5BridgeSensitiveInput($html);

        $document = $this->createDOMDocumentViaHtml5Parser($html);
        $this->isDOMDocumentCreatedWithHtml5Parser = true;

        return $document;
    }

    /**
     * Serialize a document whose input had no <html> wrapper.
     *
     * The HTML5 parser always builds a complete document, so a comment that was written
     * before or after the markup ends up as a sibling of the <html> element instead of a
     * node inside it. Serializing only the document element - what the libxml parser needs -
     * would drop those comments, and serializing the whole document would let the HTML
     * serializer re-encode the output for a <meta> charset that only exists because the
     * fragment was placed in a generated <head>.
     *
     * @return string
     */
    protected function serializeDocumentWithoutHtmlWrapper(): string
    {
        if (!$this->isDOMDocumentCreatedWithHtml5Parser) {
            return parent::serializeDocumentWithoutHtmlWrapper();
        }

        $content = '';

        foreach ($this->document->childNodes as $childNode) {
            if ($childNode === $this->document->documentElement) {
                $content .= (string) $this->document->saveHTML($childNode);

                continue;
            }

            if ($childNode instanceof \DOMComment) {
                $content .= $this->serializeNode($childNode);
            }
        }

        return $content;
    }

    /**
     * Parse with "\Dom\HTMLDocument" and bridge the result into a legacy "\DOMDocument".
     *
     * The bridge is a serialize + parse round-trip on purpose: "\Dom\HTMLDocument" and
     * "\DOMDocument" are separate implementations on top of the same libxml document, and
     * PHP refuses to hand a node of the new implementation to the old one (and the other
     * way around), so there is no zero-copy handoff to use instead. XML is used as the
     * transport because the tree is already HTML5-normalized at that point, so the XML
     * parser only has to rebuild it, while re-parsing it as HTML would hand the tree back
     * to the very parser this method exists to use.
     *
     * "\Dom\HTML_NO_DEFAULT_NS" keeps the elements out of the XHTML namespace, so the
     * resulting document matches what the libxml parser produces and the generated XPath
     * queries of this library keep working without namespace handling.
     *
     * The caller checks "isHtml5ParserSupported()", so this method is only reached on a
     * runtime that has the parser.
     *
     * @param string $html
     *
     * @throws \RuntimeException <p>If the normalized HTML5 tree cannot be represented by
     *                           the legacy DOMDocument bridge.</p>
     *
     * @return \DOMDocument
     */
    private function createDOMDocumentViaHtml5Parser(string $html)
    {
        // INFO: the HTML5 parser detects the encoding the way the specification does - from a
        //          byte-order mark or a <meta> charset - which is the browser behavior this
        //          parser is used for. Only a parser that was configured for a specific
        //          encoding overrules that detection.
        $encoding = $this->getEncoding();
        $overrideEncoding = \strcasecmp($encoding, 'UTF-8') === 0 ? null : $encoding;

        /** @phpstan-ignore class.notFound (PHP >= 8.4 only, guarded by isHtml5ParserSupported()) */
        $html5Document = \Dom\HTMLDocument::createFromString(
            $html,
            /** @phpstan-ignore constant.notFound (PHP >= 8.4 only, guarded by isHtml5ParserSupported()) */
            \LIBXML_NOERROR | \Dom\HTML_NO_DEFAULT_NS,
            $overrideEncoding
        );

        // INFO: the content is already decoded, so the XML transport is always UTF-8. In the charset
        //          of the page it fails if the system can read, but not write that charset, e.g.
        //          "EUC-KR" on Alpine Linux.
        $html5Document->charset = 'UTF-8';

        // INFO: the checks below search the source for names. In UTF-16 and ISO-2022-JP there can be
        //          other bytes between the letters, so they need the decoded content instead.
        /** @phpstan-ignore method.notFound (\Dom\HTMLDocument of PHP >= 8.4) */
        $source = \strpbrk($html, "\0\x1B") === false ? $html : (string) $html5Document->saveHtml();

        // INFO: in HTML an "xmlns" attribute is just an attribute, but the XML transport
        //          used below would turn it into a real namespace declaration and every
        //          generated XPath query of this library would stop matching. It is
        //          parked under a placeholder name and restored after the transport.
        $xmlnsHelper = \stripos($source, 'xmlns') !== false
            ? $this->parkXmlnsAttributes($html5Document)
            : null;

        if (\stripos($source, 'xlink:') !== false) {
            $this->removeXlinkNamespace($html5Document);
        }

        $this->protectForeignRawText($html5Document, $source);

        $xml = $html5Document->saveXml();

        if ($xml === false || $xml === '') {
            throw new \RuntimeException('Html5DomParser could not serialize the normalized HTML5 document for the DOMDocument bridge.');
        }

        $detail = '';
        $hasCarriageReturn = $source === $html
            ? self::hasCarriageReturnReference($html)
            : \strpos($source, "\r") !== false;
        $document = $hasCarriageReturn ? null : $this->loadBridgeXml($xml, $detail);

        if ($document === null) {
            $token = self::createBridgeToken($html . $xml);
            $this->parkXmlInvalidContent($html5Document, $token);

            $xml = $this->serializeWithoutInvalidDoctype($html5Document);

            if ($xml === '') {
                throw new \RuntimeException('Html5DomParser could not serialize the normalized HTML5 document after parking XML-invalid content.');
            }

            $document = $this->loadBridgeXml($xml, $detail);
            if ($document !== null) {
                self::restoreXmlInvalidCharacters($document, $token);
            }
        }

        if ($document === null) {
            throw new \RuntimeException('Html5DomParser could not bridge the normalized HTML5 document into DOMDocument.' . $detail);
        }

        if ($xmlnsHelper !== null) {
            $this->restoreXmlnsAttributes($document, $xmlnsHelper);
        }

        $document->encoding = $this->getEncoding();

        return $document;
    }

    /**
     * Load the XML transport into a legacy "\DOMDocument".
     *
     * "LIBXML_PARSEHUGE" lifts libxml's nesting and text-size limits. They protect against
     * hostile XML (entity expansion), but this XML was just generated by the HTML5 parser,
     * which has no such limits and declares no entities.
     *
     * @param string $xml
     * @param string $detail <p>Filled with the parser message when loading fails.</p>
     *
     * @return \DOMDocument|null
     */
    private function loadBridgeXml(string $xml, string &$detail)
    {
        $document = new \DOMDocument('1.0', $this->getEncoding());
        $document->preserveWhiteSpace = true;
        $document->formatOutput = false;

        $internalErrors = \libxml_use_internal_errors(true);
        \libxml_clear_errors();

        $loaded = $document->loadXML($xml, \LIBXML_NONET | \LIBXML_PARSEHUGE);
        $lastError = \libxml_get_last_error();

        \libxml_clear_errors();
        \libxml_use_internal_errors($internalErrors);

        if ($loaded === false) {
            $detail = $lastError instanceof \LibXMLError ? ' ' . \trim($lastError->message) : '';

            return null;
        }

        return $document;
    }

    /**
     * An XML parser reads a raw carriage return as a line feed. The HTML5 parser already
     * normalized the ones in the source, so only a character reference can still create one.
     *
     * @param string $html
     *
     * @return bool
     */
    private static function hasCarriageReturnReference(string $html): bool
    {
        return \strpos($html, '&#') !== false
               &&
               \preg_match('/&#(?:0*13(?!\d)|x0*d(?![0-9a-f]))/i', $html) === 1;
    }

    /**
     * Create a marker for parked characters that does not occur in the content itself.
     *
     * @param string $content
     *
     * @return string
     */
    private static function createBridgeToken(string $content): string
    {
        $token = 'simplevokuchar';
        while (\strpos($content, $token) !== false) {
            // not a counter: the content could contain all of the first numbers
            $token = 'simplevokuchar' . \hash('sha256', $token . $content) . 'x';
        }

        return $token;
    }

    /**
     * Rewrite everything HTML5 allows but XML 1.0 cannot represent, so that the document can
     * cross the legacy bridge: attribute names, element names, control characters and comments
     * with a double hyphen.
     *
     * For whole documents this only runs after the first bridge attempt failed, so ordinary
     * documents pay no additional traversal cost.
     *
     * @param object $html5Document <p>A "\Dom\HTMLDocument" of PHP >= 8.4.</p>
     * @param string $token         <p>The marker of parked characters.</p>
     *
     * @return void
     */
    private function parkXmlInvalidContent($html5Document, string $token)
    {
        $this->parkXmlInvalidAttributeNames($html5Document);

        /** @phpstan-ignore class.notFound, argument.type (PHP >= 8.4 only, guarded by isHtml5ParserSupported()) */
        $xPath = new \Dom\XPath($html5Document);

        // The coerced name is the one the HTML specification defines for this case ("coercing
        // an HTML DOM into an infoset"). HTML element names are lower-cased by the parser, so
        // the upper-case "U" cannot collide with a name from the source.
        /** @phpstan-ignore class.notFound (\Dom\XPath of PHP >= 8.4) */
        foreach (\iterator_to_array($xPath->query('//*')) as $element) {
            /** @phpstan-ignore property.notFound (\Dom\Element of PHP >= 8.4) */
            $name = $element->localName;
            if (self::isXmlAttributeNameTransportSafe($name)) {
                continue;
            }

            $helper = (string) \preg_replace_callback(
                '/[^A-Za-z0-9_.-]/u',
                static function (array $matches): string {
                    return 'U' . \str_pad(\strtoupper(\bin2hex($matches[0])), 6, '0', \STR_PAD_LEFT);
                },
                $name
            );
            $this->invalidElementNameDomToPublic[$helper] = $name;

            /** @phpstan-ignore method.notFound, property.notFound (\Dom\Element of PHP >= 8.4) */
            $element->rename($element->namespaceURI, $helper);
        }

        /** @phpstan-ignore class.notFound (\Dom\XPath of PHP >= 8.4) */
        $this->hasElementsInRawText = $this->hasElementsInRawText || $xPath->evaluate(
            'boolean(//*[local-name() = "' . \implode('" or local-name() = "', self::RAW_TEXT_ELEMENTS) . '"]/*)'
        );

        $park = static function (array $matches) use ($token): string {
            return $token . \bin2hex($matches[0]) . ';';
        };

        /** @phpstan-ignore class.notFound (\Dom\XPath of PHP >= 8.4) */
        foreach ($xPath->query('//text() | //comment() | //@*') as $node) {
            /** @phpstan-ignore property.notFound (\Dom\Node of PHP >= 8.4) */
            $value = (string) $node->nodeValue;
            $pattern = '/[\x{1}-\x{8}\x{B}-\x{1F}\x{FFFE}\x{FFFF}]/u';

            if (
                /** @phpstan-ignore property.notFound (\Dom\Node of PHP >= 8.4) */
                $node->nodeType === \XML_COMMENT_NODE
                &&
                (\strpos($value, '--') !== false || \substr($value, -1) === '-')
            ) {
                $pattern = '/[\x{1}-\x{8}\x{B}-\x{1F}\x{FFFE}\x{FFFF}-]/u';
            }

            $parked = (string) \preg_replace_callback($pattern, $park, $value);
            if ($parked !== $value) {
                /** @phpstan-ignore property.notFound (\Dom\Node of PHP >= 8.4) */
                $node->nodeValue = $parked;
            }
        }
    }

    /**
     * Serialize a document without a doctype that XML refuses, such as "<!DOCTYPE>". It has no
     * influence on the already built tree, so dropping it beats refusing the document.
     *
     * @param object $html5Document <p>A "\Dom\HTMLDocument" of PHP >= 8.4.</p>
     *
     * @return string
     */
    private function serializeWithoutInvalidDoctype($html5Document): string
    {
        /** @phpstan-ignore method.notFound (\Dom\HTMLDocument of PHP >= 8.4) */
        $xml = (string) $html5Document->saveXml();
        /** @phpstan-ignore property.notFound (\Dom\HTMLDocument of PHP >= 8.4) */
        $doctype = $html5Document->doctype;
        if ($doctype === null) {
            return $xml;
        }

        /** @phpstan-ignore method.notFound (\Dom\HTMLDocument of PHP >= 8.4) */
        $doctypeXml = (string) $html5Document->saveXml($doctype);
        $detail = '';
        if ($doctypeXml === '' || $this->loadBridgeXml($doctypeXml . '<x/>', $detail) !== null) {
            return $xml;
        }

        $position = \strpos($xml, $doctypeXml);

        return $position === false ? $xml : \substr_replace($xml, '', $position, \strlen($doctypeXml));
    }

    /**
     * Restore the characters that parkXmlInvalidContent() replaced. The legacy DOM can hold
     * them, it is only the XML syntax that cannot.
     *
     * @param \DOMDocument $document
     * @param string       $token
     *
     * @return void
     */
    private static function restoreXmlInvalidCharacters(\DOMDocument $document, string $token)
    {
        // The value of an attribute is held by text nodes, and those are not on the XPath
        // text() axis. Writing them directly also avoids the entity decoding of "\DOMAttr".
        $nodes = (new \DOMXPath($document))->query(
            \sprintf('//text()[contains(., "%1$s")] | //comment()[contains(., "%1$s")] | //@*[contains(., "%1$s")]', $token)
        );
        if ($nodes === false) {
            return;
        }

        foreach ($nodes as $node) {
            foreach ($node instanceof \DOMAttr ? \iterator_to_array($node->childNodes) : [$node] as $dataNode) {
                if (!$dataNode instanceof \DOMCharacterData) {
                    continue;
                }

                $dataNode->data = (string) \preg_replace_callback(
                    '/' . $token . '((?:[0-9a-f]{2})+);/',
                    static function (array $matches): string {
                        return (string) \hex2bin($matches[1]);
                    },
                    $dataNode->data
                );
            }
        }
    }

    /**
     * Keep the text of "<script>" / "<style>" inside of SVG / MathML escaped.
     *
     * There, these elements are ordinary elements with entities, but the legacy serializer
     * knows them by name only and would write their text without escaping. That turns the text
     * "&lt;img onerror=...&gt;" into an element.
     *
     * @param object $html5Document <p>A "\Dom\HTMLDocument" of PHP >= 8.4.</p>
     * @param string $html          <p>The decoded source.</p>
     *
     * @return void
     */
    private function protectForeignRawText($html5Document, string $html)
    {
        if (
            \preg_match('~<(?:svg|math)\b~i', $html) !== 1
            ||
            \preg_match('~<(?:' . \implode('|', self::RAW_TEXT_ELEMENTS) . ')\b~i', $html) !== 1
        ) {
            return;
        }

        /** @phpstan-ignore class.notFound, argument.type (PHP >= 8.4 only, guarded by isHtml5ParserSupported()) */
        $xPath = new \Dom\XPath($html5Document);
        $visitedRoots = [];

        /** @phpstan-ignore class.notFound (\Dom\XPath of PHP >= 8.4) */
        foreach (\iterator_to_array($xPath->query('//*[local-name() = "svg" or local-name() = "math"]')) as $root) {
            if (isset($visitedRoots[\spl_object_id($root)])) {
                continue;
            }

            // each entry: the element, the namespace of its parent, whether the parent switches back
            // to HTML content, and whether the element is inside of a foreign "<style>" etc.
            $stack = [[$root, 'html', true, false]];
            while ($stack !== []) {
                [$element, $parentNamespace, $isInHtmlContent, $isInForeignRawText] = \array_pop($stack);

                /** @phpstan-ignore property.notFound (\Dom\Element of PHP >= 8.4) */
                $name = $element->localName;
                $namespace = self::getHtml5Namespace($element, $parentNamespace, $isInHtmlContent);
                if ($name === 'svg' || $name === 'math') {
                    $visitedRoots[\spl_object_id($element)] = $element;
                }

                $isRawText = \in_array($name, self::RAW_TEXT_ELEMENTS, true);
                $isInForeignRawText = $isInForeignRawText || ($isRawText && $namespace !== 'html');
                $isHtmlIntegrationPoint = $namespace === 'html' || self::isHtmlIntegrationPoint($element, $namespace);

                /** @phpstan-ignore property.notFound, property.notFound (\Dom\Node of PHP >= 8.4) */
                for ($child = $element->firstChild; $child !== null; $child = $child->nextSibling) {
                    /** @phpstan-ignore property.notFound (\Dom\Node of PHP >= 8.4) */
                    if ($child->nodeType === \XML_ELEMENT_NODE) {
                        $stack[] = [$child, $namespace, $isHtmlIntegrationPoint, $isInForeignRawText];
                    } elseif (
                        // The serializer does not escape the text of child elements either. Only an
                        // HTML "<script>" etc. in there really has raw text.
                        $isInForeignRawText
                        &&
                        !($isRawText && $namespace === 'html')
                        &&
                        /** @phpstan-ignore property.notFound (\Dom\Node of PHP >= 8.4) */
                        $child->nodeType === \XML_TEXT_NODE
                    ) {
                        /** @phpstan-ignore property.notFound, property.notFound (\Dom\Text of PHP >= 8.4) */
                        $child->data = \str_replace(
                            \array_keys(self::$domEscapedTextHelper),
                            \array_values(self::$domEscapedTextHelper),
                            $child->data
                        );
                    }
                }
            }
        }
    }

    /**
     * Get the namespace the HTML5 parser has chosen for an element: "html", "svg" or "math".
     *
     * A document is parsed without namespaces ("\Dom\HTML_NO_DEFAULT_NS"), so this follows the
     * rules of the HTML specification for foreign content. The name of an element or of a single
     * ancestor is not enough: "<desc>" contains HTML in SVG, but not in MathML.
     *
     * @param object $element         <p>A "\Dom\Element" of PHP >= 8.4.</p>
     * @param string $parentNamespace
     * @param bool   $isInHtmlContent <p>The parent contains HTML content.</p>
     *
     * @return string
     */
    private static function getHtml5Namespace($element, string $parentNamespace, bool $isInHtmlContent): string
    {
        /** @phpstan-ignore property.notFound (\Dom\Element of PHP >= 8.4) */
        $namespaceUri = (string) $element->namespaceURI;
        if ($namespaceUri !== '') {
            $namespaces = ['http://www.w3.org/2000/svg' => 'svg', 'http://www.w3.org/1998/Math/MathML' => 'math'];

            return $namespaces[$namespaceUri] ?? 'html';
        }

        /** @phpstan-ignore property.notFound (\Dom\Element of PHP >= 8.4) */
        $name = $element->localName;

        /** @phpstan-ignore property.notFound, property.notFound (\Dom\Element of PHP >= 8.4) */
        $isInAnnotation = $parentNamespace === 'math' && $element->parentNode->localName === 'annotation-xml';

        // these two stay MathML in the text elements of MathML, e.g. in "<mi>"
        $isMathMlOnly = $parentNamespace === 'math' && !$isInAnnotation && ($name === 'mglyph' || $name === 'malignmark');

        if ($isInHtmlContent && !$isMathMlOnly) {
            return $name === 'svg' || $name === 'math' ? $name : 'html';
        }

        return $isInAnnotation && $name === 'svg' ? 'svg' : $parentNamespace;
    }

    /**
     * Check if an SVG / MathML element contains HTML content.
     *
     * @param object $element   <p>A "\Dom\Element" of PHP >= 8.4.</p>
     * @param string $namespace
     *
     * @return bool
     */
    private static function isHtmlIntegrationPoint($element, string $namespace): bool
    {
        /** @phpstan-ignore property.notFound (\Dom\Element of PHP >= 8.4) */
        $name = $element->localName;

        if ($namespace === 'svg') {
            return \in_array($name, ['foreignObject', 'desc', 'title'], true);
        }

        if ($name === 'annotation-xml') {
            /** @phpstan-ignore method.notFound (\Dom\Element of PHP >= 8.4) */
            $encoding = \strtolower((string) $element->getAttribute('encoding'));

            return $encoding === 'text/html' || $encoding === 'application/xhtml+xml';
        }

        return \in_array($name, ['mi', 'mo', 'mn', 'ms', 'mtext'], true);
    }

    /**
     * Turn the namespaced "xlink:*" attributes of inline SVG / MathML into plain attributes.
     *
     * The XML serializer would otherwise add an "xmlns:xlink" declaration that is not part of
     * the source, and the legacy DOM would report the attribute as "href".
     *
     * @param object $html5Document <p>A "\Dom\HTMLDocument" of PHP >= 8.4.</p>
     *
     * @return void
     */
    private function removeXlinkNamespace($html5Document)
    {
        /** @phpstan-ignore class.notFound, argument.type (PHP >= 8.4 only, guarded by isHtml5ParserSupported()) */
        $xPath = new \Dom\XPath($html5Document);

        /** @phpstan-ignore class.notFound (\Dom\XPath of PHP >= 8.4) */
        foreach (\iterator_to_array($xPath->query('//@*[namespace-uri() = "http://www.w3.org/1999/xlink"]')) as $attribute) {
            /** @phpstan-ignore property.notFound (\Dom\Attr of PHP >= 8.4) */
            [$element, $name, $value] = [$attribute->ownerElement, $attribute->name, $attribute->value];
            $element->removeAttributeNode($attribute);
            $element->setAttribute($name, $value);
        }
    }

    /**
     * Park HTML attribute names that cannot survive the XML transport into collision-safe,
     * XML-valid helper attributes.
     *
     * @param object $html5Document <p>A "\\Dom\\HTMLDocument" of PHP >= 8.4.</p>
     *
     * @return void
     */
    private function parkXmlInvalidAttributeNames($html5Document)
    {
        /** @phpstan-ignore class.notFound, argument.type (PHP >= 8.4 only, guarded by isHtml5ParserSupported()) */
        $xPath = new \Dom\XPath($html5Document);
        /** @phpstan-ignore class.notFound (\Dom\XPath of PHP >= 8.4) */
        $elements = $xPath->query('//*');

        foreach ($elements as $element) {
            $attributes = [];

            /** @phpstan-ignore property.notFound (\Dom\Element of PHP >= 8.4) */
            foreach ($element->attributes as $attribute) {
                /** @phpstan-ignore property.notFound, property.notFound, property.notFound (\Dom\Attr of PHP >= 8.4) */
                $attributes[] = [$attribute->name, $attribute->value, $attribute->namespaceURI];
            }

            foreach ($attributes as $attribute) {
                [$name, $value, $namespaceUri] = $attribute;

                if ($namespaceUri !== null && $namespaceUri !== '') {
                    continue;
                }

                if (self::isXmlAttributeNameTransportSafe($name)) {
                    continue;
                }

                $helper = $this->invalidAttributeNamePublicToDom[$name]
                    ?? $this->createInvalidAttributeHelperNameForHtml5Document($html5Document, $name);

                $this->registerInvalidAttributeName($name, $helper);

                /** @phpstan-ignore method.notFound (\Dom\Element of PHP >= 8.4) */
                $element->setAttribute($helper, $value);
                /** @phpstan-ignore method.notFound (\Dom\Element of PHP >= 8.4) */
                $element->removeAttribute($name);
            }
        }
    }

    /**
     * Determine whether an un-namespaced attribute name can be created and round-tripped by
     * the legacy XML DOM used for the bridge.
     *
     * @param string $name
     *
     * @return bool
     */
    private static function isXmlAttributeNameTransportSafe(string $name): bool
    {
        static $cache = [];

        if (isset($cache[$name])) {
            return $cache[$name];
        }

        if (\count($cache) >= 1024) {
            $cache = [];
        }

        $probe = new \DOMDocument('1.0', 'UTF-8');
        $element = $probe->createElement('x');
        $probe->appendChild($element);

        try {
            $element->setAttribute($name, '');
        } catch (\DOMException $e) {
            $cache[$name] = false;

            return false;
        }

        $xml = $probe->saveXML();
        if ($xml === false) {
            $cache[$name] = false;

            return false;
        }

        $internalErrors = \libxml_use_internal_errors(true);
        try {
            \libxml_clear_errors();

            $roundTrip = new \DOMDocument('1.0', 'UTF-8');
            $loaded = $roundTrip->loadXML($xml, \LIBXML_NONET);

            $cache[$name] = $loaded !== false;

            return $cache[$name];
        } finally {
            \libxml_clear_errors();
            \libxml_use_internal_errors($internalErrors);
        }
    }

    /**
     * @param string $publicName
     *
     * @return string
     */
    private function createInvalidAttributeHelperNameForLegacyDocument(string $publicName): string
    {
        $base = self::$domHtmlInvalidAttributeHelperPrefix . \bin2hex($publicName);
        $helper = $base;
        $suffix = 0;
        $xPath = new \DOMXPath($this->document);

        while (true) {
            $nodes = $xPath->query('//*[@' . $helper . ']');
            if (
                !isset($this->invalidAttributeNameDomToPublic[$helper])
                &&
                ($nodes === false || $nodes->length === 0)
            ) {
                return $helper;
            }

            $helper = $base . '-' . ++$suffix;
        }
    }

    /**
     * @param object $html5Document <p>A "\\Dom\\HTMLDocument" of PHP >= 8.4.</p>
     * @param string $publicName
     *
     * @return string
     */
    private function createInvalidAttributeHelperNameForHtml5Document($html5Document, string $publicName): string
    {
        $base = self::$domHtmlInvalidAttributeHelperPrefix . \bin2hex($publicName);
        $helper = $base;
        $suffix = 0;

        /** @phpstan-ignore class.notFound, argument.type (PHP >= 8.4 only, guarded by isHtml5ParserSupported()) */
        $xPath = new \Dom\XPath($html5Document);
        /** @phpstan-ignore class.notFound (\Dom\XPath of PHP >= 8.4) */
        while ($xPath->query('//*[@' . $helper . ']')->length > 0) {
            $helper = $base . '-' . ++$suffix;
        }

        return $helper;
    }

    /**
     * @param string $publicName
     * @param string $helper
     *
     * @return void
     */
    private function registerInvalidAttributeName(string $publicName, string $helper)
    {
        $this->invalidAttributeNamePublicToDom[$publicName] = $helper;
        $this->invalidAttributeNameDomToPublic[$helper] = $publicName;
    }

    /**
     * Rename every "xmlns" attribute of an HTML5-parsed document to a placeholder name.
     *
     * The placeholder must not collide with an attribute the caller wrote, so a document
     * that already uses the name gets a numbered variant.
     *
     * @param object $html5Document <p>A "\Dom\HTMLDocument" of PHP >= 8.4.</p>
     *
     * @return string|null <p>The placeholder name that was used, or NULL when the document
     *                     has no "xmlns" attribute.</p>
     */
    private function parkXmlnsAttributes($html5Document)
    {
        /** @phpstan-ignore class.notFound, argument.type (PHP >= 8.4 only, guarded by isHtml5ParserSupported()) */
        $xPath = new \Dom\XPath($html5Document);
        /** @phpstan-ignore class.notFound (\Dom\XPath of PHP >= 8.4) */
        $elements = $xPath->query('//*[@xmlns]');

        if ($elements->length === 0) {
            return null;
        }

        $helper = self::$domHtmlXmlnsHelper;
        $suffix = 0;
        /** @phpstan-ignore class.notFound (\Dom\XPath of PHP >= 8.4) */
        while ($xPath->query('//*[@' . $helper . ']')->length > 0) {
            $helper = self::$domHtmlXmlnsHelper . '-' . ++$suffix;
        }

        foreach ($elements as $element) {
            /** @phpstan-ignore method.notFound, method.notFound (\Dom\Element of PHP >= 8.4) */
            $element->setAttribute($helper, $element->getAttribute('xmlns'));
            /** @phpstan-ignore method.notFound (\Dom\Element of PHP >= 8.4) */
            $element->removeAttribute('xmlns');
        }

        return $helper;
    }

    /**
     * Restore the "xmlns" attributes that parkXmlnsAttributes() renamed.
     *
     * @param \DOMDocument $document
     * @param string       $helper
     *
     * @return void
     */
    private function restoreXmlnsAttributes(\DOMDocument $document, string $helper)
    {
        // The helper is generated internally from a safe attribute name, and //*[] only selects elements.
        /** @var \DOMNodeList<\DOMElement> $elements */
        $elements = (new \DOMXPath($document))->query('//*[@' . $helper . ']');

        foreach ($elements as $element) {
            $element->setAttribute('xmlns', $element->getAttribute($helper));
            $element->removeAttribute($helper);
        }
    }
}
