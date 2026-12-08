<?php

namespace PiedWeb\Google\Extractor;

use PiedWeb\Extractor\Helper;
use PiedWeb\Google\Result\BusinessResult;
use PiedWeb\Google\Result\SearchResult;
use Symfony\Component\DomCrawler\Crawler;

class SERPExtractor
{
    /**
     * SERP-feature detectors, aligned with the semscraper lane's block taxonomy
     * (SemscraperMapper::BLOCK_TO_FEATURE) so a keyword scraped via either lane yields the same labels.
     *
     * Text-based blocks are matched on their `role="heading"` element rather than a bare `<span>`.
     * This is the key robustness win: Google's filter/nav bar ("Tous | Images | Vidéos | Actualités |
     * Lieux | Sites de lieux …") uses plain `<span class="R1QWuf">` labels with the SAME words as the
     * real block headings, so a `//span[text()="Vidéos"]` matched the nav tab on virtually every SERP
     * (a permanent false-positive). Real feature blocks carry `role="heading"`; nav tabs don't. Matching
     * is element-agnostic (`//*`) + `normalize-space()` so it survives span/div swaps and whitespace, and
     * lists both FR and EN labels (the only deployed locales: Super = fr, SuperEN = us/en).
     *
     * @var array<string, list<string>>
     */
    final public const array SERP_FEATURE_SELECTORS = [
        'Ads' => ['.//*[@id="tads"]|.//*[@id="bottomads"]'],
        // AI Overview (SGE). Snake_case key on purpose: it stays aligned with the semscraper lane,
        // which passes Google's raw `ai_overview` block type straight through (SemscraperMapper), and
        // with the display map (Cadrank\Helper\SerpFeature). The widget streams in asynchronously, so
        // both lanes see it in its "search_in_progress" placeholder state — matched here on its
        // container's data-aim / jscontroller (structural, so locale-independent across .fr and .com;
        // exactly one per AIO SERP, absent on non-AIO SERPs).
        'ai_overview' => ['//*[@data-aim="1"]', '//*[@jscontroller="EYwa3d"]'],
        'ImagePack' => [
            '//*[@role="heading"][normalize-space()="Images" or normalize-space()="Image results"]',
            "//h3[starts-with(text(), 'Images correspondant')]",
            "//h3[starts-with(text(), 'Images for')]",
        ],
        'Local Pack' => [
            '//*[@data-viewer-entrypoint]',
            '//*[@data-prvwid]',
            "//a[contains(@href,'/maps/dir/')]",
            "//div[contains(@class,'rllt__details')]",
            "//div[contains(@class,'VkpGBb')]",
            '//*[@role="heading"][normalize-space()="Adresses" or normalize-space()="Entreprises" or normalize-space()="Lieux" or normalize-space()="Places" or normalize-space()="Businesses"]',
        ],
        // "Sites de lieux" (FR) / "Places sites" (EN): location-oriented website results, a distinct
        // block from the map-based Local Pack (semscraper surfaces it as `location_sites`).
        'LocationSites' => [
            '//*[@role="heading"][normalize-space()="Sites de lieux" or normalize-space()="Places sites" or normalize-space()="Sites"]',
        ],
        'PositionZero' => ['//div[@data-md="471"]'],
        'KnowledgePanel' => ['//div[@data-md="61"]', '//div[contains(concat(" ",normalize-space(@class)," ")," kp-wholepage ")]'],
        'News' => [
            '//*[@role="heading"][normalize-space()="À la une" or normalize-space()="Top stories" or normalize-space()="Actualités" or normalize-space()="News"]',
        ],
        'PeopleAlsoAsked' => [
            '//*[contains(concat(" ", normalize-space(@class), " "), " related-question-pair ")][@data-q]',
            '//*[@role="heading"][normalize-space()="Autres questions posées" or normalize-space()="Autres questions" or normalize-space()="People also ask"]',
        ],
        'Video' => [
            '//*[@role="heading"][normalize-space()="Vidéos" or normalize-space()="Vidéos courtes" or normalize-space()="Videos" or normalize-space()="Short videos"]',
        ],
        'Reviews' => ['//span[contains(@aria-label,"Note")]', '//span[contains(@aria-label,"Rating")]', '//span[contains(@aria-label,"Rated")]'],
    ];

