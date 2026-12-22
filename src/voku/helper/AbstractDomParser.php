<?php

declare(strict_types=1);

namespace voku\helper;

abstract class AbstractDomParser implements DomParserInterface
{
    /**
     * libxml cuts a text of 10 MB, together with everything behind it.
     */
    private const MAX_TEXT_LENGTH_FOR_LIBXML = 9000000;

    /**
     * Regular expression (delimiter "/") for a quoted attribute value, in which ">" is not the end of the tag.
     */
    protected const QUOTED_ATTRIBUTE_VALUE_PATTERN = '=\s*+(?:"[^"]*+"|\'[^\']*+\')';

    /**
     * @var string
     */
    // Keep this helper tag non-hyphenated: older libxml HTML serializers treat
    // unknown hyphenated elements as block-level and inject formatting newlines.
    protected static $domHtmlWrapperHelper = 'simplevokuwrapper';

    /**
     * @var string
     */
    protected static $domHtmlBrokenHtmlHelper = 'simplevokubroken';

    /**
     * @var string
     */
    protected static $domHtmlSpecialScriptHelper = 'simplevokuspecialscript';

    /**
     * @var array<string, array<int, string>>
     */
    protected static $domBrokenReplaceHelper = [];

    /**
     * @var string[][]
     */
    protected static $domLinkReplaceHelper = [
        'orig' => ['[', ']', '{', '}'],
        'tmp'  => [
            'SHDOM_SQUARE_BRACKET_LEFT',
            'SHDOM_SQUARE_BRACKET_RIGHT',
            'SHDOM_BRACKET_LEFT',
            'SHDOM_BRACKET_RIGHT',
        ],
    ];

    /**
     * @var string[][]
     */
    protected static $domReplaceHelper = [
        'orig' => ['&', '|', '+', '%', '@', '<html ⚡'],
        'tmp'  => [
            'SHDOM_AMP',
            'SHDOM_PIPE',
            'SHDOM_PLUS',
            'SHDOM_PERCENT',
            'SHDOM_AT',
            '<html SHDOM_GOOGLE_AMP="true"',
        ],
    ];

    /**
     * Placeholder for a "<" that is followed by a replaced character, see
     * "protectLessThanBeforeSymbols()".
     *
     * @var string
     */
    private static $domLessThanHelper = 'SHDOM_LESS_THAN';

    /**
     * Placeholders for characters of a text that have to be escaped in HTML, although the
     * serializer would not do it. In plain text they are just the character.
     *
     * @var string[]
     */
    protected static $domEscapedTextHelper = [
        '&' => 'SHDOM_ESCAPED_AMP',
        '<' => 'SHDOM_ESCAPED_LESS_THAN',
    ];

    /**
     * @var callable|null
     *
     * @phpstan-var null|callable(array{0: \voku\helper\XmlDomParser|\voku\helper\HtmlDomParser}): void
     */
    protected static $callback;

    /**
     * @var string[]
     */
    protected static $functionAliases = [];

    /**
     * @var string[]
     */
    protected $dynamicDomBrokenReplaceHelperKeys = [];

    /**
     * The original content of the placeholders in the HTML that is about to be parsed, or NULL
     * if there is no document to move it into.
     *
     * @var array<string, string>|null
     */
    private $placeholders;

    /**
     * Signs the content in the document, so that a text of the input can not be taken for it.
     *
     * @var string
     */
    private static $placeholderKey = '';

    /**
     * The start of the signed content. It is random too, so that a text of the input is not even
     * checked, because that would be slow for a text with many of them.
     *
     * @var string
     */
    private static $placeholderPrefix = '';

    /**
     * Use short placeholders until "movePlaceholderContentIntoDocument()" is called.
     *
     * @return void
     */
    protected function startPlaceholders()
    {
        $this->placeholders = [];
    }

    /**
     * Replace content that the parser would break.
     *
     * @param string $original
     *
     * @return string
     */
    protected function createPlaceholder(string $original): string
    {
        // a document that was created from another one can have the signed content in its scripts
        $original = self::restorePlaceholderContent($original);
        if ($this->placeholders === null) {
            return self::signPlaceholderContent($original);
        }

        // the content can already have placeholders, e.g. for broken HTML in a script
        $original = \preg_replace_callback(
            self::getPlaceholderPattern(),
            function (array $matches): string {
                return $this->placeholders[$matches[0]] ?? $matches[0];
            },
            $original
        ) ?? $original;

        // short, because libxml cuts names after 100 characters
        $token = self::$domHtmlBrokenHtmlHelper . \bin2hex(\random_bytes(8));
        $this->placeholders[$token] = $original;

        return $token;
    }

