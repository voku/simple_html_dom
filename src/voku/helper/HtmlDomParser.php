<?php

declare(strict_types=1);

namespace voku\helper;

/**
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
 * @method HtmlDomParser load(string $html)
 *                                 <p>Load HTML from string.</p>
 * @method HtmlDomParser load_file(string $html)
 *                                 <p>Load HTML from file.</p>
 * @method static HtmlDomParser file_get_html($filePath, $libXMLExtraOptions = null)
 *                                 <p>Load HTML from file.</p>
 * @method static HtmlDomParser str_get_html($html, $libXMLExtraOptions = null)
 *                                 <p>Load HTML from string.</p>
 */
class HtmlDomParser extends AbstractDomParser
{
    /**
     * Regular expression (delimiter "~") for everything whose content only looks like markup:
     * comments, elements that contain raw text, and tags with their attribute values.
     *
     * A self-closed "<script/>" has no content for the libxml parser, so it is an ordinary tag.
     */
    private const NOT_MARKUP_PATTERN = '<!--(?:[^-]++|-(?!->))*+(?:-->|\z)'
        . '|<(' . self::ELEMENTS_WITHOUT_MARKUP . ')\b' . self::TAG_REST_PATTERN . '(?<!/>)(?:[^<]++|<(?!/\1\b))*+</\1\b'
        . '|<[a-z]' . self::TAG_REST_PATTERN;

    /**
     * HTML elements whose content is only text, with or without entities, for a regular expression.
     */
    private const ELEMENTS_WITHOUT_MARKUP = 'script|style|textarea|title|xmp|iframe|noembed|noframes';

    /**
     * @var callable|null
     *
     * @phpstan-var null|callable(string $cssSelectorString, string $xPathString, \DOMXPath, \voku\helper\HtmlDomParser): string
     */
    private $callbackXPathBeforeQuery;

    /**
     * @var callable|null
     *
     * @phpstan-var null|callable(string $htmlString, \voku\helper\HtmlDomParser): string
     */
    private $callbackBeforeCreateDom;

    /**
     * @var string[]
     */
    protected static $functionAliases = [
        'outertext' => 'html',
        'outerhtml' => 'html',
        'innertext' => 'innerHtml',
        'innerhtml' => 'innerHtml',
        'load'      => 'loadHtml',
        'load_file' => 'loadHtmlFile',
    ];

    /**
     * @var string[]
     */
    protected $templateLogicSyntaxInSpecialScriptTags = [
        '+',
        '<%',
        '{%',
        '{{',
    ];

    /**
     * The properties specified for each special script tag is an array.
     *
     * ```php
     * protected $specialScriptTags = [
     *     'text/html',
     *     'text/template',
     *     'text/x-custom-template',
     *     'text/x-handlebars-template'
     * ]
     * ```
     *
     * @var string[]
     */
    protected $specialScriptTags = [
        'text/html',
        'text/template',
        'text/x-custom-template',
        'text/x-handlebars-template',
    ];

    /**
     * @var string[]
     */
    protected $selfClosingTags = [
        'area',
        'base',
        'br',
        'col',
        'command',
        'embed',
        'hr',
        'img',
        'input',
        'keygen',
        'link',
        'meta',
        'param',
        'source',
        'track',
        'wbr',
    ];

    /**
     * @var bool
     */
    protected $isDOMDocumentCreatedWithoutHtml = false;

    /**
     * @var bool
     */
    protected $isDOMDocumentCreatedWithoutWrapper = false;

    /**
     * @var bool
     */
    protected $isDOMDocumentCreatedWithCommentWrapper = false;

    /**
     * @var bool
     */
    protected $isDOMDocumentCreatedWithoutHeadWrapper = false;

    /**
     * @var bool
     */
    protected $isDOMDocumentCreatedWithoutPTagWrapper = false;

    /**
     * @var bool
     */
    protected $isDOMDocumentCreatedWithoutHtmlWrapper = false;

    /**
     * @var bool
     */
    protected $isDOMDocumentCreatedWithoutBodyWrapper = false;

    /**
     * @var bool
     */
    protected $isDOMDocumentCreatedWithMultiRoot = false;

    /**
     * @var bool
     */
    protected $isDOMDocumentCreatedWithEdgeWhitespace = false;

    /**
     * @var bool
     */
    protected $isDOMDocumentCreatedWithFakeEndScript = false;

    /**
     * @var bool
     */
    protected $createdFromNode = false;

    /**
     * @var bool
     */
    protected $keepBrokenHtml = false;

    /**
     * Whether entities were already resolved while parsing, see "Html5DomParser". An entity in
     * the serialized output is then the escaping of a literal character and must not be decoded
     * when that would turn text into markup.
     *
     * @var bool
     */
    protected $entitiesResolvedByParser = false;

    /**
     * @param \DOMNode|SimpleHtmlDomInterface|string $element HTML code or SimpleHtmlDomInterface, \DOMNode
     */
    public function __construct($element = null)
    {
        $this->document = new \DOMDocument('1.0', $this->getEncoding());

        // DOMDocument settings
        $this->document->preserveWhiteSpace = true;
        $this->document->formatOutput = false;

        if ($element instanceof SimpleHtmlDomInterface) {
            if ($element instanceof SimpleHtmlDom) {
                $queryHtmlDomParser = $element->getQueryHtmlDomParser();
                $this->entitiesResolvedByParser = $queryHtmlDomParser !== null && $queryHtmlDomParser->entitiesResolvedByParser;
            }

            $element = $element->getNode();
        }

        if ($element instanceof \DOMDocument) {
            $html = $element->saveHTML();
            if ($html !== false) {
                $this->loadHtml($html);
            }

            return;
        }

        if ($element instanceof \DOMNode) {
            $this->createdFromNode = true;

            $domNode = $this->document->importNode($element, true);

            // @phpstan-ignore instanceof.alwaysTrue (importNode() returns DOMNode here)
            if ($domNode instanceof \DOMNode) {
                $this->document->appendChild($domNode);
            }

            return;
        }

        if ($element !== null) {
            $this->loadHtml($element);
        }
    }

    /**
     * @param string       $name
     * @param array<mixed> $arguments
     *
     * @return bool|mixed
     */
    public function __call($name, $arguments)
    {
        $name = \strtolower($name);

        if (isset(self::$functionAliases[$name])) {
            $method = self::$functionAliases[$name];

            return $this->{$method}(...$arguments);
        }

        throw new \BadMethodCallException('Method does not exist: ' . $name);
    }

    /**
     * @param string       $name
     * @param array<mixed> $arguments
     *
     * @throws \BadMethodCallException
     * @throws \RuntimeException
     *
     * @return static
     */
    public static function __callStatic($name, $arguments)
    {
        $arguments0 = $arguments[0] ?? '';

        $arguments1 = $arguments[1] ?? null;

        if ($name === 'str_get_html') {
            $parser = self::createStaticParser();

            return $parser->loadHtml($arguments0, $arguments1);
        }

        if ($name === 'file_get_html') {
            $parser = self::createStaticParser();

            return $parser->loadHtmlFile($arguments0, $arguments1);
        }

        throw new \BadMethodCallException('Method does not exist');
    }

    /**
     * @return static
     */
    private static function createStaticParser()
    {
        // @phpstan-ignore new.static (factory methods intentionally preserve late static binding)
        return new static();
    }

    /** @noinspection MagicMethodsValidityInspection */

    /**
     * @param string $name
     *
     * @return string|null
     */
    public function __get($name)
    {
        $name = \strtolower($name);

        switch ($name) {
            case 'outerhtml':
            case 'outertext':
                return $this->html();
            case 'innerhtml':
            case 'innertext':
                return $this->innerHtml();
            case 'innerhtmlkeep':
                return $this->innerHtml(false, false);
            case 'text':
            case 'plaintext':
                return $this->text();
        }

        return null;
    }

    /**
     * @return string
     */
    public function __toString()
    {
        return $this->html();
    }

    /**
     * does nothing (only for api-compatibility-reasons)
     *
     * @return bool
     *
     * @deprecated
     */
    public function clear(): bool
    {
        return true;
    }