    /** @var string[] */
    final public const array RELATED = [
        '//span[text()="Recherches associées"]/ancestor::*[position() <  5]//a',
        '//span[text()="Related searches"]/ancestor::*[position() <  5]//a',
        '//span[text()="Search for next"]/ancestor::*[position() <  5]//a',
        '//span[text()="People also search for"]/ancestor::*[position() <  5]//a',
        "//a[@data-xbu][starts-with(@href, '/search')]/div",
        "//a[contains(@class,'nPDzT')][starts-with(@href, '/search')]",
    ];

    // public const RESULT_SELECTOR = '//a[@role="presentation"]/parent::div/parent::div/parent::div';
    final public const string RESULT_SELECTOR = "(//h2[text()='Extrait optimisé sur le Web' or text()='Featured snippet from the web']/ancestor::block-component//a[@class])[1]|//a[contains(@class,'UBFage')]|//a[contains(@class,'gyaiP')]|//div[@data-hveid]//a[@aria-label][@tabindex]|//a[@role='presentation']|//div[@data-md=\"471\"]//a";

    /** XPaths matching result container blocks (each child = one SERP result). */
    private const array RESULT_BLOCK_XPATHS = [
        '//div[@id="rso"]/div',
        '//div[@id="botstuff"]//div[starts-with(@id, "arc-srp")]/div/div/div',
    ];

    /** XPaths for SERP features to skip when extracting organic result blocks. */
    private const array SKIP_BLOCK_XPATHS = [
        'descendant-or-self::*[@data-aim="1" or @jscontroller="EYwa3d"]',
        'descendant-or-self::*[@role="heading"][normalize-space()="Images" or normalize-space()="Image results"]',
        './/g-scrolling-carousel',
        './/*[contains(concat(" ", normalize-space(@class), " "), " related-question-pair ")][@data-q]',
        './/*[contains(@class, "kp-wholepage")]',
        './/span[text()="Vidéos" or text()="Videos" or text()="À la une" or text()="Top stories"]',
    ];

    /**
     * Markers of a Local Pack block ("Entreprises" / "Adresses" / "Lieux", the map results).
     * Each business card carries a plain external "Site Web" link — indistinguishable from an
     * organic link on its own — so both extraction paths banked them as organic results and pushed
     * the real #1 down (e.g. "taxi névache": two map links took positions 1-2). Matched on the
     * enclosing result block, not on the link's ancestors: `rllt__details` is a *sibling* subtree
     * of the "Site Web" button inside the card, never one of its ancestors.
     */
    private const array LOCAL_PACK_BLOCK_XPATHS = [
        './/*[@data-viewer-entrypoint]',
        './/*[contains(@class, "rllt__")]',
        './/*[contains(@class, "VkpGBb")]',
        './/*[@role="heading"][normalize-space()="Entreprises" or normalize-space()="Adresses" or normalize-space()="Lieux" or normalize-space()="Places" or normalize-space()="Businesses"]',
    ];

    private readonly Crawler $domCrawler;

    /**
     * @var SearchResult[]|null
     */
    private ?array $results = null;

    /**
     * Which extraction strategy produced the last getResults() call.
     * 'xpath' = primary RESULT_SELECTOR, 'blocks' = structural fallback.
     */
    private string $lastExtractionMethod = '';

    public function __construct(
        public string $html,
        private int $extractedAt = 0,
        private readonly string $wsEndpoint = ''
    ) {
        $this->domCrawler = new Crawler($html);
        $this->extractedAt = 0 === $this->extractedAt ? (int) (new \DateTime('now'))->format('ymdHi') : $this->extractedAt;
    }

    /**
     * @return string[]
     */
    public function getAlsoAsked(): array
    {
        $alsoAsked = [];
        $nodes = $this->domCrawler->filterXpath('//div[contains(concat(" ", normalize-space(@class), " "), " related-question-pair ")][@data-q]');
        foreach ($nodes as $node) {
            $question = $node instanceof \DOMElement ? $node->getAttribute('data-q')
                : throw new \Exception();
            $trimmedQuestion = trim($question);
            if (mb_strlen($trimmedQuestion) < 11 || ctype_digit($trimmedQuestion)) {
                continue;
            }

            $alsoAsked[] = $question;
        }

        return $alsoAsked;
    }

    /** CSS selectors tried in order to find business names in the local pack. */
    private const array BUSINESS_NAME_SELECTORS = [
        '.dbg0pd',
        '.rllt__details',
        '.VkpGBb [role="heading"]',
    ];