    /**
     * @return string
     */
    private static function getPlaceholderPattern(): string
    {
        return '/' . self::$domHtmlBrokenHtmlHelper . '[0-9a-f]{16}/';
    }

    /**
     * Replace the placeholders in the parsed document by the signed content itself, so that it
     * exists as long as the document and also in every copy of it.
     *
     * @param \DOMDocument $document
     *
     * @return void
     */
    protected function movePlaceholderContentIntoDocument(\DOMDocument $document)
    {
        $placeholders = $this->placeholders ?? [];
        $this->placeholders = null;
        if ($placeholders === []) {
            return;
        }

        $missing = $placeholders;
        $filter = '[contains(., "' . self::$domHtmlBrokenHtmlHelper . '")]';
        $nodes = (new \DOMXPath($document))->query('//text()' . $filter . ' | //comment()' . $filter . ' | //@*' . $filter);
        foreach ($nodes === false ? [] : \iterator_to_array($nodes) as $node) {
            // the value of an attribute is held by text nodes
            foreach ($node instanceof \DOMAttr ? \iterator_to_array($node->childNodes) : [$node] as $dataNode) {
                if (!$dataNode instanceof \DOMCharacterData) {
                    continue;
                }

                $dataNode->data = (string) \preg_replace_callback(
                    self::getPlaceholderPattern(),
                    static function (array $matches) use ($placeholders, &$missing): string {
                        if (!isset($placeholders[$matches[0]])) {
                            return $matches[0];
                        }

                        unset($missing[$matches[0]]);

                        return self::signPlaceholderContent($placeholders[$matches[0]]);
                    },
                    $dataNode->data
                );
            }
        }

        // e.g. broken HTML inside of a tag, where the placeholder is the name of an attribute
        foreach ($missing as $token => $original) {
            $this->registerDynamicDomBrokenReplaceHelper($original, $token);
        }
    }

    /**
     * The result has no character with a special meaning in HTML, not even in a comment ("--").
     *
     * @param string $content
     *
     * @return string
     */
    private static function signPlaceholderContent(string $content): string
    {
        if (self::$placeholderKey === '') {
            self::$placeholderKey = \random_bytes(32);
            self::$placeholderPrefix = self::$domHtmlBrokenHtmlHelper . \bin2hex(\random_bytes(16));
        }

        return self::$placeholderPrefix
               . self::getPlaceholderSignature($content)
               . \strtr(\base64_encode($content), '+/=', '_.~')
               . '~';
    }

    /**
     * @param string $content
     *
     * @return string <p>64 characters</p>
     */
    private static function getPlaceholderSignature(string $content): string
    {
        return \hash_hmac('sha256', $content, self::$placeholderKey);
    }

    /**
     * @param string $html
     *
     * @return string
     */
    protected static function restorePlaceholders(string $html): string
    {
        $html = self::restorePlaceholderContent($html);

        if (!empty(self::$domBrokenReplaceHelper['tmp'])) {
            $html = \str_ireplace(self::$domBrokenReplaceHelper['tmp'], self::$domBrokenReplaceHelper['orig'], $html);
        }

        return $html;
    }

