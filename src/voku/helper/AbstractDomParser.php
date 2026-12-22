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
        if ($multiDecodeNewHtmlEntity) {
            if (\class_exists('\voku\helper\UTF8')) {
                $content = UTF8::rawurldecode($content, true);
            } else {
                do {
                    $content_compare = $content;

                    $content = \rawurldecode(
                        \html_entity_decode(
                            $content,
                            \ENT_QUOTES | \ENT_HTML5
                        )
                    );
                } while ($content_compare !== $content);
            }
        } else {
            /** @noinspection NestedPositiveIfStatementsInspection */
            if (\class_exists('\voku\helper\UTF8')) {
                $content = UTF8::rawurldecode($content, false);
            } else {
                $content = \rawurldecode(
                    \html_entity_decode(
                        $content,
                        \ENT_QUOTES | \ENT_HTML5
                    )
                );
            }
        }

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
        return $this->fixHtmlOutput($this->document->textContent, $multiDecodeNewHtmlEntity);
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
                    $matchesHash = self::$domHtmlBrokenHtmlHelper . \crc32($escapedContent);
                    $this->registerDynamicDomBrokenReplaceHelper($escapedContent, $matchesHash);
                    $escapedContent = $matchesHash;
                }

                return $startTag . $escapedContent . '</script>';
            }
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
     *
     * @phpstan-param callable(string, string, string): string $callback
     *
     * @return string
     */
    protected static function replaceScripts(string $html, string $regExStartTag, callable $callback): string
    {
        $result = '';
        $position = 0;

        while (\preg_match($regExStartTag, $html, $startTag, \PREG_OFFSET_CAPTURE, $position) === 1) {
            $contentPosition = $startTag[0][1] + \strlen($startTag[0][0]);

            // without an end tag, there is none for the scripts behind it either
            if (\preg_match('/<\/script>/i', $html, $endTag, \PREG_OFFSET_CAPTURE, $contentPosition) !== 1) {
                break;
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

        if (
            $putBrokenReplacedBack === true
            &&
            isset(self::$domBrokenReplaceHelper['tmp'])
            &&
            \count(self::$domBrokenReplaceHelper['tmp']) > 0
        ) {
            $html = \str_ireplace(self::$domBrokenReplaceHelper['tmp'], self::$domBrokenReplaceHelper['orig'], $html);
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
        // init
        $linksNew = [];
        $linksOld = [];

        // "<html ⚡" is a tag, and a "[" is only replaced in a link, see below
        $html = self::protectLessThanBeforeSymbols($html, ['&', '|', '+', '%', '@']);

        if (\strpos($html, 'http') !== false) {
            // regEx for e.g.: [https://www.domain.de/foo.php?foobar=1&email=lars%40moelleken.org&guid=test1233312&{{foo}}#foo]
            $regExUrl = '/(\[?\bhttps?:\/\/[^\s<>]+(?:\(\w+\)|[^[:punct:]\s]|\/|}|]))/i';
            \preg_match_all($regExUrl, $html, $linksOld);

            if (!empty($linksOld[1])) {
                $linksOld = $linksOld[1];
                foreach ((array) $linksOld as $linkKey => $linkOld) {
                    $linksNew[$linkKey] = \str_replace(
                        self::$domLinkReplaceHelper['orig'],
                        self::$domLinkReplaceHelper['tmp'],
                        $linkOld
                    );
                }
            }
        }

        $linksNewCount = \count($linksNew);
        if ($linksNewCount > 0 && \count($linksOld) === $linksNewCount) {
            $search = \array_merge($linksOld, self::$domReplaceHelper['orig']);
            $replace = \array_merge($linksNew, self::$domReplaceHelper['tmp']);

            if (\stripos($html, '<[http') !== false) {
                // first of all, so that a "<" is only replaced together with the "[" behind it
                $lessThanLinks = [];
                foreach ($linksOld as $linkKey => $linkOld) {
                    if ($linkOld[0] === '[') {
                        $lessThanLinks['<' . $linkOld] = self::$domLessThanHelper . $linksNew[$linkKey];
                    }
                }

                $search = \array_merge(\array_keys($lessThanLinks), $search);
                $replace = \array_merge(\array_values($lessThanLinks), $replace);
            }
        } else {
            $search = self::$domReplaceHelper['orig'];
            $replace = self::$domReplaceHelper['tmp'];
        }

        return \str_replace($search, $replace, $html);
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