    /**
     * @return BusinessResult[]
     *
     * @psalm-suppress InvalidArrayOffset
     */
    public function extractBusinessResults(): array
    {
        $names = $this->extractBusinessNames();
        if ([] === $names) {
            return $this->extractLocalServiceResults();
        }

        $results = [];
        foreach ($names as $i => $name) {
            ['mid' => $mid, 'cid' => $cid] = $this->findIdentifiersNear($name);

            $results[] = new BusinessResult(
                cid: $cid,
                mid: $mid,
                name: $name,
                organicPos: $i + 1,
                position: $i + 1,
            );
        }

        return $results;
    }

    /**
     * Try multiple CSS selectors to find business names, deduplicated.
     *
     * @return string[]
     */
    private function extractBusinessNames(): array
    {
        foreach (self::BUSINESS_NAME_SELECTORS as $selector) {
            $nodes = $this->domCrawler->filter($selector);
            if (0 === $nodes->count()) {
                continue;
            }

            $names = [];
            $seen = [];
            foreach ($nodes as $node) {
                if (! $node instanceof \DOMElement) {
                    continue;
                }

                $name = $this->extractNameFromNode($node, $selector);
                if ('' === $name) {
                    continue;
                }
                if (isset($seen[$name])) {
                    continue;
                }

                $seen[$name] = true;
                $names[] = $name;
            }

            if ([] !== $names) {
                return $names;
            }
        }

        return [];
    }