    /**
     * Restore the content from "movePlaceholderContentIntoDocument()".
     *
     * @param string $html
     *
     * @return string
     */
    protected static function restorePlaceholderContent(string $html): string
    {
        if (self::$placeholderPrefix === '') {
            return $html;
        }

        $result = '';
        $position = 0;
        $offset = 0;
        while (($start = \strpos($html, self::$placeholderPrefix, $offset)) !== false) {
            $offset = $start + \strspn($html, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_.', $start);

            // only the last prefix can belong to the content that ends here
            $start += (int) \strrpos(\substr($html, $start, $offset - $start), self::$placeholderPrefix);
            $signatureStart = $start + \strlen(self::$placeholderPrefix);
            $contentLength = \max(0, $offset - $signatureStart - 64);

            $content = (string) \base64_decode(\strtr((string) \substr($html, $signatureStart + 64, $contentLength), '_.', '+/'), true);
            $end = \str_repeat('~', (3 - \strlen($content) % 3) % 3 + 1);
            if (
                \substr($html, $offset, \strlen($end)) !== $end
                ||
                !\hash_equals(self::getPlaceholderSignature($content), \substr($html, $signatureStart, 64))
            ) {
                continue;
            }

            $result .= \substr($html, $position, $start - $position) . $content;
            $position = $offset += \strlen($end);
        }

        return $position === 0 ? $html : $result . \substr($html, $position);
    }

    /**
     * Remove the current parser instance's dynamic placeholder mappings from
     * the shared replacement table before reparsing this parser instance.
     *
     * @return void
     */
    protected function resetDynamicDomHelpers()
    {
        if (empty($this->dynamicDomBrokenReplaceHelperKeys)) {
            return;
        }

        foreach ($this->dynamicDomBrokenReplaceHelperKeys as $token) {
            // only one of them, because another document can have the same content
            $index = \array_search($token, self::$domBrokenReplaceHelper['tmp'] ?? [], true);
            if ($index !== false) {
                unset(self::$domBrokenReplaceHelper['tmp'][$index], self::$domBrokenReplaceHelper['orig'][$index]);
            }
        }

        if (empty(self::$domBrokenReplaceHelper['tmp'])) {
            self::$domBrokenReplaceHelper = [];
        } else {
            self::$domBrokenReplaceHelper['tmp'] = \array_values(self::$domBrokenReplaceHelper['tmp']);
            self::$domBrokenReplaceHelper['orig'] = \array_values(self::$domBrokenReplaceHelper['orig']);
        }

        $this->dynamicDomBrokenReplaceHelperKeys = [];
    }

    /**
     * @param string $original
     * @param string $token
     *
     * @return void
     */
    protected function registerDynamicDomBrokenReplaceHelper(string $original, string $token)
    {
        self::$domBrokenReplaceHelper['orig'][] = $original;
        self::$domBrokenReplaceHelper['tmp'][] = $token;
        $this->dynamicDomBrokenReplaceHelperKeys[] = $token;
    }

    /**
     * @var \DOMDocument
     */
    protected $document;

    /**
     * @var string
     */
    protected $encoding = 'UTF-8';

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
    abstract public static function __callStatic($name, $arguments);

    public function __clone()
    {
        $this->document = clone $this->document;

        // the clone needs its own entries, because loading another document removes them
        $tokens = $this->dynamicDomBrokenReplaceHelperKeys;
        $this->dynamicDomBrokenReplaceHelperKeys = [];
        foreach ($tokens as $token) {
            $index = \array_search($token, self::$domBrokenReplaceHelper['tmp'] ?? [], true);
            if ($index !== false) {
                $this->registerDynamicDomBrokenReplaceHelper(self::$domBrokenReplaceHelper['orig'][$index], $token);
            }
        }
    }

    /**
     * @param string $name
     *
     * @return string|null
     */
    abstract public function __get($name);

    /**
     * @return string
     */
    abstract public function __toString();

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
     *
     * @return \DOMDocument
     */
    abstract protected function createDOMDocument(string $html, $libXMLExtraOptions = null): \DOMDocument;

    /**
     * @param string $content
     * @param bool   $multiDecodeNewHtmlEntity
     *
     * @return string
     */
    protected function decodeHtmlEntity(string $content, bool $multiDecodeNewHtmlEntity): string
    {
        do {
            $content_compare = $content;

            if (\class_exists('\voku\helper\UTF8')) {
                // "UTF8::rawurldecode()" also decodes the escapes of JavaScript / JSON ("\uXXXX", "%uXXXX"), but
                // they are only text in HTML, and a decoded "<" would be live markup. The null byte hides them
                // from the decoder and is not ambiguous, because a document cannot contain one.
                $content = \str_replace(['\u', '%u'], ["\\\0u", "%\0u"], $content);
                $content = UTF8::rawurldecode($content, false);
                $content = \str_replace(["\\\0u", "%\0u"], ['\u', '%u'], $content);
            } else {
                $content = \rawurldecode(
                    \html_entity_decode(
                        $content,
                        \ENT_QUOTES | \ENT_HTML5
                    )
                );
            }
        } while ($multiDecodeNewHtmlEntity && $content_compare !== $content);

        return $content;
    }

    /**
     * Find list of nodes with a CSS selector.
     *
     * @param string   $selector
     * @param int|null $idx
     *
     * @return mixed
     */
    abstract public function find(string $selector, $idx = null);

    /**
     * Find nodes with a CSS selector.
     *
     * @param string $selector
     *
     * @return mixed
     */
    abstract public function findMulti(string $selector);

    /**
     * Find nodes with a CSS selector or false, if no element is found.
     *
     * @param string $selector
     *
     * @return mixed
     */
    abstract public function findMultiOrFalse(string $selector);

    /**
     * Find nodes with a CSS selector or null, if no element is found.
     *
     * @param string $selector
     *
     * @return mixed
     */
    abstract public function findMultiOrNull(string $selector);

    /**
     * Find one node with a CSS selector.
     *
     * @param string $selector
     *
     * @return mixed
     */
    abstract public function findOne(string $selector);

    /**
     * Find one node with a CSS selector or false, if no element is found.
     *
     * @param string $selector
     *
     * @return mixed
     */
    abstract public function findOneOrFalse(string $selector);

    /**
     * Find one node with a CSS selector or null, if no element is found.
     *
     * @param string $selector
     *
     * @return mixed
     */
    abstract public function findOneOrNull(string $selector);

    /**
     * @return \DOMDocument
     */
    public function getDocument(): \DOMDocument
    {
        return $this->document;
    }

    /**
     * Get dom node's outer html.
     *
     * @param bool $multiDecodeNewHtmlEntity
     * @param bool $putBrokenReplacedBack
     *
     * @return string
     */
    abstract public function html(bool $multiDecodeNewHtmlEntity = false, bool $putBrokenReplacedBack = true): string;

    /**
     * Get dom node's inner html.
     *
     * @param bool $multiDecodeNewHtmlEntity
     * @param bool $putBrokenReplacedBack
     *
     * @return string
     */
    public function innerHtml(bool $multiDecodeNewHtmlEntity = false, bool $putBrokenReplacedBack = true): string
    {
        // init
        $text = '';

        if ($this->document->documentElement) {
            foreach ($this->document->documentElement->childNodes as $node) {
                $text .= $this->document->saveHTML($node);
            }
        }

        return $this->fixHtmlOutput($text, $multiDecodeNewHtmlEntity, $putBrokenReplacedBack);
    }

    /**
     * Get dom node's inner html.
     *
     * @param bool $multiDecodeNewHtmlEntity
     *
     * @return string
     */
    public function innerXml(bool $multiDecodeNewHtmlEntity = false): string
    {
        // init
        $text = '';

        if ($this->document->documentElement) {
            foreach ($this->document->documentElement->childNodes as $node) {
                $text .= $this->document->saveXML($node);
            }
        }

        return $this->fixHtmlOutput($text, $multiDecodeNewHtmlEntity);
    }

    /**
     * Load HTML from string.
     *
     * @param string   $html
     * @param int|null $libXMLExtraOptions
     *
     * @return DomParserInterface
     */
    abstract public function loadHtml(string $html, $libXMLExtraOptions = null): DomParserInterface;

    /**
     * Load HTML from file.
     *
     * @param string   $filePath
     * @param int|null $libXMLExtraOptions
     *
     * @throws \RuntimeException
     *
     * @return DomParserInterface
     */
    abstract public function loadHtmlFile(string $filePath, $libXMLExtraOptions = null): DomParserInterface;

    /**
     * Save the html-dom as string.
     *
     * @param string $filepath
     *
     * @return string
     */
    public function save(string $filepath = ''): string
    {
        $string = $this->html();
        if ($filepath !== '') {
            \file_put_contents($filepath, $string, \LOCK_EX);
        }

        return $string;
    }

    /**
     * @param callable $functionName
     *
     * @phpstan-param callable(array{0: \voku\helper\XmlDomParser|\voku\helper\HtmlDomParser}): void $functionName
     *
     * @return void
     */
    public function set_callback($functionName)
    {
        static::$callback = $functionName;
    }

    /**
     * Get dom node's plain text.
     *
     * @param bool $multiDecodeNewHtmlEntity
     *
     * @return string
     */
    public function text(bool $multiDecodeNewHtmlEntity = false): string
    {
        return $this->fixHtmlOutput(self::restoreEscapedText($this->document->textContent), $multiDecodeNewHtmlEntity);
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

        if ($htmlToXml) {
            $return = $this->fixHtmlOutput($xml, $multiDecodeNewHtmlEntity);
        } else {
            $xml = $this->decodeHtmlEntity($xml, $multiDecodeNewHtmlEntity);

            $return = self::putReplacedBackToPreserveHtmlEntities($xml);
        }

        return $return;
    }

    /**
     * Get the encoding to use.
     *
     * @return string
     */
    protected function getEncoding(): string
    {
        return $this->encoding;
    }

    /**
     * workaround for bug: https://bugs.php.net/bug.php?id=74628
     *
     * @param string $html
     *
     * @return void
     */
    protected function html5FallbackForScriptTags(string &$html)
    {
        // Normalize self-closing <script ... /> to <script ...></script> so
        // that the regex below does not treat the self-closing form as an
        // opening tag whose "content" extends to the next </script>.
        $html = \preg_replace(
            '/<script(?=[\s\/])((?:' . self::QUOTED_ATTRIBUTE_VALUE_PATTERN . '|[^>\/=]++|=|\/(?!>))*+)\/>/',
            '<script$1></script>',
            $html
        ) ?? $html;

        // regEx for e.g.: [<script id="elements-image-2">]
        $regExStartTag = '/<script(?=[\s\/>])(?:' . self::QUOTED_ATTRIBUTE_VALUE_PATTERN . '|[^>=]++|=)*+>/i';

        $html = self::replaceScripts(
            $html,
            $regExStartTag,
            function (string $startTag, string $content, string $endTag): string {
                $isTooLong = self::isTooLongForLibxml($content);
                if ($isTooLong === false && \strpos($content, '<') === false) {
                    return $startTag . $content . $endTag;
                }

                // Any <\/ already present is left untouched because str_replace('</', ...) only
                // matches the two-char sequence '<' + '/' and '<\/' has '\' in between.
                $escapedContent = \str_replace('</', '<\/', $content);

                // On PHP < 8.0, older libxml's HTML parser can mishandle <\/ inside
                // <script> content, causing content after the sequence to leak outside
                // the element. Use a placeholder to protect the content, so that loadHTML()
                // receives safe input.
                if (\PHP_VERSION_ID < 80000 || $isTooLong) {
                    $escapedContent = $this->createPlaceholder($escapedContent);
                }

                return $startTag . $escapedContent . '</script>';
            },
            true
        );
    }

    /**
     * The placeholders for special characters, see "replaceToPreserveHtmlEntities()", make a text longer.
     *
     * @param string $script
     *
     * @return bool
     */
    private static function isTooLongForLibxml(string $script): bool
    {
        $length = \strlen($script) + \substr_count($script, '<') * \strlen(self::$domLessThanHelper);
        foreach ([self::$domLinkReplaceHelper, self::$domReplaceHelper] as $helper) {
            foreach ($helper['orig'] as $index => $symbol) {
                $length += \substr_count($script, $symbol) * \strlen($helper['tmp'][$index]);
            }
        }

        return $length > self::MAX_TEXT_LENGTH_FOR_LIBXML;
    }

    /**
     * Replace scripts via callback. The end tag is searched separately, because a regular expression
     * for the whole script would hit "pcre.backtrack_limit" if the script is big enough.
     *
     * @param string   $html
     * @param string   $regExStartTag
     * @param callable $callback      <p>Gets the start tag, the content and the end tag, returns the new html.</p>
     * @param bool     $withUnclosed  <p>Also for a script without an end tag, if libxml would cut it.</p>
     *
     * @phpstan-param callable(string, string, string): string $callback
     *
     * @return string
     */
    protected static function replaceScripts(string $html, string $regExStartTag, callable $callback, bool $withUnclosed = false): string
    {
        $result = '';
        $position = 0;

        while (\preg_match($regExStartTag, $html, $startTag, \PREG_OFFSET_CAPTURE, $position) === 1) {
            $contentPosition = $startTag[0][1] + \strlen($startTag[0][0]);

            // without an end tag, there is none for the scripts behind it either
            if (\preg_match('/<\/script(?=[\s\/>])[^<>]*>/i', $html, $endTag, \PREG_OFFSET_CAPTURE, $contentPosition) !== 1) {
                $content = $withUnclosed ? (string) \substr($html, $contentPosition) : '';
                if (!self::isTooLongForLibxml($content)) {
                    break;
                }

                return $result . \substr($html, $position, $startTag[0][1] - $position) . $callback($startTag[0][0], $content, '</script>');
            }

            $result .= \substr($html, $position, $startTag[0][1] - $position)
                       . $callback(
                           $startTag[0][0],
                           (string) \substr($html, $contentPosition, $endTag[0][1] - $contentPosition),
                           $endTag[0][0]
                       );
            $position = $endTag[0][1] + \strlen($endTag[0][0]);
        }

        return $result . \substr($html, $position);
    }

    /**
     * @param string $html
     *
     * @return string
     */
    public static function putReplacedBackToPreserveHtmlEntities(string $html, bool $putBrokenReplacedBack = true): string
    {
        static $DOM_REPLACE__HELPER_CACHE = null;
        static $RARE_REPLACE__HELPER_CACHE = [];

        if ($DOM_REPLACE__HELPER_CACHE === null) {
            $RARE_REPLACE__HELPER_CACHE['tmp'] = \array_values(self::$domEscapedTextHelper);
            $RARE_REPLACE__HELPER_CACHE['orig'] = ['&amp;', '&lt;'];

            // The "<" is only restored together with the symbol behind it. The placeholder may also
            // be part of the content, and there "<" + "img" would create an element.
            foreach ([self::$domLinkReplaceHelper, self::$domReplaceHelper] as $helper) {
                foreach ($helper['orig'] as $index => $symbol) {
                    if (\strlen($symbol) === 1) {
                        $RARE_REPLACE__HELPER_CACHE['tmp'][] = self::$domLessThanHelper . $helper['tmp'][$index];
                        $RARE_REPLACE__HELPER_CACHE['orig'][] = '<' . $symbol;
                    }
                }
            }

            $DOM_REPLACE__HELPER_CACHE['tmp'] = \array_merge(
                self::$domLinkReplaceHelper['tmp'],
                self::$domReplaceHelper['tmp']
            );
            $DOM_REPLACE__HELPER_CACHE['orig'] = \array_merge(
                self::$domLinkReplaceHelper['orig'],
                self::$domReplaceHelper['orig']
            );

            $DOM_REPLACE__HELPER_CACHE['tmp']['html_wrapper__start'] = '<' . self::$domHtmlWrapperHelper . '>';
            $DOM_REPLACE__HELPER_CACHE['tmp']['html_wrapper__end'] = '</' . self::$domHtmlWrapperHelper . '>';

            $DOM_REPLACE__HELPER_CACHE['orig']['html_wrapper__start'] = '';
            $DOM_REPLACE__HELPER_CACHE['orig']['html_wrapper__end'] = '';

            $DOM_REPLACE__HELPER_CACHE['tmp']['html_wrapper__start_broken'] = self::$domHtmlWrapperHelper . '>';
            $DOM_REPLACE__HELPER_CACHE['tmp']['html_wrapper__end_broken'] = '</' . self::$domHtmlWrapperHelper;

            $DOM_REPLACE__HELPER_CACHE['orig']['html_wrapper__start_broken'] = '';
            $DOM_REPLACE__HELPER_CACHE['orig']['html_wrapper__end_broken'] = '';

            $DOM_REPLACE__HELPER_CACHE['tmp']['html_special_script__start'] = '<' . self::$domHtmlSpecialScriptHelper;
            $DOM_REPLACE__HELPER_CACHE['tmp']['html_special_script__end'] = '</' . self::$domHtmlSpecialScriptHelper . '>';

            $DOM_REPLACE__HELPER_CACHE['orig']['html_special_script__start'] = '<script';
            $DOM_REPLACE__HELPER_CACHE['orig']['html_special_script__end'] = '</script>';

            $DOM_REPLACE__HELPER_CACHE['tmp']['html_special_script__start_broken'] = self::$domHtmlSpecialScriptHelper;
            $DOM_REPLACE__HELPER_CACHE['tmp']['html_special_script__end_broken'] = '</' . self::$domHtmlSpecialScriptHelper;

            $DOM_REPLACE__HELPER_CACHE['orig']['html_special_script__start_broken'] = 'script';
            $DOM_REPLACE__HELPER_CACHE['orig']['html_special_script__end_broken'] = '</script';
        }

        if ($putBrokenReplacedBack === true) {
            $html = self::restorePlaceholders($html);
        }

        if (\stripos($html, 'LESS_THAN') !== false || \stripos($html, self::$domEscapedTextHelper['&']) !== false) {
            $html = \str_ireplace($RARE_REPLACE__HELPER_CACHE['tmp'], $RARE_REPLACE__HELPER_CACHE['orig'], $html);
        }

        return \str_ireplace($DOM_REPLACE__HELPER_CACHE['tmp'], $DOM_REPLACE__HELPER_CACHE['orig'], $html);
    }

    /**
     * @param string $html
     *
     * @return string
     */
    public static function replaceToPreserveHtmlEntities(string $html): string
    {
        // "<html ⚡" is a tag, and a "[" is only replaced in a link, see below
        $html = self::protectLessThanBeforeSymbols($html, ['&', '|', '+', '%', '@']);

        if (\strpos($html, 'http') !== false) {
            // regEx for e.g.: [https://www.domain.de/foo.php?foobar=1&email=lars%40moelleken.org&guid=test1233312&{{foo}}#foo]
            // (every link is replaced in place, a search for each link in the whole string would be slow)
            $html = \preg_replace_callback(
                '/(<(?=\[))?(\[?\bhttps?:\/\/[^\s<>]+(?:\(\w+\)|[^[:punct:]\s]|\/|}|]))/i',
                static function (array $matches): string {
                    return ($matches[1] === '' ? '' : self::$domLessThanHelper) . \str_replace(
                        self::$domLinkReplaceHelper['orig'],
                        self::$domLinkReplaceHelper['tmp'],
                        $matches[2]
                    );
                },
                $html
            ) ?? $html;
        }

        return \str_replace(self::$domReplaceHelper['orig'], self::$domReplaceHelper['tmp'], $html);
    }

    /**
     * Like "replaceToPreserveHtmlEntities()", but for a text that is written into the DOM: it is not
     * HTML, so a "<" has to be escaped in the output.
     *
     * The entities stay as they are, because "text()" also returns the entities of the input.
     *
     * @param string        $text
     * @param \DOMNode|null $node <p>The node with the text, or the parent of a new text node.</p>
     *
     * @return string
     *
     * @internal
     */
    public static function replaceToPreserveText(string $text, ?\DOMNode $node): string
    {
        // A "<" is no markup in an attribute value, and the other nodes have no entities.
        $isLessThanAllowed = $node !== null && \in_array(
            $node->nodeType,
            [\XML_ATTRIBUTE_NODE, \XML_CDATA_SECTION_NODE, \XML_PI_NODE, \XML_COMMENT_NODE],
            true
        );
        if (!$isLessThanAllowed) {
            $text = \str_replace('<', self::$domEscapedTextHelper['<'], $text);
        }

        return self::replaceToPreserveHtmlEntities($text);
    }

    /**
     * Get the plain text of a text that has to be escaped in HTML, see "$domEscapedTextHelper".
     *
     * @param string $text
     *
     * @return string
     *
     * @internal
     */
    public static function restoreEscapedText(string $text): string
    {
        return \str_replace(
            \array_values(self::$domEscapedTextHelper),
            \array_keys(self::$domEscapedTextHelper),
            $text
        );
    }

    /**
     * A "<" followed by e.g. "%" or "&" is text, but the placeholders start with a letter, so
     * "a <% b" would become a tag.
     *
     * @param string   $html
     * @param string[] $symbols <p>The symbols that are about to be replaced.</p>
     *
     * @return string
     */
    protected static function protectLessThanBeforeSymbols(string $html, array $symbols): string
    {
        foreach ($symbols as $symbol) {
            $html = \str_replace('<' . $symbol, self::$domLessThanHelper . $symbol, $html);
        }

        return $html;
    }
}