    /**
     * Create DOMDocument from HTML.
     *
     * @param string   $html
     * @param int|null $libXMLExtraOptions
     * @param bool     $useDefaultLibXMLOptions
     *
     * @return \DOMDocument
     */
    protected function createDOMDocument(string $html, $libXMLExtraOptions = null, $useDefaultLibXMLOptions = true): \DOMDocument
    {
        if ($this->callbackBeforeCreateDom) {
            $html = \call_user_func($this->callbackBeforeCreateDom, $html, $this);
        }

        $this->resetDynamicDomHelpers();
        $this->startPlaceholders();

        // Remove content before <!DOCTYPE.*> because otherwise the DOMDocument can not handle the input.
        $isDOMDocumentCreatedWithDoctype = false;
        if (\stripos($html, '<!DOCTYPE') !== false) {
            $isDOMDocumentCreatedWithDoctype = true;
            $doctypePosition = self::findMarkupPosition($html, '<!DOCTYPE(?: [^>]*)?>');
            if (\is_int($doctypePosition) && \trim(\substr($html, 0, $doctypePosition))) {
                $html = \substr($html, $doctypePosition);
            }
        }

        if ($this->keepBrokenHtml) {
            $html = $this->keepBrokenHtml(\trim($html));
        }

        if (\strpos($html, '<') === false) {
            $this->isDOMDocumentCreatedWithoutHtml = true;
        } elseif (\strpos(\ltrim($html), '<') !== 0) {
            $this->isDOMDocumentCreatedWithoutWrapper = true;
        }

        if (\strpos(\ltrim($html), '<!--') === 0) {
            $this->isDOMDocumentCreatedWithCommentWrapper = true;
        }

        if (!self::hasStartTag($html, 'html')) {
            $this->isDOMDocumentCreatedWithoutHtmlWrapper = true;
        }

        if (!self::hasStartTag($html, 'body')) {
            $this->isDOMDocumentCreatedWithoutBodyWrapper = true;
        }

        if (
            $this->isDOMDocumentCreatedWithoutHtmlWrapper
            &&
            $this->isDOMDocumentCreatedWithoutBodyWrapper
            &&
            \trim($html) !== $html
            &&
            \substr_count($html, '</') >= 2
            &&
            \preg_match('#^\s*<([a-zA-Z][^\\s>/]*)>.*?</\\1>#su', $html) === 1
        ) {
            $this->isDOMDocumentCreatedWithEdgeWhitespace = true;
        }

        if (!self::hasStartTag($html, 'head')) {
            $this->isDOMDocumentCreatedWithoutHeadWrapper = true;
        }

        if (
            \stripos($html, '<p ') === false
            &&
            \stripos($html, '<p>') === false
        ) {
            $this->isDOMDocumentCreatedWithoutPTagWrapper = true;
        }

        if (
            \strpos($html, '</script>') === false
            &&
            \strpos($html, '<\/script>') !== false
        ) {
            $this->isDOMDocumentCreatedWithFakeEndScript = true;
        }

        if (\stripos($html, '</html>') !== false) {
            $htmlEndPosition = self::findMarkupPosition($html, '</html>');
            if (\is_int($htmlEndPosition)) {
                $contentAfterHtml = \substr($html, $htmlEndPosition + \strlen('</html>'));
                if (\trim($contentAfterHtml)) {
                    $html = \substr($html, 0, $htmlEndPosition) . $contentAfterHtml . '</html>';
                }
            }
        }

        // INFO: a subclass may parse the prepared HTML with a different backend, see
        //          "Html5DomParser". Everything above this point - the input repairs and the
        //          flags that shape the output - is shared, everything below is the libxml
        //          parser of this class.
        $documentFromOtherBackend = $this->createDOMDocumentFromPreparedHtml($html);

        if ($documentFromOtherBackend !== null) {
            $this->document = $documentFromOtherBackend;
            $this->movePlaceholderContentIntoDocument($this->document);

            return $this->document;
        }

        if (\strpos($html, '<script') !== false) {
            // keepSpecialScriptTags must run before html5FallbackForScriptTags so
            // that special-type scripts (type="text/html", etc.) are converted to
            // the simplevokuspecialscript placeholder element before the script-tag
            // regex runs.  On PHP < 8.0 the regex uses hash placeholders; if it
            // ran first the special-script content would be hashed and
            // keepSpecialScriptTags would only see the hash, losing the ability to
            // pass the real HTML content to the DOM for error-recovery parsing.
            foreach ($this->specialScriptTags as $tag) {
                if (\strpos($html, $tag) !== false) {
                    $this->keepSpecialScriptTags($html);
                    break;
                }
            }

            $this->html5FallbackForScriptTags($html);
        }

        if (\strpos($html, '<svg') !== false) {
            $this->keepSpecialSvgTags($html);
        }

        $html = \str_replace(
            \array_map(static function ($e) {
                return '<' . $e . '>';
            }, $this->selfClosingTags),
            \array_map(static function ($e) {
                return '<' . $e . '/>';
            }, $this->selfClosingTags),
            $html
        );

        // set error level
        $internalErrors = \libxml_use_internal_errors(true);
        if (\PHP_VERSION_ID < 80000) {
            $disableEntityLoader = \libxml_disable_entity_loader(true);
        }
        \libxml_clear_errors();

        $optionsXml = 0;
        if ($useDefaultLibXMLOptions) {
            $optionsXml = \LIBXML_DTDLOAD | \LIBXML_DTDATTR | \LIBXML_NONET;

            if (\defined('LIBXML_BIGLINES')) {
                $optionsXml |= \LIBXML_BIGLINES;
            }

            if (\defined('LIBXML_COMPACT')) {
                $optionsXml |= \LIBXML_COMPACT;
            }

            if (\defined('LIBXML_HTML_NODEFDTD')) {
                $optionsXml |= \LIBXML_HTML_NODEFDTD;
            }
        }

        if ($libXMLExtraOptions !== null) {
            $optionsXml |= $libXMLExtraOptions;
        }

        if (
            $this->isDOMDocumentCreatedWithoutHtmlWrapper
            &&
            $this->isDOMDocumentCreatedWithoutBodyWrapper
        ) {
            $this->isDOMDocumentCreatedWithMultiRoot = $this->hasMultipleTopLevelNodes($html, $optionsXml);
        }

        if (
            $this->isDOMDocumentCreatedWithMultiRoot
            ||
            $this->isDOMDocumentCreatedWithEdgeWhitespace
            ||
            $this->isDOMDocumentCreatedWithoutWrapper
            ||
            $this->isDOMDocumentCreatedWithCommentWrapper
            ||
            (
                !$isDOMDocumentCreatedWithDoctype
                &&
                $this->keepBrokenHtml
            )
        ) {
            $html = '<' . self::$domHtmlWrapperHelper . '>' . $html . '</' . self::$domHtmlWrapperHelper . '>';
        }

        $html = self::replaceToPreserveHtmlEntities($html);

        $documentFound = false;
        $sxe = \simplexml_load_string($html, \SimpleXMLElement::class, $optionsXml);
        if ($sxe !== false && \count(\libxml_get_errors()) === 0) {
            $domElementTmp = \dom_import_simplexml($sxe);
            if ($domElementTmp->ownerDocument instanceof \DOMDocument) {
                $documentFound = true;
                $this->document = $domElementTmp->ownerDocument;
            }
        }

        if ($documentFound === false) {
            // UTF-8 hack: http://php.net/manual/en/domdocument.loadhtml.php#95251
            //
            // Only for valid UTF-8 input: libxml2 >= 2.14 decodes the input strictly as UTF-8 after this
            // declaration and replaces every other byte with U+FFFD, while without it, it honors
            // <meta charset> / falls back to windows-1252 like older libxml2 versions did.
            $xmlHackUsed = false;
            if (\stripos('<?xml', $html) !== 0 && \preg_match('//u', $html) === 1) {
                $xmlHackUsed = true;
                $html = '<?xml encoding="' . $this->getEncoding() . '" ?>' . $html;
            }

            if ($html !== '') {
                $this->document->loadHTML($html, $optionsXml);
            }

            // remove the "xml-encoding" hack
            if ($xmlHackUsed) {
                foreach ($this->document->childNodes as $child) {
                    if (
                        $child->nodeType === \XML_PI_NODE
                        ||
                        // libxml2 >= 2.14 tokenizes HTML like HTML5 and turns the injected xml
                        // processing instruction into a bogus comment ("<!--?xml encoding=...-->")
                        (
                            $child->nodeType === \XML_COMMENT_NODE
                            &&
                            $child->nodeValue === '?xml encoding="' . $this->getEncoding() . '" ?'
                        )
                    ) {
                        $this->document->removeChild($child);

                        break;
                    }
                }
            }
        }

        $this->markSyntheticParagraphWrapper();
        $this->movePlaceholderContentIntoDocument($this->document);

        // set encoding
        $this->document->encoding = $this->getEncoding();

        // restore lib-xml settings
        \libxml_clear_errors();
        \libxml_use_internal_errors($internalErrors);
        // @phpstan-ignore isset.variable (only defined on PHP < 8 paths where it is used)
        if (\PHP_VERSION_ID < 80000 && isset($disableEntityLoader)) {
            \libxml_disable_entity_loader($disableEntityLoader);
        }

        return $this->document;
    }