    private function extractNameFromNode(\DOMElement $node, string $usedSelector): string
    {
        // .dbg0pd and headings contain just the name
        if (! str_contains($usedSelector, 'rllt__details')) {
            return trim($node->textContent);
        }

        // .rllt__details contains name + rating + address; extract from .dbg0pd child or first text
        $inner = new Crawler($node);
        $nameNode = $inner->filter('.dbg0pd')->getNode(0);
        if ($nameNode instanceof \DOMElement) {
            return trim($nameNode->textContent);
        }

        $firstChild = $node->firstChild;
        if ($firstChild instanceof \DOMText || $firstChild instanceof \DOMElement) {
            $candidate = trim($firstChild->textContent);
            if ('' !== $candidate) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * Search the raw HTML near a business name to find its mid (/g/...) and CID (0x...:0x...).
     *
     * @return array{mid: string, cid: string}
     */
    private function findIdentifiersNear(string $name): array
    {
        $mid = '';
        $cid = '';
        $pos = 0;

        while (false !== ($pos = strpos($this->html, $name, $pos))) {
            $start = max(0, $pos - 1000);
            $window = substr($this->html, $start, 2000 + \strlen($name));

            if ('' === $mid && 1 === preg_match('#/g/[\w\d]+#', $window, $m)) {
                $mid = $m[0];
            }

            if ('' === $cid && 1 === preg_match('/0x[0-9a-f]+:0x([0-9a-f]+)/', $window, $m)) {
                $cid = $this->hexCidToNumeric($m[1]);
            }

            if ('' !== $mid && '' !== $cid) {
                break;
            }

            ++$pos;
        }

        return ['mid' => $mid, 'cid' => $cid];
    }

    /**
     * Convert the entity part of a Google hex Place ID to a numeric CID.
     */
    private function hexCidToNumeric(string $hex): string
    {
        if (\function_exists('gmp_init')) {
            return gmp_strval(gmp_init($hex, 16));
        }

        // bcmath fallback: convert hex to decimal digit by digit
        $dec = '0';
        foreach (str_split($hex) as $digit) {
            $dec = bcadd(bcmul($dec, '16'), (string) \intval($digit, 16));
        }

        return $dec;
    }

    /**
     * Fallback for local service ads / knowledge panel business cards.
     *
     * @return BusinessResult[]
     */
    private function extractLocalServiceResults(): array
    {
        $nodes = $this->domCrawler->filter('[data-prvwid="HEADER"] [role="heading"]');
        $results = [];
        $i = 0;
        foreach ($nodes as $node) {
            if (! $node instanceof \DOMElement) {
                continue;
            }

            $name = trim(Helper::htmlToPlainText($node->textContent));
            if ('' === $name) {
                continue;
            }

            if (\in_array($name, ['Partager', 'Share', 'Suggérer une modification', 'Suggest an edit'], true)) {
                continue;
            }

            ['mid' => $mid, 'cid' => $cid] = $this->findIdentifiersNear($name);

            $results[$i] = new BusinessResult(
                cid: $cid,
                mid: $mid,
                name: $name,
                organicPos: $i + 1,
                position: $i + 1,
                pixelPos: $this->getPixelPosFor($node->getNodePath() ?? ''),
            );
            ++$i;
        }

        return $results;
    }

    /**
     * @return SearchResult[]
     */
    public function getResults(bool $organicOnly = true): array
    {
        if (false === $organicOnly && null !== $this->results) {
            return $this->results;
        }

        $xpathResults = $this->extractFromXpath(self::RESULT_SELECTOR, $organicOnly);
        $blocksResults = $this->extractFromResultBlocks($organicOnly);
        if (\count($blocksResults) > \count($xpathResults)) {
            $this->lastExtractionMethod = 'blocks';
            $toReturn = $blocksResults;
        } else {
            $this->lastExtractionMethod = [] !== $xpathResults ? 'xpath' : 'blocks';
            $toReturn = $xpathResults;
        }

        if (false === $organicOnly) {
            $this->results = $toReturn;
        }

        return $toReturn;
    }

    /**
     * @return SearchResult[]
     */
    private function extractFromXpath(string $xpath, bool $organicOnly): array
    {
        $nodes = $this->domCrawler->filterXpath($xpath);
        $toReturn = [];

        $i = 0;
        $iOrganic = 0;

        foreach ($nodes as $k => $node) {
            $ads = null !== $nodes->eq($k)->closest('#tads, #bottomads');
            if ($organicOnly && $ads) {
                continue;
            }

            $result = $this->extractResultFrom($node, $ads ? 0 : $iOrganic + 1, $i + 1, $ads);
            if (! $result instanceof SearchResult) {
                continue;
            }

            $toReturn[$i] = $result;
            ++$i;
            if (! $ads) {
                ++$iOrganic;
            }
        }

        return $toReturn;
    }

    /**
     * Structural fallback: iterate result container blocks in #rso and botstuff,
     * skip known SERP features, and extract the first external tracked link per block.
     * Does not depend on any CSS class name.
     *
     * @return SearchResult[]
     */
    private function extractFromResultBlocks(bool $organicOnly): array
    {
        $toReturn = [];
        $i = 0;
        $iOrganic = 0;
        $seenUrls = [];

        foreach (self::RESULT_BLOCK_XPATHS as $blockXpath) {
            foreach ($this->domCrawler->filterXpath($blockXpath) as $block) {
                $blockCrawler = new Crawler($block);

                if ($this->isSkippableBlock($blockCrawler)) {
                    continue;
                }

                $link = $this->findBlockMainLink($blockCrawler);
                if (! $link instanceof \DOMElement) {
                    continue;
                }

                $href = $link->getAttribute('href');
                if (isset($seenUrls[$href])) {
                    continue;
                }

                $ads = null !== $blockCrawler->closest('#tads, #bottomads');
                if ($organicOnly && $ads) {
                    continue;
                }

                $result = $this->extractResultFrom($link, $ads ? 0 : $iOrganic + 1, $i + 1, $ads);
                if (! $result instanceof SearchResult) {
                    continue;
                }

                $seenUrls[$href] = true;
                $toReturn[$i] = $result;
                ++$i;
                if (! $ads) {
                    ++$iOrganic;
                }
            }
        }

        return $toReturn;
    }

    private function isSkippableBlock(Crawler $blockCrawler): bool
    {
        foreach (self::SKIP_BLOCK_XPATHS as $xpath) {
            if ($blockCrawler->filterXpath($xpath)->count() > 0) {
                return true;
            }
        }

        return $this->isAggregatorBlock($blockCrawler) || $this->isLocalPackBlock($blockCrawler);
    }

    /**
     * Aggregator block = result container linking to >2 distinct external domains
     * (image-pack, news, shopping). Used to drop these from organic results.
     */
    private function isAggregatorBlock(Crawler $blockCrawler): bool
    {
        $links = $blockCrawler->filterXpath('.//a[@ping][starts-with(@href, "http")][not(starts-with(@href, "https://www.google"))]');
        $domains = [];
        foreach ($links as $link) {
            if (! $link instanceof \DOMElement) {
                continue;
            }

            $href = $link->getAttribute('href');
            if (str_contains($href, '#:~:text=')) {
                continue;
            }

            $host = parse_url($href, \PHP_URL_HOST);
            if (\is_string($host)) {
                $domains[$host] = true;
            }
        }

        return \count($domains) > 2;
    }

    private function isLocalPackBlock(Crawler $blockCrawler): bool
    {
        foreach (self::LOCAL_PACK_BLOCK_XPATHS as $xpath) {
            if ($blockCrawler->filterXpath($xpath)->count() > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Closest ancestor matching a top-level result block, mirroring RESULT_BLOCK_XPATHS:
     * - direct child of #rso, OR
     * - 3rd-level descendant of an arc-srp container in #botstuff.
     */
    private function getEnclosingResultBlock(\DOMElement $linkNode): ?\DOMElement
    {
        $doc = $linkNode->ownerDocument;
        if (! $doc instanceof \DOMDocument) {
            return null;
        }

        $found = (new \DOMXPath($doc))->query(
            'ancestor::div['
                .'parent::*[@id="rso"]'
                .' or parent::div[parent::div[parent::div[starts-with(@id, "arc-srp")]]]'
            .'][1]',
            $linkNode
        );

        if (false === $found || 0 === $found->length) {
            return null;
        }

        $node = $found->item(0);

        return $node instanceof \DOMElement ? $node : null;
    }

    private function findBlockMainLink(Crawler $blockCrawler): ?\DOMElement
    {
        $links = $blockCrawler->filterXpath(
            './/a[@ping][starts-with(@href, "http")][not(starts-with(@href, "https://www.google"))]'
        );

        foreach ($links as $link) {
            if (! $link instanceof \DOMElement) {
                continue;
            }

            $href = $link->getAttribute('href');
            if (str_contains($href, '#:~:text=')) {
                continue;
            }

            return $link;
        }

        return null;
    }

    private function extractResultFrom(\DOMNode $linkNode, int $organicPos, int $position, bool $ads = false): ?SearchResult
    {
        // $domCrawler = new Crawler($node);
        // $linkNode = $domCrawler->filter('a')->getNode(0);
        if (! $linkNode instanceof \DOMElement) {
            throw new \Exception('Google changes his selector.');
        }

        // Drop candidates inside special SERP blocks identified from their enclosing #rso/arc-srp block.
        $block = $this->getEnclosingResultBlock($linkNode);
        if ($block instanceof \DOMElement) {
            $blockCrawler = new Crawler($block);
            if ($this->isSkippableBlock($blockCrawler)) {
                return null;
            }
        }

        $href = $linkNode->getAttribute('href');
        // skip fragment-only anchors (tooltips, UI elements)
        if ('' === $href || '#' === $href[0]) {
            return null;
        }

        // skip shopping Results
        if (str_starts_with($href, 'https://www.google.')) {
            return null;
        }

        // skip google image links (see in pos0)
        if (str_starts_with($href, '/search?')) {
            return null;
        }

        if (str_starts_with($href, '/aclk?')) {
            return null;
        }

        if (str_starts_with($href, '/interstitial?url=')) {
            $href = substr($href, \strlen('/interstitial?url='));
        }

        $gotoWrapped = str_starts_with($href, '/goto?url=');
        $gotoResolvedInline = false;
        if ($gotoWrapped) {
            $resolvedHref = $this->resolveGotoUrl($href);
            $gotoResolvedInline = $resolvedHref !== $href;
            $href = $resolvedHref;
        }

        $toReturn = new SearchResult(
            organicPos: $organicPos,
            position: $position,
            url: $href,
            title: (new Crawler($linkNode))->text('') ?: $linkNode->getAttribute('aria-label'),
            pixelPos: $this->getPixelPosFor($linkNode->getNodePath() ?? ''),
            ads: $ads,
            gotoWrapped: $gotoWrapped,
            gotoResolvedInline: $gotoResolvedInline,
        );

        return $toReturn;
    }

    /**
     * Google now wraps organic result links behind an opaque `/goto?url=<token>` redirect instead
     * of exposing the destination directly. The same token is duplicated, verbatim, right next to
     * the real destination URL inside an inline JS data blob (used to hydrate result preview/hover
     * cards) — either HTML-comment-escaped (`&quot;...&quot;`) or as plain JSON (`"..."`), and on
     * either side of the token depending on which blob rendered it. Take the nearest quoted
     * `https?://` string around any occurrence of the token in the raw HTML, skipping known
     * non-destination hosts (favicon cache, XML namespaces). Falls back to the opaque href when no
     * such blob is found.
     */
    private function resolveGotoUrl(string $href): string
    {
        $token = rtrim(substr($href, \strlen('/goto?url=')), '=');
        if ('' === $token) {
            return $href;
        }

        $best = null;
        $bestDistance = null;
        $searchFrom = 0;
        while (false !== ($tokenPos = strpos($this->html, $token, $searchFrom))) {
            $searchFrom = $tokenPos + 1;
            $windowStart = max(0, $tokenPos - 700);
            $window = substr($this->html, $windowStart, 700 + \strlen($token) + 700);
            $tokenOffset = $tokenPos - $windowStart;

            if (0 === preg_match_all('/(?:"|&quot;)(https?:\/\/[^"&]+)(?:"|&quot;)/', $window, $matches, \PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($matches[1] as [$candidate, $offset]) {
                if (str_contains($candidate, 'gstatic.com') || str_contains($candidate, 'w3.org') || str_contains($candidate, 'schema.org')) {
                    continue;
                }

                $host = parse_url($candidate, \PHP_URL_HOST);
                if (\is_string($host) && str_starts_with($host, 'adssettings.google.')) {
                    continue;
                }

                $path = parse_url($candidate, \PHP_URL_PATH);
                if (\is_string($path) && 1 === preg_match('/\.(?:avif|gif|jpe?g|png|svg|webp)$/i', $path)) {
                    continue;
                }

                $distance = min(abs($offset - $tokenOffset), abs($offset + \strlen($candidate) - $tokenOffset));
                if (null === $bestDistance || $distance < $bestDistance) {
                    $bestDistance = $distance;
                    $best = $candidate;
                }
            }
        }

        if (null === $best) {
            return $href;
        }

        $decoded = json_decode('"'.$best.'"');
        $destination = \is_string($decoded) && '' !== $decoded ? $decoded : $best;
        $path = parse_url($destination, \PHP_URL_PATH);
        $query = parse_url($destination, \PHP_URL_QUERY);
        if ((null === $path || '' === $path || '/' === $path) && (null === $query || '' === $query)) {
            return $href;
        }

        return $destination;
    }

    /**
     * Measured pixel positions, keyed by xpath. A measurement spawns a node process against the live
     * browser, and the AI Overview container is now asked for twice (getSerpFeatures, then
     * getAiOverviewCitations) — the page cannot move between them, so measure it once.
     *
     * @var array<string, int>
     */
    private array $pixelPosCache = [];

    protected function getPixelPosFor(?string $xpath): int
    {
        if ('' === $this->wsEndpoint) {
            return 0;
        }

        if (\in_array($xpath, ['', null], true)) {
            return 0;
        }

        if (isset($this->pixelPosCache[$xpath])) {
            return $this->pixelPosCache[$xpath];
        }

        $cmd = 'PUPPETEER_WS_ENDPOINT='.escapeshellarg($this->wsEndpoint).' '
            .'node '.escapeshellarg(__DIR__.'/../Puppeteer/pixelPos.js').' '.escapeshellarg($xpath);
        \Safe\exec($cmd, $output);

        // Empty output = pixelPos.js could not reach the browser WS endpoint.
        // Treat a missing pixel position as 0 (same as no wsEndpoint/xpath above)
        // rather than throwing — a transient browser hiccup must not abort the batch.
        /** @var string */
        $pixelPos = $output[0] ?? '0';

        return $this->pixelPosCache[$xpath] = (int) $pixelPos;
    }

    /**
     * The sites the AI Overview cites, deduplicated by URL, in reading order — the direct lane's
     * counterpart to semscraper's ai_overview_panel / _citation / _citation_source blocks, emitted
     * under the same `aiOverview` JSON key.
     *
     * The widget renders three link families inside its container, and they overlap: the in-text
     * citations (an `<a>` inside a `<mark>`), the sources panel (one `<a>` per `role="listitem"`
     * card) and the hover cards behind each in-text citation (the same URLs again). Deduplication
     * is therefore the point, not an optimisation. Classification is structural — `mark` and
     * `role="listitem"` are semantic HTML, unlike the obfuscated class names Google churns weekly.
     *
     * `citedInText` says the site is quoted inside the generated answer rather than merely listed as
     * a source. The brand is Google's own label for the site ("Odyssée Montagne"), taken from the
     * panel card; an in-text citation carries only the quoted phrase, so a later panel occurrence
     * upgrades it.
     *
     * Every citation shares the widget's own pixel position: measuring each link costs one node
     * process each (see getPixelPosFor) for a secondary datum, and the citation's rank already
     * carries the ordering.
     *
     * @return list<array{url: string, brand: string, pos: int, pixelPos: int, citedInText: bool}>
     */
    public function getAiOverviewCitations(): array
    {
        $container = null;
        if (! $this->exists(self::SERP_FEATURE_SELECTORS['ai_overview'], $container) || ! $container instanceof \DOMElement) {
            return [];
        }

        $pixelPos = $this->getPixelPosFor($container->getNodePath() ?? '');

        /** @var array<string, array{url: string, brand: string, pos: int, pixelPos: int, citedInText: bool}> $citations keyed by url */
        $citations = [];
        /** @var array<string, true> $labelled urls whose brand already comes from a source card, not from a quoted phrase */
        $labelled = [];
        foreach ((new Crawler($container))->filterXPath('descendant-or-self::a[@href]') as $link) {
            if (! $link instanceof \DOMElement) {
                continue;
            }

            $url = $link->getAttribute('href');
            // Only real destinations: Google's own chrome (share, privacy, "how AI Overviews work"),
            // `#` toggles and relative /search links are not citations.
            if (! str_starts_with($url, 'http') || str_contains(parse_url($url, \PHP_URL_HOST) ?: '', 'google.')) {
                continue;
            }

            ['brand' => $brand, 'fromPanel' => $fromPanel, 'citedInText' => $citedInText] = $this->describeAiOverviewLink($link, $container);

            if (isset($citations[$url])) {
                $citations[$url]['citedInText'] = $citations[$url]['citedInText'] || $citedInText;
                if ($fromPanel && '' !== $brand && ! isset($labelled[$url])) {
                    $citations[$url]['brand'] = $brand;
                    $labelled[$url] = true;
                }

                continue;
            }

            $citations[$url] = [
                'url' => $url,
                'brand' => $brand,
                'pos' => \count($citations) + 1,
                'pixelPos' => $pixelPos,
                'citedInText' => $citedInText,
            ];
            if ($fromPanel) {
                $labelled[$url] = true;
            }
        }

        return array_values($citations);
    }

    /**
     * Where a citation link sits inside the AI Overview, from its ancestors up to the container.
     *
     * A `mark` anywhere above it means the link is quoted in the generated answer; its only label is
     * then the quoted phrase itself, which is why a panel occurrence of the same URL overrides it.
     * Otherwise the link belongs to a source card, and the nearest ancestor carrying any text is that
     * card. Deliberately not keyed on `role="listitem"`: only the cards Google renders in the visible
     * carousel carry it, the rest sit in a bare div under the same `role="list"`, and that was 23% of
     * the citations.
     *
     * @return array{brand: string, fromPanel: bool, citedInText: bool}
     */
    private function describeAiOverviewLink(\DOMElement $link, \DOMElement $container): array
    {
        foreach ($this->ancestorsUpTo($link, $container) as $node) {
            if ('mark' === $node->nodeName) {
                return ['brand' => trim(Helper::htmlToPlainText($link->textContent)), 'fromPanel' => false, 'citedInText' => true];
            }
        }

        foreach ($this->ancestorsUpTo($link, $container) as $node) {
            $brand = $this->firstText($node);
            if ('' !== $brand) {
                return ['brand' => $this->isPageTitle($brand, $link) ? '' : $brand, 'fromPanel' => true, 'citedInText' => false];
            }
        }

        return ['brand' => '', 'fromPanel' => false, 'citedInText' => false];
    }

    /**
     * Google renders source cards in two shapes, and only one of them carries a site label. The rich
     * card leads with the site ("Odyssée Montagne", "YouTube") above the page title; the plain card
     * leads with the title itself — and taking its first text banked page titles as brands on the very
     * first SERP that reached prod ("Balades et randonnées | Champsaur Valgaudemar – Parc National des
     * Ecrins").
     *
     * The card's link carries the page title in its `aria-label` (plus a localised "Opens in new tab"),
     * so a first text the aria-label starts with is the title, not a brand. An empty brand is the right
     * answer there — the host is already known, and a title stored as a brand is a lie.
     */
    private function isPageTitle(string $brand, \DOMElement $link): bool
    {
        $title = trim(Helper::htmlToPlainText($link->getAttribute('aria-label')));

        return '' !== $title && str_starts_with($title, $brand);
    }

    /**
     * @return \Generator<int, \DOMElement> the node's ancestors, nearest first, excluding $stopAt
     */
    private function ancestorsUpTo(\DOMElement $node, \DOMElement $stopAt): \Generator
    {
        $parent = $node->parentNode;
        while ($parent instanceof \DOMElement && $parent !== $stopAt) {
            yield $parent;
            $parent = $parent->parentNode;
        }
    }

    /**
     * A source card renders the site's label first, then the page title, then a snippet — so the
     * first non-blank text node is the brand, without depending on the card's class names.
     */
    private function firstText(\DOMElement $node): string
    {
        $texts = (new \DOMXPath($node->ownerDocument ?? throw new \LogicException('detached node')))->query('.//text()', $node);
        foreach ($texts instanceof \DOMNodeList ? $texts : [] as $text) {
            if (! $text instanceof \DOMText) {
                continue;
            }

            $value = trim(Helper::htmlToPlainText($text->textContent));
            if ('' !== $value) {
                return $value;
            }
        }

        return '';
    }

    public function containsSerpFeature(string $serpFeatureName, int &$pos = 0): bool
    {
        $xpaths = self::SERP_FEATURE_SELECTORS[$serpFeatureName];
        if (! $this->exists($xpaths)) {
            return false;
        }

        $pos = $this->getPixelPosFor($this->getNode($xpaths)->getNodePath());

        return true;
    }

    /**
     * @return array<string, int>
     */
    public function getSerpFeatures(): array
    {
        $pos = 0;
        $result = [];
        foreach (array_keys(self::SERP_FEATURE_SELECTORS) as $serpFeatureName) {
            if ($this->containsSerpFeature($serpFeatureName, $pos)) {
                $result[$serpFeatureName] = $pos;
            }
        }

        return $result;
    }

    public function getPositionsZero(): SearchResult
    {
        try {
            // The snippet's own citation (inside the data-md="471" box) is the real source,
            // even when Google renders it as a "#:~:text=" jump-to-highlight link — take it
            // in priority. Only fall through to the next result link when the box carries none
            // (e.g. citation hidden behind a following "mnr-c"/carousel card outside the box).
            $linkNodePositionZero = $this->getNode([
                '//div[@data-md="471"]//a[starts-with(@href,\'http\')][not(starts-with(@href,\'https://www.google\'))][not(starts-with(@href,\'https://support.google\'))]',
                '//h2[text()=\'Extrait optimisé sur le Web\' or text()=\'Featured snippet from the web\']'
                    .'/following::a[starts-with(@href,\'http\')][not(starts-with(@href,\'https://www.google\'))][not(starts-with(@href,\'https://support.google\'))][not(ancestor::div[@data-md=\'78\'])][not(contains(@href,\'#:~:text=\'))][not(ancestor::div[contains(concat(" ",normalize-space(@class)," ")," LQCGqc ")])]',
            ]);
        } catch (\LogicException) {
            $linkNodePositionZero = null;
        }

        if (! $linkNodePositionZero instanceof \DOMElement) {
            file_put_contents('./debug/debug-position-zero.html', $this->html);

            throw new \LogicException('Google has changed its selector (position Zero)');
        }

        $href = $linkNodePositionZero->getAttribute('href');
        $fragmentPos = strpos($href, '#:~:text=');
        if (false !== $fragmentPos) {
            $href = substr($href, 0, $fragmentPos);
        }

        $toReturn = new SearchResult(1, 1, $href, $linkNodePositionZero->textContent, pixelPos: $this->getPixelPosFor($linkNodePositionZero->getNodePath() ?? ''));

        return $toReturn;
    }

    /**
     * @return string[]
     */
    public function getRelatedSearches(): array
    {
        $kw = [];
        $xpaths = self::RELATED;
        foreach ($xpaths as $xpath) {
            $nodes = $this->domCrawler->filterXPath($xpath);
            foreach ($nodes as $node) {
                if ('' !== $node->textContent) {
                    $kw[] = trim($node->textContent);
                }
            }
        }

        return $kw;
    }

    /**
     * @param string[] $xpaths
     */
    public function exists(array $xpaths, ?\DOMNode &$node = null): bool
    {
        try {
            $node = $this->getNode($xpaths);

            return true;
        } catch (\LogicException) {
            return false;
        }
    }

    /**
     * @param string[] $xpaths
     */
    public function getNode(array $xpaths): \DOMNode
    {
        foreach ($xpaths as $xpath) {
            $node = $this->domCrawler->filterXPath($xpath)->getNode(0);
            if (! $node instanceof \DOMNode) {
                continue;
            }

            if ('' === $node->nodeValue && 0 === $node->childNodes->length) {
                continue;
            }

            return $node;
        }

        throw new \LogicException('`'.implode('`, ', $xpaths).'` not found');
    }

    public function getLastExtractionMethod(): string
    {
        return $this->lastExtractionMethod;
    }

    public function toJson(): string
    {
        return \Safe\json_encode([
            'version' => '1',
            'extractedAt' => $this->extractedAt,
            'serpFeatures' => $this->getSerpFeatures(),
            'relatedSearches' => $this->getRelatedSearches(),
            'results' => $this->getResults(false),
            'alsoAsked' => $this->getAlsoAsked(),
            'aiOverview' => $this->getAiOverviewCitations(),
            'businessResults' => $this->extractBusinessResults(),
        ]);
    }
}
