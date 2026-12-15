<?php
declare(strict_types=1);

namespace Featdd\DpnGlossary\Service;

/***
 *
 * This file is part of the "dreipunktnull Glossar" Extension for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 *  (c) 2026 Daniel Dorndorf <dorndorf@featdd.de>
 *
 ***/

use Closure;
use DOMDocument;
use DOMNode;
use DOMText;
use DOMXPath;
use Featdd\DpnGlossary\Domain\Model\TermInterface;
use Featdd\DpnGlossary\Domain\Repository\ParserTermRepository;
use Featdd\DpnGlossary\Utility\ParserUtility;
use Featdd\DpnGlossary\Utility\SettingsUtility;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\Exception\AspectNotFoundException;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Persistence\Generic\Typo3QuerySettings;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;

/**
 * @package Featdd\DpnGlossary\Service
 */
class ParserService implements SingletonInterface
{
    /**
     * @var string[]
     * @deprecated This variable will be removed in v8.0 and shouldn't be used anymore, this should be a constant
     */
    public static array $alwaysIgnoreParentTags = [
        'a',
        'script',
    ];

    /**
     * Regex alternatives for characters which may wrap a term, for all
     * instances. The "parsingSpecialWrapCharacters" of the settings are
     * kept per instance and do not end up here.
     *
     * @var string
     * @deprecated This variable will be removed in v8.0 and shouldn't be used anymore
     */
    public static string $additionalRegexWrapCharacters = '';

    /**
     * Regex alternatives for the "parsingSpecialWrapCharacters" of the settings
     *
     * @var string
     */
    protected string $settingsRegexWrapCharacters = '';

    /**
     * @var \TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer
     */
    protected ContentObjectRenderer $contentObjectRenderer;

    /**
     * @var array
     */
    protected array $terms = [];

    /**
     * @var array
     */
    protected array $typoScriptConfiguration = [];

    /**
     * @var array
     */
    protected array $settings = [];

    /**
     * Boots up:
     *  - configuration manager for TypoScript settings
     *  - contentObjectRenderer for generating links etc.
     *  - termRepository to get the Terms
     *
     * @param \TYPO3\CMS\Core\Cache\Frontend\FrontendInterface $termsCache
     * @throws \TYPO3\CMS\Extbase\Configuration\Exception\InvalidConfigurationTypeException
     */
    public function __construct(FrontendInterface $termsCache)
    {
        $settingsUtility = new SettingsUtility();
        // Inject Content Object Renderer
        $this->contentObjectRenderer = GeneralUtility::makeInstance(ContentObjectRenderer::class);
        // Get Query Settings
        /** @var \TYPO3\CMS\Extbase\Persistence\Generic\Typo3QuerySettings $querySettings */
        $querySettings = GeneralUtility::makeInstance(Typo3QuerySettings::class);
        // Get Typoscript Configuration
        $this->typoScriptConfiguration = $settingsUtility->getExtensionTypoScript(false);

        if (!empty($this->typoScriptConfiguration)) {
            $this->settings = GeneralUtility::removeDotsFromTS($this->typoScriptConfiguration['settings.'] ?? []);

            $parsingSpecialWrapCharacters = GeneralUtility::trimExplode(
                ',',
                $this->settings['parsingSpecialWrapCharacters'] ?? '',
                true
            );

            if (count($parsingSpecialWrapCharacters) > 0) {
                foreach ($parsingSpecialWrapCharacters as $parsingSpecialWrapCharacter) {
                    $this->settingsRegexWrapCharacters .= '|' . str_replace('#', '\#', $parsingSpecialWrapCharacter);
                }
            }

            try {
                /** @var \TYPO3\CMS\Core\Context\Context $context */
                $context = GeneralUtility::makeInstance(Context::class);
                $languageId = $context->getPropertyFromAspect('language', 'id');
            } catch (AspectNotFoundException) {
                $languageId = 0;
            }

            /** @var \Featdd\DpnGlossary\Domain\Repository\TermRepositoryInterface $termRepository */
            $termRepository = GeneralUtility::makeInstance(
                $this->settings['parserRepositoryClass'] ?? ParserTermRepository::class
            );

            $storagePids = GeneralUtility::intExplode(
                ',',
                $this->typoScriptConfiguration['persistence.']['storagePid'] ?? '',
                true
            );

            if (!empty($storagePids)) {
                // Set StoragePid in the query settings object
                // (this is necessary outside extbase context due to storagePid not getting injected automatically)
                $querySettings->setStoragePageIds($storagePids);

                // Assign query settings object to repository
                $termRepository->setDefaultQuerySettings($querySettings);

                //Find all terms
                if (!($this->settings['useCachingFramework'] ?? true)) {
                    $terms = $termRepository->findByNameLength();
                } else {
                    $cacheIdentifier = sha1(
                        sprintf('termsByNameLength_%s_%s', $languageId, implode('', $querySettings->getStoragePageIds()))
                    );
                    $terms = $termsCache->get($cacheIdentifier);

                    // If $terms is empty, it hasn't been cached. Calculate the value and store it in the cache:
                    if (empty($terms)) {
                        $terms = $termRepository->findByNameLength();
                        // Save value in cache
                        $termsCache->set($cacheIdentifier, $terms, [
                            ...array_map(
                                fn(int $storagePid) => sprintf('storage-%d', $storagePid),
                                $querySettings->getStoragePageIds()
                            ),
                            sprintf('language-%d', $languageId),
                        ]);
                    }
                }

                //Sort terms with an individual counter for max replacement per page
                /** @var \Featdd\DpnGlossary\Domain\Model\TermInterface $term */
                foreach ($terms as $term) {
                    $maxReplacements = $term->getMaxReplacements() === -1
                        ? (int)($this->settings['maxReplacementPerPage'] ?? -1)
                        : $term->getMaxReplacements();

                    $this->terms[] = [
                        'term' => $term,
                        'replacements' => $maxReplacements,
                    ];
                }
            }
        }
    }