    /**
     * Find the first occurrence of a tag / doctype that is real markup, so not one that is only
     * mentioned in a comment, in an attribute value or in the text of e.g. a "<script>".
     *
     * @param string $html
     * @param string $pattern <p>Regular expression, without delimiters ("~").</p>
     *
     * @return false|int|null <p>The byte offset, NULL if there is none, or FALSE if PCRE gave up.</p>
     */
    private static function findMarkupPosition(string $html, string $pattern)
    {
        $html = self::maskUnclosedRawTextElements($html);

        $found = \preg_match(
            '~' . $pattern . '|(?:' . self::NOT_MARKUP_PATTERN . ')(*SKIP)(*FAIL)~si',
            $html,
            $matches,
            \PREG_OFFSET_CAPTURE
        );

        if ($found === false) {
            return false;
        }

        return $found === 1 ? (int) $matches[0][1] : null;
    }

    /**
     * Rename e.g. every "<script>" that has no end tag into an ordinary element, because it is
     * handled as one. Otherwise the search for the end tag would start again at each of them.
     *
     * @param string $html
     *
     * @return string <p>A string of the same length.</p>
     */
    private static function maskUnclosedRawTextElements(string $html): string
    {
        $pattern = '~<(/?)(' . self::ELEMENTS_WITHOUT_MARKUP . ')\b~i';
        $lastEndTags = [];
        $unclosed = [];
        $offset = 0;
        while (\preg_match($pattern, $html, $match, \PREG_OFFSET_CAPTURE, $offset) === 1) {
            $offset = $match[0][1] + \strlen($match[0][0]);
            $tagName = \strtolower($match[2][0]);
            if ($match[1][0] === '/') {
                $lastEndTags[$tagName] = $match[0][1];
                unset($unclosed[$tagName]);
            } else {
                $unclosed[$tagName] = true;
            }
        }

        foreach (\array_keys($unclosed) as $tagName) {
            $offset = $lastEndTags[$tagName] ?? 0;
            $html = \substr($html, 0, $offset)
                . \str_ireplace('<' . $tagName, '<x' . \substr($tagName, 1), \substr($html, $offset));
        }

        return $html;
    }

    /**
     * Check if the input contains the start tag itself, not only a mention of it in e.g. a script.
     *
     * @param string $html
     * @param string $tagName
     *
     * @return bool
     */
    private static function hasStartTag(string $html, string $tagName): bool
    {
        if (\strpos($html, '<' . $tagName . ' ') === false && \strpos($html, '<' . $tagName . '>') === false) {
            return false;
        }

        return self::findMarkupPosition($html, '(?-i:<' . $tagName . '[ >])') !== null;
    }

    /**
     * Remove the (attribute-less) start and end tags of an element that the parser added, but
     * not the same string in e.g. a script or an attribute value.
     *
     * @param string $html
     * @param string $tagName
     *
     * @return string
     */
    private static function removeGeneratedTags(string $html, string $tagName): string
    {
        $tags = ['<' . $tagName . '>', '</' . $tagName . '>'];
        if (\strpos($html, $tags[0]) === false && \strpos($html, $tags[1]) === false) {
            return $html;
        }

        $result = \preg_replace(
            '~(?-i:</?' . $tagName . '>)|(?:' . self::NOT_MARKUP_PATTERN . ')(*SKIP)(*FAIL)~si',
            '',
            $html
        );

        return $result ?? \str_replace($tags, '', $html);
    }

