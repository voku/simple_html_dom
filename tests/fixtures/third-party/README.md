# Third-party test data

Test cases of other projects, used to cross-check our parsers. The files are unmodified copies,
except where noted. They are not part of the Composer dist archive.

| Directory | Source | License | Used by |
|---|---|---|---|
| `wpt/` | [web-platform-tests](https://github.com/web-platform-tests/wpt/tree/707e7ce5f362da71191cb3088f36bfd3b0f0f549/html/syntax/parsing/resources), commit `707e7ce` | BSD-3-Clause | `Html5DomParserWebPlatformTest` |
| `symfony-css-selector/` | [symfony/css-selector](https://github.com/symfony/css-selector/tree/v7.4.26/Tests/XPath), v7.4.26; `selectors.php` holds the data providers of `TranslatorTest` | MIT | `SymfonyCssSelectorCrossCheckTest` |

To update the WPT files, copy the `*.dat` files from the same directory of a newer commit and run the
test. A new difference is either a bug in our bridge or belongs in the list of known differences.