    /**
     * parse html for terms and return the parsed html
     * or false if parsers has to be aborted
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request
     * @param string $html
     * @return string
     * @throws \Featdd\DpnGlossary\Service\Exception
     */
    public function pageParser(ServerRequestInterface $request, string $html): string
    {
        // extract Pids which should be parsed
        $parsingPids = GeneralUtility::intExplode(',', $this->settings['parsingPids'] ?? '', true);
        // extract Pids which should NOT be parsed
        $excludePids = GeneralUtility::intExplode(',', $this->settings['parsingExcludePidList'] ?? '', true);
        // Get Tags which content should be parsed
        $tags = GeneralUtility::trimExplode(',', $this->settings['parsingTags'] ?? '', true);
        // Remove "a" & "script" from parsingTags if it was added unknowingly
        if (in_array(self::$alwaysIgnoreParentTags, $tags, true)) {
            $tags = array_diff($tags, self::$alwaysIgnoreParentTags);
        }

        /** @var \TYPO3\CMS\Core\Routing\PageArguments $pageArguments */
        $pageArguments = $request->getAttribute('routing');

        // If no proper page arguments exist in the request abort here
        if (!$pageArguments instanceof PageArguments) {
            return $html;
        }

        $currentPageId = $pageArguments->getPageId();
        $currentPageType = (int)$pageArguments->getPageType();

        // Abort parser...
        if (
            // Parser disabled
            ($this->settings['disableParser'] ?? false) ||
            // Pagetype not 0
            $currentPageType !== 0 ||
            // no tags to parse given
            count($tags) === 0 ||
            // no terms have been found
            count($this->terms) === 0 ||
            // no config is given
            empty($this->typoScriptConfiguration) ||
            // page is excluded
            in_array($currentPageId, $excludePids, true) ||
            (
                // parsingPids doesn't contain 0 and...
                !in_array(0, $parsingPids, true) &&
                // ... is not empty and ...
                !empty($parsingPids) &&
                // ... page is not whitelisted
                !in_array($currentPageId, $parsingPids, true)
            )
        ) {
            return $html;
        }

        // Protect scripts, src & links from unwanted DOM sideffects
        $protectedHtml = ParserUtility::injectTemporaryUtf8MetaTag(
            ParserUtility::protectLinkAndSrcPathsFromDOM(
                ParserUtility::protectScrtiptsAndCommentsFromDOM(
                    $html
                )
            )
        );

        // Classes which are not allowed for the parsing tag
        $forbiddenParsingTagClasses = GeneralUtility::trimExplode(
            ',',
            $this->settings['forbiddenParsingTagClasses'] ?? '',
            true
        );

        // Classes which are not allowed for the parsing tag
        $forbiddenParentClasses = GeneralUtility::trimExplode(
            ',',
            $this->settings['forbiddenParentClasses'] ?? '',
            true
        );

        // Tags which are not allowed as direct parent for a parsingTag
        $forbiddenParentTags = GeneralUtility::trimExplode(',', $this->settings['forbiddenParentTags'] ?? '', true);

        // Respect synonyms for replacement count
        $isMaxReplacementPerPageRespectSynonyms = (bool)($this->settings['maxReplacementPerPageRespectSynonyms'] ?? false);

        // Parse synonyms
        $isParseSynonyms = (bool)($this->settings['parseSynonyms'] ?? true);

        // Parse synonyms before or after the main term
        $isPriorisedSynonymParsing = (bool)($this->settings['priorisedSynonymParsing'] ?? true);

        // Limit parsing to a single node with this ID
        $limitParsingId = (string)($this->settings['limitParsingId'] ?? '');

        // Excludes a term if the term link target page is the current page
        $isExcludeTermLinksTargetPages = (bool)($this->settings['excludeTermLinksTargetPages'] ?? false);

        // Add "a" if unknowingly deleted to prevent errors
        if (!in_array(self::$alwaysIgnoreParentTags, $forbiddenParentTags, true)) {
            $forbiddenParentTags = array_unique(
                array_merge($forbiddenParentTags, self::$alwaysIgnoreParentTags)
            );
        }

        // Create new DOMDocument
        $DOM = new DOMDocument();

        // remove unnecessary whitespaces in nodes (no visible whitespace)
        $DOM->preserveWhiteSpace = false;

        // Prevent crashes caused by HTML5 entities with internal errors
        libxml_use_internal_errors(true);

        $isLimitToXpath = !empty($limitParsingId);

        // Load Page HTML in DOM and check if HTML is valid else abort
        // use XHTML tag for avoiding UTF-8 encoding problems
        if (!$DOM->loadHTML('<?xml encoding="UTF-8">' . $protectedHtml)) {
            throw new Exception('Parsers DOM Document could\'nt load the html');
        }

        // Init DOMXPath with main DOMDocument
        $DOMXPath = new DOMXPath($DOM);

        if (!$isLimitToXpath) {
            /** @var \DOMNode $DOMNodeToParse */
            $DOMNodeToParse = $DOM->getElementsByTagName('body')->item(0);
        } else {
            // Extract the DOM Node to which the parser should limit its parsing
            /** @var \DOMNode $DOMNodeToParse */
            $DOMNodeToParse = $DOMXPath
                ->query('//*[@id="' . $limitParsingId . '"]')
                ->item(0);

            // Abort if the id for limited parsing was not found
            if (!$DOMNodeToParse instanceof DOMNode) {
                return $html;
            }
        }

        // This can be changed to "$this->termWrapper(...)" when dropping PHP 8.0 support
        $wrapperClosure = Closure::fromCallable([$this, 'termWrapper']);

        $queryParameters = $request->getQueryParams();
        $currentDetailPageTermUid = null;

        if (
            array_key_exists('tx_dpnglossary_glossary', $queryParameters) &&
            array_key_exists('term', $queryParameters['tx_dpnglossary_glossary'])
        ) {
            $currentDetailPageTermUid = (int)$queryParameters['tx_dpnglossary_glossary']['term'];
        }

        $currentUrl = strtok((string)$request->getUri(), '?');

        $xpathQuery = '';

        // iterate over tags which are defined to be parsed
        foreach ($tags as $tag) {
            if (!empty($xpathQuery)) {
                $xpathQuery .= ' | ';
            }

            $xpathQuery .= './/' . $tag;

            // Build predicate conditions
            $conditions = [];

            // if forbidden parsing tag classes given add them to xpath query
            if (count($forbiddenParsingTagClasses) > 0) {
                $conditions[] = 'not(contains(@class, \'' .
                    implode(
                        '\') or contains(@class, \'',
                        $forbiddenParsingTagClasses
                    ) .
                    '\'))';
            }

            /*
             * Due to PHP still uses XPath 1.0 up to its latest versions we still have to use "contains" here.
             * It would make more sense to use the function "matches", but this is only supported from version 2.0.
             * This inevitably leads to the problem that contains also matches if the class is concatenated.
             * Example: class="example-andmore" using "contains" for "example" still matches, although it's different
             */

            // if forbidden parent classes given add them to xpath query
            if (count($forbiddenParentClasses) > 0) {
                $conditions[] = 'not(./ancestor::*[contains(@class, \'' .
                    implode(
                        '\')] or ./ancestor::*[contains(@class, \'',
                        $forbiddenParentClasses
                    ) .
                    '\')])';
            }

            // if forbidden parent tags given add them to xpath query
            foreach ($forbiddenParentTags as $forbiddenParentTag) {
                $conditions[] = 'not(ancestor::' . $forbiddenParentTag . ')';
            }

            if (count($conditions) > 0) {
                $xpathQuery .= '[' . implode(' and ', $conditions) . ']';
            }
        }

        // extract the tags once — the query does not depend on the term
        $DOMTags = $DOMXPath->query($xpathQuery, $DOMNodeToParse);

        // Snapshot text nodes with pre-computed HTML serialization
        $textNodes = [];
        foreach ($DOMTags as $DOMTag) {
            foreach ($DOMTag->childNodes as $childNode) {
                if ($childNode instanceof DOMText) {
                    $html = $childNode->ownerDocument->saveHTML($childNode);
                    if (str_contains($html, "\xC2\xA0")) {
                        $html = str_replace("\xC2\xA0", '&nbsp;', $html);
                    }
                    $textNodes[] = [$childNode, $html];
                }
            }
        }

        // Build alternation regex and dispatch maps from all eligible terms + synonyms
        $dispatchExact = [];
        $dispatchLower = [];
        $alternationParts = [];
        $useTermForSynonymParsingDataWrap = (bool)($this->settings['useTermForSynonymParsingDataWrap'] ?? false);

        foreach ($this->terms as $term) {
            /** @var \Featdd\DpnGlossary\Domain\Model\TermInterface $termObject */
            $termObject = clone $term['term'];
            $replacements = &$term['replacements'];

            if ($isExcludeTermLinksTargetPages && $termObject->getTermMode() === 'link') {
                $termLink = trim($termObject->getTermLink());

                if (filter_var($termLink, FILTER_VALIDATE_INT) !== false) {
                    $termLinkIsCurrentPage = (int)$termLink === $currentPageId;
                } elseif (str_starts_with($termLink, 't3://page')) {
                    parse_str(htmlspecialchars_decode(parse_url($termLink, PHP_URL_QUERY)), $queryParameters);
                    $linkTargetPage = (int)($queryParameters['uid'] ?? null);
                    $termLinkIsCurrentPage = $linkTargetPage === $currentPageId;
                } else {
                    $termLinkIsCurrentPage = $termLink === $currentUrl;
                }

                if ($termLinkIsCurrentPage) {
                    continue;
                }
            }

            if (
                $replacements === 0 ||
                $termObject->isExcludeFromParsing() ||
                $currentDetailPageTermUid === $termObject->getUid()
            ) {
                continue;
            }

            $caseSensitive = $termObject->isCaseSensitive();

            // Build term entry
            $name = $termObject->getParsingName();
            $quotedTerm = preg_quote($name, '#');

            if (!$caseSensitive) {
                $quotedTerm = ParserUtility::replaceTermUmlautsWithMatchingGroups($quotedTerm);
            }

            $termPattern = $caseSensitive
                ? $quotedTerm
                : '(?i:' . $quotedTerm . ')';

            $termEntry = [
                'term' => $termObject,
                'budget' => &$replacements,
                'isSynonym' => false,
                'synonymName' => null,
            ];

            // Build synonym entries
            $synonymEntries = [];

            if ($isParseSynonyms) {
                $synonymTermObject = clone $termObject;
                /** @var \Featdd\DpnGlossary\Domain\Model\Synonym $synonym */
                foreach ($termObject->getSynonyms() as $synonym) {
                    if (empty($synonym->getName())) {
                        continue;
                    }

                    $synonymName = $synonym->getName();
                    $quotedSynonym = preg_quote($synonymName, '#');

                    if (!$caseSensitive) {
                        $quotedSynonym = ParserUtility::replaceTermUmlautsWithMatchingGroups($quotedSynonym);
                    }

                    $synonymPattern = $caseSensitive
                        ? $quotedSynonym
                        : '(?i:' . $quotedSynonym . ')';

                    if ($isMaxReplacementPerPageRespectSynonyms) {
                        $synonymBudget = &$replacements;
                    } else {
                        $synonymBudget = -1;
                    }

                    $synonymEntries[] = [
                        'pattern' => $synonymPattern,
                        'dispatchKey' => $caseSensitive ? $synonymName : mb_strtolower($synonymName),
                        'entry' => [
                            'term' => $synonymTermObject,
                            'budget' => &$synonymBudget,
                            'isSynonym' => true,
                            'synonymName' => $synonymName,
                        ],
                    ];
                }
            }

            // Order: synonyms first if priorised, otherwise term first
            $termEntryData = [
                'pattern' => $termPattern,
                'dispatchKey' => $caseSensitive ? $name : mb_strtolower($name),
                'entry' => $termEntry,
            ];

            $orderedEntries = $isPriorisedSynonymParsing
                ? array_merge($synonymEntries, [$termEntryData])
                : array_merge([$termEntryData], $synonymEntries);

            // Add to alternation and dispatch maps
            foreach ($orderedEntries as $orderedEntry) {
                $alternationParts[] = $orderedEntry['pattern'];
                if ($caseSensitive) {
                    $dispatchExact[$orderedEntry['dispatchKey']] = $orderedEntry['entry'];
                } else {
                    $dispatchLower[$orderedEntry['dispatchKey']] = $orderedEntry['entry'];
                }
            }
        }

        // Process text nodes with single-pass alternation regex
        if (count($alternationParts) > 0 && count($textNodes) > 0) {
            $wrapChars = self::$additionalRegexWrapCharacters . $this->settingsRegexWrapCharacters;
            $alternation = implode('|', $alternationParts);

            $regex = '#' .
                '(^|\G|[\s>[:punct:]]|<br*>' . $wrapChars . ')' .
                '(' . $alternation . ')' .
                '($|[\s<[:punct:]]|<br*>' . $wrapChars . ')' .
                '(?![^<]*>|[^<>]*</)' .
                '#';

            $scratchDOM = new DOMDocument();

            foreach ($textNodes as [$DOMText, $html]) {
                $replacement = preg_replace_callback(
                    $regex,
                    function (array $match) use (
                        &$dispatchExact,
                        &$dispatchLower,
                        $wrapperClosure,
                        $useTermForSynonymParsingDataWrap
                    ) {
                        $matchedText = $match[2];

                        // Dispatch: try exact (CS) first, then lowercased (CI)
                        if (isset($dispatchExact[$matchedText])) {
                            $entry = $dispatchExact[$matchedText];
                        } else {
                            $key = mb_strtolower($matchedText);
                            $entry = $dispatchLower[$key] ?? null;
                        }

                        if ($entry === null) {
                            return $match[0];
                        }

                        // Check and decrement budget
                        if ($entry['budget'] === 0) {
                            return $match[0];
                        }
                        if ($entry['budget'] > 0) {
                            $entry['budget']--;
                        }

                        // Configure term object for wrapping
                        $term = $entry['term'];
                        $term->setParsingName($matchedText);

                        if ($entry['isSynonym'] && !$useTermForSynonymParsingDataWrap) {
                            $term->setName($entry['synonymName']);
                            $term->setParsingName($matchedText);
                        }

                        return $match[1] . $wrapperClosure($term) . $match[3];
                    },
                    $html
                );

                if ($replacement !== $html) {
                    ParserUtility::domTextReplacer($DOMText, $replacement, $scratchDOM);
                }
            }
        }

        $parsedHtml = $DOM->saveHTML();

        // Reverse DOM sideffects protection and apply some repairs for some unwanted HTML5 adjustments from DOM
        $parsedHtml = ParserUtility::removeTemporaryUtf8MetaTag(
            ParserUtility::protectScriptsAndCommentsFromDOMReverse(
                ParserUtility::protectLinkAndSrcPathsFromDOMReverse(
                    ParserUtility::domHtml5Repairs(
                        $parsedHtml
                    )
                )
            )
        );

        // return the parsed html page and remove XHTML tag which is not needed anymore
        return str_replace('<?xml encoding="UTF-8">', '', $parsedHtml);
    }

    /**
     * Renders the wrapped term using the plugin settings
     *
     * @param \Featdd\DpnGlossary\Domain\Model\TermInterface $term
     * @return string
     * @throws \UnexpectedValueException
     */
    protected function termWrapper(TermInterface $term): string
    {
        // get content object type
        $contentObjectType = $this->typoScriptConfiguration['settings.']['termWraps'];
        // get term wrapping settings
        $wrapSettings = $this->typoScriptConfiguration['settings.']['termWraps.'];
        // pass term data to the cObject pseudo constructor
        $this->contentObjectRenderer->start(
            $term->__toArray(),
            TermInterface::TABLE
        );

        // return the wrapped term
        return $this->contentObjectRenderer->cObjGetSingle($contentObjectType, $wrapSettings);
    }
}