    /**
     * Resolve the entities of a serialized HTML5 tree, except where this would create markup or
     * another entity: "&lt;script&gt;" is text and has to stay text.
     *
     * Raw text (scripts, styles) and comments have no entities at all, so they stay as they are.
     *
     * @param string $html
     *
     * @return string
     */
    private static function decodeHtml5Entities(string $html): string
    {
        if (\strpos($html, '&') === false && \strpos($html, "\r") === false) {
            return $html;
        }

        // A "<" in front of an internal end tag stays escaped too, because that tag gets removed.
        $entityPattern = '&(?:lt;(?![a-z/!?]|</simplevoku)|amp;(?![a-z#])|(?!lt;|amp;|#)[a-z][a-z0-9]*;)|\r';
        $decodeEntity = static function (string $entity): string {
            // an HTML parser would read a literal carriage return as a line feed
            return $entity === "\r" ? '&#13;' : \html_entity_decode($entity, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        };

        $rawTextElements = \implode('|', self::RAW_TEXT_ELEMENTS);
        $result = \preg_replace_callback(
            '~<!--(?:[^-]++|-(?!->))*+(?:-->|\z)'
            . '|(<(' . $rawTextElements . ')\b' . self::TAG_REST_PATTERN . ')((?:[^<]++|<(?!/\2>))*+)'
            . '|' . $entityPattern . '~i',
            static function (array $matches) use ($entityPattern, $decodeEntity): string {
                if (!isset($matches[1])) {
                    return \strpos($matches[0], '<!--') === 0 ? $matches[0] : $decodeEntity($matches[0]);
                }

                // the attributes of a raw text element are ordinary attributes
                $startTag = (string) \preg_replace_callback(
                    '~' . $entityPattern . '~i',
                    static function (array $entityMatches) use ($decodeEntity): string {
                        return $decodeEntity($entityMatches[0]);
                    },
                    $matches[1]
                );

                // A literal "<" in escaped content is a child element, so this is not raw text, but
                // e.g. the "<iframe>" of an SVG.
                return $startTag . (
                    self::isSerializedAsRawText($matches[2]) || \strpos($matches[3], '<') !== false
                        ? $matches[3]
                        : \html_entity_decode($matches[3], \ENT_QUOTES | \ENT_HTML5, 'UTF-8')
                );
            },
            $html
        );

        return $result ?? $html;
    }

    /**
     * In SVG / MathML e.g. a "<style>" is an ordinary element, so there it can have child elements.
     *
     * @param \DOMElement $element
     * @param string[]    $tagNames
     *
     * @return bool
     */
    private static function hasOnlyText(\DOMElement $element, array $tagNames): bool
    {
        if (!\in_array(\strtolower($element->tagName), $tagNames, true)) {
            return false;
        }

        foreach ($element->childNodes as $childNode) {
            if (!$childNode instanceof \DOMText) {
                return false;
            }
        }

        return true;
    }

    /**
     * Protect a text that is about to be written into a node, so that it is the same text in the output.
     *
     * @param string        $text
     * @param \DOMNode|null $node <p>The node with the text, or the parent of a new text node.</p>
     *
     * @return string
     *
     * @internal
     */
    public function protectTextForNode(string $text, ?\DOMNode $node): string
    {
        // here the output keeps text escaped, see "decodeHtml5Entities()"
        if ($this->entitiesResolvedByParser) {
            return $text;
        }

        // attributes, comments, scripts, etc. have no markup
        $container = $node instanceof \DOMText && !$node instanceof \DOMCdataSection ? $node->parentNode : $node;
        $isOrdinaryText = !(
            $container instanceof \DOMAttr
            ||
            $container instanceof \DOMCharacterData
            ||
            $container instanceof \DOMProcessingInstruction
            ||
            (
                $container instanceof \DOMElement
                &&
                \in_array(
                    \strtolower($container->tagName),
                    \array_merge(self::RAW_TEXT_ELEMENTS, [self::$domHtmlSpecialScriptHelper]),
                    true
                )
            )
        );

        // The output decodes a "<" that was written directly to the "\DOMNode", because this is used to
        // insert markup, so the one of a text needs a placeholder. A "<" as in "a < b" is never markup.
        if ($isOrdinaryText) {
            $text = (string) \preg_replace('~<(?![\s\d=])~', self::$domEscapedTextHelper['<'], $text);
        }

        return self::maskEntities($text);
    }

    /**
     * {@inheritdoc}
     */
    public function fixTextOutput(string $text, bool $multiDecodeNewHtmlEntity = false): string
    {
        if ($this->entitiesResolvedByParser && !$multiDecodeNewHtmlEntity) {
            return self::putReplacedBackToPreserveHtmlEntities(\trim(self::restoreEscapedText($text)));
        }

        return parent::fixTextOutput($text, $multiDecodeNewHtmlEntity);
    }

    /**
     * {@inheritdoc}
     */
    protected function decodeHtmlEntity(string $content, bool $multiDecodeNewHtmlEntity): string
    {
        if ($this->entitiesResolvedByParser && !$multiDecodeNewHtmlEntity) {
            return self::decodeHtml5Entities(self::protectQuotInAttributeValues($content));
        }

        return self::decodeText(
            $this->protectSerializedContent($content, !$this->entitiesResolvedByParser),
            $multiDecodeNewHtmlEntity
        );
    }

    /**
     * Find list of nodes with a CSS selector.
     *
     * @param string   $selector
     * @param int|null $idx
     *
     * @return SimpleHtmlDomInterface|SimpleHtmlDomInterface[]|SimpleHtmlDomNodeInterface<SimpleHtmlDomInterface>
     */
    public function find(string $selector, $idx = null)
    {
        return $this->findInNodeContext($selector, null, $idx);
    }

    /**
     * Find list of nodes with a CSS selector within an optional DOM context.
     *
     * @param string        $selector
     * @param \DOMNode|null $contextNode
     * @param int|null      $idx
     *
     * @return SimpleHtmlDomInterface|SimpleHtmlDomInterface[]|SimpleHtmlDomNodeInterface<SimpleHtmlDomInterface>
     *
     * @internal Used by wrapped SimpleHtmlDom instances to preserve parser
     *           callback state when scoping queries to an existing DOM node.
     */
    public function findInNodeContext(string $selector, ?\DOMNode $contextNode = null, $idx = null)
    {
        return self::findInDocumentContext(
            $selector,
            $this->document,
            $contextNode,
            $idx,
            $this->callbackXPathBeforeQuery,
            $this
        );
    }

    /**
     * Map a public HTML attribute name to the name stored in the legacy DOM.
     *
     * HtmlDomParser stores attribute names unchanged. Html5DomParser overrides this for
     * HTML-valid names that the XML-backed legacy DOM cannot represent directly.
     *
     * @param string $name
     *
     * @return string
     *
     * @internal Used by SimpleHtmlDom wrappers that retain their originating parser context.
     */
    public function mapPublicAttributeNameToDom(string $name): string
    {
        return $name;
    }

    /**
     * Map a public HTML attribute name for a write into the legacy DOM.
     *
     * @param string $name
     *
     * @return string
     *
     * @internal Used by SimpleHtmlDom wrappers that retain their originating parser context.
     */
    public function mapPublicAttributeNameToDomForWrite(string $name): string
    {
        return $this->mapPublicAttributeNameToDom($name);
    }

    /**
     * Map a legacy DOM attribute name back to the public HTML attribute name.
     *
     * @param string $name
     *
     * @return string
     *
     * @internal Used by SimpleHtmlDom wrappers that retain their originating parser context.
     */
    public function mapDomAttributeNameToPublic(string $name): string
    {
        return $name;
    }

    /**
     * Restore parser-specific internal attribute names in serialized HTML.
     *
     * @param string $html
     *
     * @return string
     *
     * @internal Used when SimpleHtmlDom deliberately serializes through a fresh legacy parser.
     */
    public function restorePublicAttributeNamesInHtml(string $html): string
    {
        return $html;
    }

    /**
     * Find list of nodes with a CSS selector within an optional DOMDocument
     * context, optionally applying the parser callback before the XPath query.
     *
     * @param string        $selector
     * @param \DOMDocument  $document
     * @param \DOMNode|null $contextNode
     * @param int|null      $idx
     * @param callable|null $callbackXPathBeforeQuery
     * @param self|null     $queryHtmlDomParser
     *
     * @return SimpleHtmlDomInterface|SimpleHtmlDomInterface[]|SimpleHtmlDomNodeInterface<SimpleHtmlDomInterface>
     *
     * @phpstan-param null|callable(string, string, \DOMXPath, self): string $callbackXPathBeforeQuery
     *
     * @internal Used by wrapped SimpleHtmlDom instances to keep queries scoped
     *           to an existing DOMDocument while preserving parser callback
     *           behavior.
     */
    public static function findInDocumentContext(
        string $selector,
        \DOMDocument $document,
        ?\DOMNode $contextNode = null,
        $idx = null,
        ?callable $callbackXPathBeforeQuery = null,
        ?self $queryHtmlDomParser = null
    ) {
        $xPathQuery = SelectorConverter::toXPath($selector);

        $xPath = new \DOMXPath($document);

        if ($callbackXPathBeforeQuery !== null && $queryHtmlDomParser !== null) {
            $xPathQuery = \call_user_func($callbackXPathBeforeQuery, $selector, $xPathQuery, $xPath, $queryHtmlDomParser);
        }

        if ($contextNode !== null) {
            $xPathQuery = self::scopeXPathQueryToContextNode($xPathQuery);
        }

        $nodesList = $xPath->query($xPathQuery, $contextNode);

        return self::createFindResultFromNodeList($nodesList, $idx, $queryHtmlDomParser);
    }

    /**
     * Prefix absolute XPath segments so they stay scoped to the provided
     * context node, including every branch of union expressions.
     *
     * @param string $xPathQuery
     *
     * @return string
     */
    private static function scopeXPathQueryToContextNode(string $xPathQuery): string
    {
        $scopedXPathQuery = '';
        $quoteCharacter = null;
        $bracketDepth = 0;
        $parenthesisDepth = 0;
        $isAtBranchStart = true;
        $length = \strlen($xPathQuery);

        for ($i = 0; $i < $length; ++$i) {
            $character = $xPathQuery[$i];

            if ($quoteCharacter !== null) {
                $scopedXPathQuery .= $character;

                if ($character === $quoteCharacter) {
                    $quoteCharacter = null;
                }

                continue;
            }

            if ($character === '"' || $character === "'") {
                $scopedXPathQuery .= $character;
                $quoteCharacter = $character;

                continue;
            }

            if ($isAtBranchStart) {
                if (\trim($character) === '') {
                    $scopedXPathQuery .= $character;

                    continue;
                }

                if ($character === '/') {
                    $scopedXPathQuery .= '.';
                }

                $isAtBranchStart = false;
            }

            if ($character === '[') {
                ++$bracketDepth;
            } elseif ($character === ']' && $bracketDepth > 0) {
                --$bracketDepth;
            } elseif ($character === '(') {
                ++$parenthesisDepth;
            } elseif ($character === ')' && $parenthesisDepth > 0) {
                --$parenthesisDepth;
            }

            $scopedXPathQuery .= $character;

            if ($character === '|' && $bracketDepth === 0 && $parenthesisDepth === 0) {
                $isAtBranchStart = true;
            }
        }

        return $scopedXPathQuery;
    }

    /**
     * @param \DOMNodeList<\DOMNameSpaceNode|\DOMNode>|false $nodesList
     * @param int|null                                       $idx
     *
     * @return SimpleHtmlDomInterface|SimpleHtmlDomInterface[]|SimpleHtmlDomNodeInterface<SimpleHtmlDomInterface>
     */
    private static function createFindResultFromNodeList($nodesList, $idx, ?self $queryHtmlDomParser = null)
    {
        $elements = new SimpleHtmlDomNode();

        if ($nodesList) {
            foreach ($nodesList as $node) {
                if (!$node instanceof \DOMNode) {
                    continue;
                }

                $elements[] = new SimpleHtmlDom($node, $queryHtmlDomParser);
            }
        }

        // return all elements
        if ($idx === null) {
            if (\count($elements) === 0) {
                return new SimpleHtmlDomNodeBlank();
            }

            return $elements;
        }

        // handle negative values
        if ($idx < 0) {
            $idx = \count($elements) + $idx;
        }

        // return one element
        return $elements[$idx] ?? new SimpleHtmlDomBlank();
    }

    /**
     * Find nodes with a CSS selector.
     *
     * @param string $selector
     *
     * @return SimpleHtmlDomInterface[]|SimpleHtmlDomNodeInterface<SimpleHtmlDomInterface>
     */
    public function findMulti(string $selector): SimpleHtmlDomNodeInterface
    {
        /** @var SimpleHtmlDomNodeInterface<SimpleHtmlDomInterface> $return */
        $return = $this->find($selector, null);

        return $return;
    }

    /**
     * Find nodes with a CSS selector or false, if no element is found.
     *
     * @param string $selector
     *
     * @return false|SimpleHtmlDomInterface[]|SimpleHtmlDomNodeInterface<SimpleHtmlDomInterface>
     */
    public function findMultiOrFalse(string $selector)
    {
        /** @var SimpleHtmlDomNodeInterface<SimpleHtmlDomInterface> $return */
        $return = $this->find($selector, null);

        if ($return instanceof SimpleHtmlDomNodeBlank) {
            return false;
        }

        return $return;
    }

    /**
     * Find nodes with a CSS selector or null, if no element is found.
     *
     * @param string $selector
     *
     * @return null|SimpleHtmlDomInterface[]|SimpleHtmlDomNodeInterface<SimpleHtmlDomInterface>
     */
    public function findMultiOrNull(string $selector)
    {
        /** @var SimpleHtmlDomNodeInterface<SimpleHtmlDomInterface> $return */
        $return = $this->find($selector, null);

        if ($return instanceof SimpleHtmlDomNodeBlank) {
            return null;
        }

        return $return;
    }

    /**
     * Find one node with a CSS selector.
     *
     * @param string $selector
     *
     * @return SimpleHtmlDomInterface
     */
    public function findOne(string $selector): SimpleHtmlDomInterface
    {
        /** @var SimpleHtmlDomInterface $return */
        $return = $this->find($selector, 0);

        return $return;
    }

    /**
     * Find one node with a CSS selector or false, if no element is found.
     *
     * @param string $selector
     *
     * @return false|SimpleHtmlDomInterface
     */
    public function findOneOrFalse(string $selector)
    {
        /** @var SimpleHtmlDomInterface $return */
        $return = $this->find($selector, 0);

        if ($return instanceof SimpleHtmlDomBlank) {
            return false;
        }

        return $return;
    }

    /**
     * Find one node with a CSS selector or null, if no element is found.
     *
     * @param string $selector
     *
     * @return null|SimpleHtmlDomInterface
     */
    public function findOneOrNull(string $selector)
    {
        /** @var SimpleHtmlDomInterface $return */
        $return = $this->find($selector, 0);

        if ($return instanceof SimpleHtmlDomBlank) {
            return null;
        }

        return $return;
    }

    /**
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
        // before the internal tags are removed
        $content = $this->decodeEscapedRawText($content, false);

        // INFO: DOMDocument will encapsulate plaintext into a e.g. paragraph tag (<p>),
        //          so we try to remove it here again ...

        if ($this->getIsDOMDocumentCreatedWithoutHtmlWrapper()) {
            $content = self::removeGeneratedTags($content, 'html');
        }

        if ($this->getIsDOMDocumentCreatedWithoutHeadWrapper()) {
            $content = self::removeGeneratedTags($content, 'head');
        }

        if ($this->getIsDOMDocumentCreatedWithoutBodyWrapper()) {
            $content = self::removeGeneratedTags($content, 'body');
        }

        if ($this->getIsDOMDocumentCreatedWithFakeEndScript()) {
            $content = \str_replace(
                '</script>',
                '',
                $content
            );
        }

        if ($this->getIsDOMDocumentCreatedWithoutWrapper()) {
            $content = (string) \preg_replace('/^<p>/', '', $content);
            $content = (string) \preg_replace('/<\/p>/', '', $content);
        }

        if ($this->getIsDOMDocumentCreatedWithoutHtml()) {
            $content = \str_replace(
                '<!DOCTYPE html PUBLIC "-//W3C//DTD HTML 4.0 Transitional//EN" "http://www.w3.org/TR/REC-html40/loose.dtd">',
                '',
                $content
            );
        }

        // https://bugs.php.net/bug.php?id=73175
        $content = \str_replace(
            \array_map(static function ($e) {
                return '</' . $e . '>';
            }, $this->selfClosingTags),
            '',
            $content
        );

        /** @noinspection HtmlRequiredTitleElement */
        $content = \trim(
            \str_replace(
                [
                    '<simpleHtmlDomHtml>',
                    '</simpleHtmlDomHtml>',
                    '<simpleHtmlDomP>',
                    '</simpleHtmlDomP>',
                    '<head><head>',
                    '</head></head>',
                ],
                [
                    '',
                    '',
                    '',
                    '',
                    '<head>',
                    '</head>',
                ],
                $content
            )
        );

        $content = $this->decodeHtmlEntity($content, $multiDecodeNewHtmlEntity);

        return self::putReplacedBackToPreserveHtmlEntities($content, $putBrokenReplacedBack);
    }

    /**
     * Keep attribute values with a literal double quote valid through "decodeHtml5Entities()".
     *
     * Entities from the input are already masked (see "replaceToPreserveHtmlEntities()"), so a
     * "&quot;" in the serialized HTML was written by libxml for a literal double quote inside a
     * double-quoted attribute value. Older libxml2 versions single-quoted such values instead;
     * libxml2 >= 2.14 always uses double quotes plus "&quot;", which decodes into broken HTML
     * (e.g. data-json="{"key":"value"}").
     *
     * @param string $content
     *
     * @return string
     */
    private static function protectQuotInAttributeValues(string $content): string
    {
        if (\strpos($content, '&quot;') === false) {
            return $content;
        }

        // only inside start tags: text() / plaintext output also passes through fixHtmlOutput()
        $result = \preg_replace_callback(
            '/<[A-Za-z][A-Za-z0-9:-]*(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>/',
            static function (array $tagMatches): string {
                if (\strpos($tagMatches[0], '&quot;') === false) {
                    return $tagMatches[0];
                }

                return (string) \preg_replace_callback(
                    '/="([^"]*&quot;[^"]*)"/',
                    static function (array $matches): string {
                        return '=' . self::quoteAttributeValue($matches[1]);
                    },
                    $tagMatches[0]
                );
            },
            $content
        );

        return $result === null ? $content : $result;
    }

    /**
     * The code of e.g. a "<style>" is escaped in XML, and in HTML if it was set via "innerhtml", because
     * then it is in an internal element.
     *
     * @param string $content
     * @param bool   $isXml
     *
     * @return string
     */
    private function decodeEscapedRawText(string $content, bool $isXml): string
    {
        if (
            $this->entitiesResolvedByParser
            ||
            \strpos($content, '&') === false
            ||
            (!$isXml && \strpos($content, '<simpleHtmlDom') === false)
        ) {
            return $content;
        }

        return \preg_replace_callback(
            '~(<(' . \implode('|', self::RAW_TEXT_ELEMENTS) . ')' . self::TAG_NAME_END_PATTERN . self::TAG_REST_PATTERN . '(?<!/>))'
            . '((?:[^<]++|<(?!/\2' . self::TAG_NAME_END_PATTERN . '))*+)~i',
            function (array $matches) use ($isXml): string {
                if (!$isXml && \strpos($matches[3], '<simpleHtmlDom') === false) {
                    return $matches[0];
                }

                return $matches[1] . self::maskEntities(self::decodeText($this->protectSerializedContent($matches[3]), false));
            },
            $content
        ) ?? $content;
    }

    /**
     * Return elements by ".class".
     *
     * @param string $class
     *
     * @return SimpleHtmlDomInterface[]|SimpleHtmlDomNodeInterface<SimpleHtmlDomInterface>
     */
    public function getElementByClass(string $class): SimpleHtmlDomNodeInterface
    {
        return $this->findMulti('.' . $class);
    }

    /**
     * Return element by #id.
     *
     * @param string $id
     *
     * @return SimpleHtmlDomInterface
     */
    public function getElementById(string $id): SimpleHtmlDomInterface
    {
        return $this->findOne('#' . $id);
    }

    /**
     * Return element by tag name.
     *
     * @param string $name
     *
     * @return SimpleHtmlDomInterface
     */
    public function getElementByTagName(string $name): SimpleHtmlDomInterface
    {
        $node = $this->document->getElementsByTagName($name)->item(0);

        if ($node === null) {
            return new SimpleHtmlDomBlank();
        }

        return new SimpleHtmlDom($node, $this);
    }

    /**
     * Returns elements by "#id".
     *
     * @param string   $id
     * @param int|null $idx
     *
     * @return SimpleHtmlDomInterface|SimpleHtmlDomInterface[]|SimpleHtmlDomNodeInterface<SimpleHtmlDomInterface>
     */
    public function getElementsById(string $id, $idx = null)
    {
        return $this->find('#' . $id, $idx);
    }

    /**
     * Returns elements by tag name.
     *
     * @param string   $name
     * @param int|null $idx
     *
     * @return SimpleHtmlDomInterface|SimpleHtmlDomInterface[]|SimpleHtmlDomNodeInterface<SimpleHtmlDomInterface>
     */
    public function getElementsByTagName(string $name, $idx = null)
    {
        $nodesList = $this->document->getElementsByTagName($name);

        $elements = new SimpleHtmlDomNode();

        foreach ($nodesList as $node) {
            $elements[] = new SimpleHtmlDom($node, $this);
        }

        // return all elements
        if ($idx === null) {
            if (\count($elements) === 0) {
                return new SimpleHtmlDomNodeBlank();
            }

            return $elements;
        }

        // handle negative values
        if ($idx < 0) {
            $idx = \count($elements) + $idx;
        }

        // return one element
        return $elements[$idx] ?? new SimpleHtmlDomNodeBlank();
    }

    /**
     * Get dom node's outer html.
     *
     * @param bool $multiDecodeNewHtmlEntity
     * @param bool $putBrokenReplacedBack
     *
     * @return string
     */
    public function html(bool $multiDecodeNewHtmlEntity = false, bool $putBrokenReplacedBack = true): string
    {
        if (static::$callback !== null) {
            \call_user_func(static::$callback, [$this]);
        }

        if ($this->shouldUseWholeDocumentSerializationForHtmlOnPhpLt8()) {
            $content = $this->document->saveHTML();
        } elseif ($this->usesInternalWrapperDocument()) {
            $content = $this->serializeInternalWrapperContent();
        } elseif ($this->createdFromNode) {
            if (\PHP_VERSION_ID < 80000) {
                $content = $this->serializeCreatedFromNodeForPhpLt8();
            } else {
                $content = $this->serializeChildNodes($this->document);
            }
        } elseif ($this->getIsDOMDocumentCreatedWithoutHtmlWrapper()) {
            $content = $this->serializeDocumentWithoutHtmlWrapper();
        } else {
            $content = $this->document->saveHTML();
        }

        if ($content === false) {
            return '';
        }

        $output = $this->fixHtmlOutput($content, $multiDecodeNewHtmlEntity, $putBrokenReplacedBack);

        return $output;
    }

    /**
     * Mark a parser-generated <p>-wrapper so fixHtmlOutput() can remove only
     * the synthetic wrapper instead of stripping all paragraph tags. The
     * wrapper is renamed to the placeholder tag that fixHtmlOutput() already
     * strips from serialized output.
     *
     * @return void
     */
    private function markSyntheticParagraphWrapper(): void
    {
        if (!$this->isDOMDocumentCreatedWithoutPTagWrapper) {
            return;
        }

        $html = $this->document->documentElement;
        if (
            !$html instanceof \DOMElement
            ||
            \strtolower($html->tagName) !== 'html'
        ) {
            return;
        }

        $body = $this->document->getElementsByTagName('body')->item(0);
        if (!$body instanceof \DOMElement) {
            return;
        }

        $wrapper = null;
        foreach ($body->childNodes as $child) {
            if ($child instanceof \DOMText && \trim($child->nodeValue ?? '') === '') {
                continue;
            }

            if ($wrapper !== null) {
                return;
            }

            if (!$child instanceof \DOMElement) {
                return;
            }

            if (\strtolower($child->tagName) !== 'p') {
                return;
            }

            $wrapper = $child;
        }

        if (!$wrapper instanceof \DOMElement || $wrapper->parentNode === null) {
            return;
        }

        $replacement = $this->document->createElement('simpleHtmlDomP');

        while ($wrapper->firstChild !== null) {
            $replacement->appendChild($wrapper->firstChild);
        }

        $wrapper->parentNode->replaceChild($replacement, $wrapper);
    }

    /**
     * Serialize a single DOM node to HTML.
     *
     * A detached DOMDocument is used so that the serialization context is
     * independent of the internal wrapper tag name (older libxml HTML
     * serializers treat unknown hyphenated tags as block-level and inject
     * formatting newlines into the wrapper's children when saving the full
     * document).
     *
     * On PHP < 8.0, DOMElement instances are serialized through
     * serializeElementNodeForPhpLt8() so older libxml cannot inject formatting
     * newlines when saveHTML($node) is used on detached block-level elements.
     * Text and other non-element nodes still use the fresh-document approach
     * directly because they do not need the extra wrapper stripping.
     *
     * @param \DOMNode $node
     */
    protected function serializeNode(\DOMNode $node): string
    {
        if (\PHP_VERSION_ID < 80000 && $node instanceof \DOMElement) {
            return $this->serializeElementNodeForPhpLt8($node);
        }

        $document = new \DOMDocument('1.0', $this->getEncoding());
        $document->preserveWhiteSpace = true;
        $document->formatOutput = false;

        $importedNode = $document->importNode($node, true);
        // @phpstan-ignore instanceof.alwaysTrue (importNode() returns DOMNode here)
        if (!$importedNode instanceof \DOMNode) {
            return '';
        }

        $document->appendChild($importedNode);

        $content = $document->saveHTML($importedNode);

        if ($content === false) {
            return '';
        }

        return $content;
    }

    /**
     * On PHP < 8.0, saveHTML($node) injects formatting newlines for detached
     * block-level elements, so serialize a temporary whole document instead.
     *
     * @param \DOMElement $node
     *
     * @return string
     */
    private function serializeElementNodeForPhpLt8(\DOMElement $node): string
    {
        $document = new \DOMDocument('1.0', $this->getEncoding());
        $document->preserveWhiteSpace = true;
        $document->formatOutput = false;

        $importedNode = $document->importNode($node, true);
        // @phpstan-ignore instanceof.alwaysTrue (importNode() returns DOMNode here)
        if (!$importedNode instanceof \DOMElement) {
            return '';
        }

        $document->appendChild($importedNode);

        $content = $document->saveHTML();
        if ($content === false) {
            return '';
        }

        $content = $this->stripLibxmlDocumentWrappers($content, \strtolower($importedNode->tagName));

        if (\substr($content, -1) === "\n") {
            $content = \substr($content, 0, -1);
        }

        return $content;
    }

    /**
     * Serialize the single element that was imported via the node-backed
     * constructor, for PHP < 8.0.
     *
     * On PHP < 8, saveHTML($node) with a node argument always injects
     * formatting newlines between block-level child elements and a trailing
     * "\n" after raw-text elements (script, style), even with formatOutput
     * set to false.  saveHTML() called without a node argument respects
     * formatOutput=false and does not inject those newlines.
     *
     * We call saveHTML() on the constructor document (which already has the
     * imported element as its only child / documentElement) and strip the
     * DOCTYPE and structural wrappers (html, body) that libxml may add around
     * elements that are not recognised HTML root elements.
     *
     * @return string
     */
    private function serializeCreatedFromNodeForPhpLt8(): string
    {
        $full = $this->document->saveHTML();
        if ($full === false) {
            return '';
        }

        $documentElement = $this->document->documentElement;
        $tagName = $documentElement instanceof \DOMElement
            ? \strtolower($documentElement->tagName)
            : '';

        $full = $this->stripLibxmlDocumentWrappers($full, $tagName, true);

        return $full;
    }

    /**
     * Strip the synthetic wrappers libxml adds when serializing a whole
     * document around a non-root HTML element on PHP < 8.
     */
    private function stripLibxmlDocumentWrappers(string $content, string $tagName, bool $trim = false): string
    {
        $content = (string) \preg_replace('/^<!DOCTYPE[^>]+>\s*/i', '', $content);
        if ($trim) {
            $content = \trim($content);
        }

        if ($tagName !== 'html') {
            $content = (string) \preg_replace('/^<html[^>]*>/i', '', $content);
            $content = (string) \preg_replace('/<\/html>\s*$/i', '', $content);
            if ($trim) {
                $content = \trim($content);
            }

            if ($tagName !== 'body') {
                $content = (string) \preg_replace('/^<body[^>]*>/i', '', $content);
                $content = (string) \preg_replace('/<\/body>\s*$/i', '', $content);
                $content = \str_replace('<body></body>', '', $content);
                if ($trim) {
                    $content = \trim($content);
                }
            }
        }

        return $content;
    }

    /**
     * Build a context-aware fragment for a node mutation when this parser owns such semantics.
     *
     * The legacy parser keeps returning NULL so existing HtmlDomParser mutation behavior stays
     * untouched. Html5DomParser overrides this extension point with the HTML fragment parser.
     *
     * @param \DOMElement  $contextNode
     * @param string       $html
     * @param \DOMDocument $targetDocument
     *
     * @return \DOMDocumentFragment|null
     *
     * @internal
     */
    public function createHtmlFragmentForContext(
        \DOMElement $contextNode,
        string $html,
        \DOMDocument $targetDocument
    ): ?\DOMDocumentFragment {
        return null;
    }

    /**
     * Parse the already prepared HTML with a backend other than the libxml parser of this
     * class.
     *
     * This is the extension point that "Html5DomParser" uses. It is called after the input
     * repairs and after the flags that shape the output have been determined, so an
     * alternative backend inherits all of that and only replaces the parsing itself.
     *
     * @param string $html <p>The prepared HTML, not the input of the caller.</p>
     *
     * @return \DOMDocument|null <p>NULL to use the libxml parser of this class, which is what
     *                           this implementation always does.</p>
     *
     * @noinspection PhpUnusedParameterInspection
     */
    protected function createDOMDocumentFromPreparedHtml(string $html)
    {
        return null;
    }

    /**
     * Serialize a document whose input had no <html> wrapper.
     *
     * A subclass whose parser builds a complete document even for a fragment needs a
     * different rule here, see "Html5DomParser".
     *
     * @return string
     */
    protected function serializeDocumentWithoutHtmlWrapper(): string
    {
        return (string) $this->document->saveHTML($this->document->documentElement);
    }


    /**
     * @param \DOMNode $parentNode
     *
     * @return string
     */
    private function serializeChildNodes(\DOMNode $parentNode): string
    {
        $content = '';

        foreach ($parentNode->childNodes as $childNode) {
            $content .= $this->serializeNode($childNode);
        }

        return $content;
    }

    /**
     * @return bool
     */
    private function usesInternalWrapperDocument(): bool
    {
        return $this->document->documentElement instanceof \DOMElement
            && $this->document->documentElement->tagName === self::$domHtmlWrapperHelper;
    }

    /**
     * Older libxml preserves body-only fragments more faithfully when the whole
     * temporary document is serialized and fixHtmlOutput() removes the wrappers
     * afterwards. Head-only fragments still need root-element serialization, or
     * <meta charset=...> can trigger output re-encoding (e.g. utf-7).
     */
    private function isBodyOnlyHtmlFragmentDocument(): bool
    {
        $documentElement = $this->document->documentElement;
        if (!$documentElement instanceof \DOMElement || \strtolower($documentElement->tagName) !== 'html') {
            return false;
        }

        $head = $documentElement->getElementsByTagName('head')->item(0);
        $body = $documentElement->getElementsByTagName('body')->item(0);

        $hasHeadContent = $head instanceof \DOMElement && $head->childNodes->length > 0;
        $hasBodyContent = $body instanceof \DOMElement && $body->childNodes->length > 0;

        return !$hasHeadContent && $hasBodyContent;
    }

    private function shouldUseWholeDocumentSerializationForHtmlOnPhpLt8(): bool
    {
        if (\PHP_VERSION_ID >= 80000) {
            return false;
        }

        if ($this->usesInternalWrapperDocument()) {
            return true;
        }

        if (!$this->getIsDOMDocumentCreatedWithoutHtmlWrapper()) {
            return false;
        }

        $documentElement = $this->document->documentElement;
        if (!$documentElement instanceof \DOMElement) {
            return false;
        }

        return \strtolower($documentElement->tagName) !== 'html'
            || $this->isBodyOnlyHtmlFragmentDocument();
    }

    private function shouldUseWholeDocumentSerializationForInnerHtmlOnPhpLt8(): bool
    {
        return \PHP_VERSION_ID < 80000
            && (
                $this->usesInternalWrapperDocument()
                || $this->isBodyOnlyHtmlFragmentDocument()
            );
    }

    /**
     * Keep helper wrapper markers around detached child serialization so
     * fixHtmlOutput() does not trim leading/trailing fragment whitespace.
     *
     * @return string
     */
    private function serializeInternalWrapperContent(): string
    {
        if ($this->document->documentElement === null) {
            return '';
        }

        $wrapperTag = self::$domHtmlWrapperHelper;

        return '<' . $wrapperTag . '>'
            . $this->serializeChildNodes($this->document->documentElement)
            . '</' . $wrapperTag . '>';
    }

    /**
     * Parse the fragment inside the internal wrapper and count significant
     * direct children. This is more reliable than regex for fragments whose
     * top-level elements have attributes or nested markup.
     *
     * @param string $html
     * @param int    $optionsXml
     *
     * @return bool
     */
    private function hasMultipleTopLevelNodes(string $html, int $optionsXml): bool
    {
        $internalErrors = \libxml_use_internal_errors(true);
        try {
            \libxml_clear_errors();

            $xmlProbe = '<' . self::$domHtmlWrapperHelper . '>'
                . self::replaceToPreserveHtmlEntities($html)
                . '</' . self::$domHtmlWrapperHelper . '>';

            $simpleXml = \simplexml_load_string($xmlProbe, \SimpleXMLElement::class, $optionsXml);
            if ($simpleXml === false || \count(\libxml_get_errors()) > 0) {
                return false;
            }

            $wrapper = \dom_import_simplexml($simpleXml);
            if (!$wrapper instanceof \DOMElement) {
                return false;
            }

            return $this->countSignificantChildNodes($wrapper) > 1;
        } finally {
            \libxml_clear_errors();
            \libxml_use_internal_errors($internalErrors);
        }
    }

    /**
     * @param \DOMNode $node
     *
     * @return int
     */
    private function countSignificantChildNodes(\DOMNode $node): int
    {
        $count = 0;

        foreach ($node->childNodes as $childNode) {
            if (
                $childNode->nodeType === \XML_TEXT_NODE
                &&
                \trim($childNode->textContent) === ''
            ) {
                continue;
            }

            ++$count;
            if ($count > 1) {
                return $count;
            }
        }

        return $count;
    }

    /**
     * {@inheritdoc}
     */
    public function innerHtml(bool $multiDecodeNewHtmlEntity = false, bool $putBrokenReplacedBack = true): string
    {
        $text = '';

        // The content of a raw text element is not escaped, but its text node alone would be.
        $element = $this->createdFromNode ? $this->document->documentElement : null;
        if ($element && $this->entitiesResolvedByParser && self::hasOnlyText($element, self::RAW_TEXT_ELEMENTS)) {
            return self::putReplacedBackToPreserveHtmlEntities(\trim($element->textContent));
        }
        if ($element && !$this->entitiesResolvedByParser && self::hasOnlyText($element, self::getElementsWithText())) {
            $text = self::isSerializedAsRawText($element->tagName)
                ? $element->textContent
                : $this->serializeChildNodes($element);
            // the placeholder of a template script is not replaced yet, so its whitespace is not removed
            $html = $this->fixHtmlOutput(
                '<' . $element->tagName . '>' . \trim($text) . '</' . $element->tagName . '>',
                $multiDecodeNewHtmlEntity,
                $putBrokenReplacedBack
            );

            return (string) \preg_replace('~(?:^<[a-z]+>)|(?:</[a-z]+>$)~iD', '', $html);
        }

        if ($this->document->documentElement) {
            if ($this->shouldUseWholeDocumentSerializationForInnerHtmlOnPhpLt8()) {
                $text = $this->document->saveHTML();
            } elseif ($this->usesInternalWrapperDocument()) {
                $text = $this->serializeInternalWrapperContent();
            } else {
                $text = $this->serializeChildNodes($this->document->documentElement);
            }
        }

        if ($text === false) {
            $text = '';
        }

        $output = $this->fixHtmlOutput($text, $multiDecodeNewHtmlEntity, $putBrokenReplacedBack);

        return $output;
    }

    /**
     * Get dom node's plain text.
     *
     * HTML document plaintext should exclude raw-text container contents like
     * <script> and <style> while still preserving other text nodes in document
     * order (e.g. <title> content).
     *
     * @param bool $multiDecodeNewHtmlEntity
     *
     * @return string
     */
    public function text(bool $multiDecodeNewHtmlEntity = false): string
    {
        $parts = [];

        $xPath = new \DOMXPath($this->document);
        $textNodes = $xPath->query(
            \sprintf(
                '//text()[not(ancestor::script or ancestor::style or ancestor::%s)]',
                self::$domHtmlSpecialScriptHelper
            )
        );

        if ($textNodes !== false) {
            foreach ($textNodes as $textNode) {
                $parts[] = $textNode->nodeValue;
            }
        }

        return $this->fixTextOutput(\implode('', $parts), $multiDecodeNewHtmlEntity);
    }

    /**
     * Load HTML from string.
     *
     * @param string   $html
     * @param int|null $libXMLExtraOptions
     * @param bool     $useDefaultLibXMLOptions
     *
     * @return $this
     */
    public function loadHtml(string $html, $libXMLExtraOptions = null, $useDefaultLibXMLOptions = true): DomParserInterface
    {
        $this->document = $this->createDOMDocument($html, $libXMLExtraOptions, $useDefaultLibXMLOptions);

        return $this;
    }

    /**
     * Load HTML from file.
     *
     * @param string   $filePath
     * @param int|null $libXMLExtraOptions
     * @param bool     $useDefaultLibXMLOptions
     *
     * @throws \RuntimeException
     *
     * @return $this
     */
    public function loadHtmlFile(string $filePath, $libXMLExtraOptions = null, $useDefaultLibXMLOptions = true): DomParserInterface
    {
        if (!\preg_match("/^https?:\/\//i", $filePath)) {
            if (!\file_exists($filePath)) {
                throw new \RuntimeException('File ' . $filePath . ' not found');
            }

            if (!\is_file($filePath)) {
                throw new \RuntimeException('Could not load file ' . $filePath);
            }
        }

        try {
            if (\class_exists('\voku\helper\UTF8')) {
                $html = \voku\helper\UTF8::file_get_contents($filePath);
            } else {
                $html = \file_get_contents($filePath);
            }
        } catch (\Exception $e) {
            throw new \RuntimeException('Could not load file ' . $filePath);
        }

        if ($html === false) {
            throw new \RuntimeException('Could not load file ' . $filePath);
        }

        return $this->loadHtml($html, $libXMLExtraOptions, $useDefaultLibXMLOptions);
    }

    /**
     * Get the HTML as XML or plain XML if needed.
     *
     * @param bool $multiDecodeNewHtmlEntity
     * @param bool $htmlToXml
     * @param bool $removeXmlHeader
     * @param int  $options
     *
     * @return string
     */
    public function xml(
        bool $multiDecodeNewHtmlEntity = false,
        bool $htmlToXml = true,
        bool $removeXmlHeader = true,
        int $options = \LIBXML_NOEMPTYTAG
    ): string {
        $xml = $this->document->saveXML(null, $options);
        if ($xml === false) {
            return '';
        }

        if ($removeXmlHeader) {
            $xml = \ltrim((string) \preg_replace('/<\?xml.*\?>/', '', $xml));
        }

        $xml = $this->decodeEscapedRawText($xml, true);

        if ($htmlToXml) {
            $return = $this->fixHtmlOutput($xml, $multiDecodeNewHtmlEntity);
        } else {
            $xml = $this->decodeHtmlEntity($xml, $multiDecodeNewHtmlEntity);

            $return = self::putReplacedBackToPreserveHtmlEntities($xml);
        }

        return $return;
    }

    /**
     * @param string $selector
     * @param int    $idx
     *
     * @return SimpleHtmlDomInterface|SimpleHtmlDomInterface[]|SimpleHtmlDomNodeInterface<SimpleHtmlDomInterface>
     */
    public function __invoke($selector, $idx = null)
    {
        return $this->find($selector, $idx);
    }

    /**
     * @return bool
     */
    public function getIsDOMDocumentCreatedWithoutHeadWrapper(): bool
    {
        return $this->isDOMDocumentCreatedWithoutHeadWrapper;
    }

    /**
     * @return bool
     */
    public function getIsDOMDocumentCreatedWithoutPTagWrapper(): bool
    {
        return $this->isDOMDocumentCreatedWithoutPTagWrapper;
    }

    /**
     * @return bool
     */
    public function getIsDOMDocumentCreatedWithoutHtml(): bool
    {
        return $this->isDOMDocumentCreatedWithoutHtml;
    }

    /**
     * @return bool
     */
    public function getIsDOMDocumentCreatedWithoutBodyWrapper(): bool
    {
        return $this->isDOMDocumentCreatedWithoutBodyWrapper;
    }

    /**
     * @return bool
     */
    public function getIsDOMDocumentCreatedWithMultiRoot(): bool
    {
        return $this->isDOMDocumentCreatedWithMultiRoot;
    }

    /**
     * @return bool
     */
    public function getIsDOMDocumentCreatedWithoutHtmlWrapper(): bool
    {
        return $this->isDOMDocumentCreatedWithoutHtmlWrapper;
    }

    /**
     * @return bool
     */
    public function getIsDOMDocumentCreatedWithoutWrapper(): bool
    {
        return $this->isDOMDocumentCreatedWithoutWrapper;
    }

    /**
     * @return bool
     */
    public function getIsDOMDocumentCreatedWithFakeEndScript(): bool
    {
        return $this->isDOMDocumentCreatedWithFakeEndScript;
    }

    /**
     * @param string $html
     *
     * @return string
     */
    protected function keepBrokenHtml(string $html): string
    {
        do {
            $original = $html;

            $html = (string) \preg_replace_callback(
                '/(?<start>.*)<(?<element_start>[a-z]+)(?<element_start_addon> [^>]*)?>(?<value>.*?)<\/(?<element_end>\2)>(?<end>.*)/sui',
                static function ($matches) {
                    return $matches['start'] .
                        '°lt_simple_html_dom__voku_°' . $matches['element_start'] . $matches['element_start_addon'] . '°gt_simple_html_dom__voku_°' .
                        $matches['value'] .
                        '°lt/_simple_html_dom__voku_°' . $matches['element_end'] . '°gt_simple_html_dom__voku_°' .
                        $matches['end'];
                },
                $html
            );
        } while ($original !== $html);

        do {
            $original = $html;

            $html = (string) \preg_replace_callback(
                '/(?<start>[^<]*)?(?<broken>(?:<\/\w+(?:\s+\w+=\"[^"]+\")*+[^<]+>)+)(?<end>.*)/u',
                function ($matches) {
                    $matches['broken'] = \str_replace(
                        ['°lt/_simple_html_dom__voku_°', '°lt_simple_html_dom__voku_°', '°gt_simple_html_dom__voku_°'],
                        ['</', '<', '>'],
                        $matches['broken']
                    );

                    return $matches['start'] . $this->createPlaceholder($matches['broken']) . $matches['end'];
                },
                $html
            );
        } while ($original !== $html);

        return \str_replace(
            ['°lt/_simple_html_dom__voku_°', '°lt_simple_html_dom__voku_°', '°gt_simple_html_dom__voku_°'],
            ['</', '<', '>'],
            $html
        );
    }

    /**
     * workaround for bug: https://bugs.php.net/bug.php?id=74628
     *
     * @param string $html
     *
     * @return void
     */
    protected function keepSpecialSvgTags(string &$html)
    {
        // regEx for e.g.: [mask-image:url('data:image/svg+xml;utf8,<svg viewBox="0 0 100 100" xmlns="http://www.w3.org/2000/svg">...</svg>')]
        /** @noinspection HtmlDeprecatedTag */
        $regExSpecialSvg = '/\((["\'])?(?<start>data:image\/svg.*)<svg(?<attr>[^>]*?)>(?<content>.*)<\/svg>\1\)/isU';
        $htmlTmp = \preg_replace_callback(
            $regExSpecialSvg,
            function ($svgs) {
                $content = '<svg' . $svgs['attr'] . '>' . $svgs['content'] . '</svg>';

                return '(' . $svgs[1] . $svgs['start'] . $this->createPlaceholder($content) . $svgs[1] . ')';
            },
            $html
        );

        if ($htmlTmp !== null) {
            $html = $htmlTmp;
        }
    }

    /**
     * @param string $html
     *
     * @return void
     */
    protected function keepSpecialScriptTags(string &$html)
    {
        // regEx for e.g.: [<script id="elements-image-1" type="text/html">...</script>]
        $tags = \implode('|', \array_map(
            static function ($value) {
                return \preg_quote($value, '/');
            },
            $this->specialScriptTags
        ));
        $attributes = self::QUOTED_ATTRIBUTE_VALUE_PATTERN . '|[^>]';
        $html = self::replaceScripts(
            $html,
            '/<script (?=(?>' . $attributes . ')*?type=["\']?(?:' . $tags . '))(?:' . $attributes . ')*+>/i',
            function (string $startTag, string $content, string $endTag): string {
                // a copy of a document has the signed content, where the logic is not visible
                $content = self::restorePlaceholderContent($content);

                // Check for logic in special script tags containing EJS/ERB-style template syntax
                // (e.g. <% ... %> blocks), because often this looks like non-valid html in the template itself.
                foreach ($this->templateLogicSyntaxInSpecialScriptTags as $logicSyntaxInSpecialScriptTag) {
                    if (\strpos($content, $logicSyntaxInSpecialScriptTag) !== false) {
                        // remove the html5 fallback
                        $content = \str_replace('<\/', '</', $content);

                        return $startTag . $this->createPlaceholder($content) . $endTag;
                    }
                }

                // remove the html5 fallback
                $specialNonScript = \str_replace('<\/', '</', $startTag . $content);

                return '<' . self::$domHtmlSpecialScriptHelper . \substr($specialNonScript, \strlen('<script'))
                       . '</' . self::$domHtmlSpecialScriptHelper . '>';
            }
        );
    }

    /**
     * @param bool $keepBrokenHtml
     *
     * @return $this
     */
    public function useKeepBrokenHtml(bool $keepBrokenHtml): DomParserInterface
    {
        $this->keepBrokenHtml = $keepBrokenHtml;

        return $this;
    }

    /**
     * @param string[] $templateLogicSyntaxInSpecialScriptTags
     *
     * @return $this
     */
    public function overwriteTemplateLogicSyntaxInSpecialScriptTags(array $templateLogicSyntaxInSpecialScriptTags): DomParserInterface
    {
        foreach ($templateLogicSyntaxInSpecialScriptTags as $tmp) {
            // @phpstan-ignore function.alreadyNarrowedType (runtime guard kept for public API validation)
            if (!\is_string($tmp)) {
                throw new \InvalidArgumentException('setTemplateLogicSyntaxInSpecialScriptTags only allows string[]');
            }
        }

        $this->templateLogicSyntaxInSpecialScriptTags = $templateLogicSyntaxInSpecialScriptTags;

        return $this;
    }

    /**
     * @param string[] $specialScriptTags
     *
     * @return $this
     */
    public function overwriteSpecialScriptTags(array $specialScriptTags): DomParserInterface
    {
        foreach ($specialScriptTags as $tag) {
            // @phpstan-ignore function.alreadyNarrowedType (runtime guard kept for public API validation)
            if (!\is_string($tag)) {
                throw new \InvalidArgumentException('SpecialScriptTags only allows string[]');
            }
        }

        $this->specialScriptTags = $specialScriptTags;

        return $this;
    }

    /**
     * @param callable $callbackXPathBeforeQuery
     *
     * @phpstan-param callable(string $cssSelectorString, string $xPathString,\DOMXPath,\voku\helper\HtmlDomParser): string $callbackXPathBeforeQuery
     *
     * @return $this
     */
    public function setCallbackXPathBeforeQuery(callable $callbackXPathBeforeQuery): self
    {
        $this->callbackXPathBeforeQuery = $callbackXPathBeforeQuery;

        return $this;
    }

    /**
     * @param callable $callbackBeforeCreateDom
     *
     * @phpstan-param callable(string $htmlString, \voku\helper\HtmlDomParser): string $callbackBeforeCreateDom
     *
     * @return $this
     */
    public function setCallbackBeforeCreateDom(callable $callbackBeforeCreateDom): self
    {
        $this->callbackBeforeCreateDom = $callbackBeforeCreateDom;

        return $this;
    }
}
