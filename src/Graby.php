<?php

declare(strict_types=1);

namespace Graby;

use Graby\Config\ContentLinks;
use Graby\Config\ContentTypeAction;
use Graby\Config\LogLevel;
use Graby\Extractor\ContentExtractor;
use Graby\Extractor\HttpClient;
use Graby\HttpClient\EffectiveResponse;
use Graby\HttpClient\Plugin\CookiePlugin;
use Graby\SiteConfig\ConfigBuilder;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Http\Client\Common\PluginClient;
use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Http\Message\CookieJar;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Readability\Readability;
use SimplePie\Misc;
use Smalot\PdfParser\Parser as PdfParser;

/**
 * @todo add proxy
 * @todo add cache
 */
class Graby
{
    private LoggerInterface $logger;
    private readonly HttpClient $httpClient;
    private readonly ContentExtractor $extractor;
    private readonly ConfigBuilder $configBuilder;
    private readonly UriFactoryInterface $uriFactory;
    private bool $imgNoReferrer = false;
    private readonly ResponseFactoryInterface $responseFactory;
    private readonly StreamFactoryInterface $streamFactory;

    private ?string $prefetchedContent = null;

    public function __construct(
        private readonly GrabyConfig $config = new GrabyConfig(),
        ?ClientInterface $client = null,
        ?ConfigBuilder $configBuilder = null
    ) {
        $this->logger = new NullLogger();

        // Debug mode can be activated by passing `debug: true` to `GrabyConfig`
        // More details on the retrieved code and its consequent modifications can be obtained by passing `logLevel: LogLevel::Debug` to `GrabyConfig`
        if ($this->config->debug) {
            $this->logger = new Logger('graby');

            // This statement has to be before Level::Info to catch all DEBUG messages
            if (LogLevel::Debug === $this->config->logLevel) {
                $fp = fopen(__DIR__ . '/../log/html.log', 'w');
                if (false !== $fp) {
                    // Emptying of the HTML logfile to avoid gigantic logs
                    fclose($fp);
                }

                $this->logger->pushHandler(new StreamHandler(__DIR__ . '/../log/html.log', Level::Debug));
            }

            $this->logger->pushHandler(new StreamHandler(__DIR__ . '/../log/graby.log', Level::Info, false));
        }

        $configBuilder ??= new ConfigBuilder(
            $this->config->extractor->configBuilder,
            $this->logger
        );
        $this->configBuilder = $configBuilder;

        $this->extractor = new ContentExtractor(
            $this->config->extractor,
            $this->logger,
            $this->configBuilder
        );

        $this->httpClient = new HttpClient(
            $client ?: new PluginClient(Psr18ClientDiscovery::find(), [new CookiePlugin(new CookieJar())]),
            $this->config->httpClient,
            $this->logger,
            $this->extractor
        );

        $this->responseFactory = Psr17FactoryDiscovery::findResponseFactory();
        $this->streamFactory = Psr17FactoryDiscovery::findStreamFactory();
        $this->uriFactory = Psr17FactoryDiscovery::findUriFactory();
    }

    /**
     * Redefine all loggers.
     */
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
        $this->extractor->setLogger($logger);
        $this->httpClient->setLogger($logger);
    }

    /**
     * Reload configuration files.
     *
     * @see ConfigBuilder::loadConfigFiles
     */
    public function reloadConfigFiles(): void
    {
        $this->configBuilder->loadConfigFiles();
    }

    public function setContentAsPrefetched(string $content): void
    {
        $this->prefetchedContent = $content;
    }

    /**
     * Fetch content from the given url and return a readable content.
     *
     * @param string|UriInterface $url
     */
    public function fetchContent($url): Content
    {
        $this->logger->info('Graby is ready to fetch');

        $url = $this->validateUrl($url);
        $infos = $this->doFetchContent($url);

        // generate summary
        $summary = $this->getExcerpt($infos->getHtml());

        return $infos->withSummary($summary);
    }

    public function toggleImgNoReferrer(bool $toggle = false): void
    {
        $this->imgNoReferrer = $toggle;
    }

    /**
     * Cleanup HTML from a DOMElement or a string.
     *
     * @param string|\DOMElement $contentBlock a DOM element or UTF-8-encoded HTML fragment
     */
    public function cleanupHtml($contentBlock, UriInterface $url): string
    {
        $readability = null;
        $originalContentBlock = \is_string($contentBlock) ? $contentBlock : $contentBlock->textContent;

        // if content is pure html, convert it
        if (\is_string($contentBlock)) {
            $result = $this->extractor->process($contentBlock, $url);

            $contentBlock = $result->content;
            $readability = $result->readability;
        } else {
            // because we still need to retrieve readability for later cleanup
            $result = $this->extractor->process($contentBlock->textContent, $url);
            $readability = $result->readability;
        }

        // in case of extractor failed
        if (null === $contentBlock) {
            $this->logger->info('Cleanup html failed. Return given content (a bit cleaned)');

            return trim($this->cleanupXss($originalContentBlock));
        }

        $readability->clean($contentBlock, 'select');

        if ($this->config->rewriteRelativeUrls) {
            $this->makeAbsolute($url, $contentBlock);
        }

        // footnotes
        if (ContentLinks::Footnotes === $this->config->contentLinks && !str_contains($url->getHost(), 'wikipedia.org') && $readability) {
            $readability->addFootnotes($contentBlock);
        }

        $contentBlock->normalize();

        // remove empty text nodes
        foreach ($contentBlock->childNodes as $n) {
            if ($n instanceof \DOMText && '' === trim($n->textContent)) {
                $contentBlock->removeChild($n);
            }
        }

        // remove nesting: <div><div><div><p>test</p></div></div></div> = <p>test</p>
        while (1 === $contentBlock->childNodes->length && $contentBlock->firstChild instanceof \DOMElement) {
            // only follow these tag names
            if (!\in_array(strtolower($contentBlock->tagName), ['div', 'article', 'section', 'header', 'footer'], true)) {
                break;
            }

            $contentBlock = $contentBlock->firstChild;
        }

        // set or replace referrerpolicy to no-referrer in img tags
        if ($this->imgNoReferrer) {
            $imgTags = $contentBlock->getElementsByTagName('img');
            foreach ($imgTags as $img) {
                $img->setAttribute('referrerpolicy', 'no-referrer');
            }
        }

        // convert content block to HTML string
        // Need to preserve things like body: //img[@id='feature']
        if (\in_array(strtolower($contentBlock->tagName), ['div', 'article', 'section', 'header', 'footer', 'li', 'td'], true)) {
            $html = $contentBlock->innerHTML;
        } else {
            // essentially outerHTML
            $html = $contentBlock->ownerDocument->saveXML($contentBlock);
        }

        // post-processing cleanup
        $html = preg_replace('!<p>[\s\h\v]*</p>!u', '', (string) $html);
        if (ContentLinks::Remove === $this->config->contentLinks) {
            $html = preg_replace('!</?a[^>]*>!', '', (string) $html);
        }

        $this->logger->debug('Body after cleanupHtml, before cleanupXss', ['html' => $html]);

        return trim($this->cleanupXss((string) $html));
    }

    private function getResponseForPrefetchedContent(UriInterface $url): EffectiveResponse
    {
        return new EffectiveResponse(
            $url,
            $this->responseFactory->createResponse(200)->withHeader('content-type', 'text/html')->withBody($this->streamFactory->createStream($this->prefetchedContent))
        );
    }

    /**
     * Do fetch content from an url.
     */
    private function doFetchContent(UriInterface $url): Content
    {
        $siteConfig = $this->configBuilder->buildFromUrl($url);

        if (null === $this->prefetchedContent) {
            $this->logger->info('Fetching url: {url}', ['url' => (string) $url]);
            $response = $this->httpClient->fetch($url, false, $siteConfig->http_header);
        } else {
            $this->logger->info('Content provided as prefetched for url: {url}', ['url' => (string) $url]);
            $response = $this->getResponseForPrefetchedContent($url);
        }

        $effectiveUrl = $response->getEffectiveUri();
        $effectiveUrl = $effectiveUrl->withPath(str_replace(' ', '%20', $effectiveUrl->getPath()));
        $response = $response->withEffectiveUri($effectiveUrl);
        if (!$this->isUrlAllowed((string) $effectiveUrl)) {
            throw new \Exception(\sprintf('Url "%s" is not allowed to be parsed.', $effectiveUrl));
        }

        // check if action defined for returned Content-Type, like image, pdf, audio or video
        $mimeInfo = $this->getMimeActionInfo($response->getResponse());
        $infos = $this->handleMimeAction($mimeInfo, $response);
        if (null !== $infos) {
            return $infos;
        }

        $html = $this->convert2Utf8($response->getResponse());

        $this->logger->debug('Fetched HTML', ['html' => $html]);

        // Remove empty lines to avoid runaway evaluation of following regex on badly coded websites
        $re = '/^[ \t]*[\r\n]+/m';
        $htmlCleaned = preg_replace($re, '', $html);

        // Remove empty nodes (except audio, iframe, img, source, td and th)
        $re = '/<(?!audio|iframe|img|source|td|th)([^>\s]+)[^>]*>(?:<br \/>|&nbsp;|&thinsp;|&ensp;|&emsp;|&#8201;|&#8194;|&#8195;|\s)*<\/\1>/m';
        $html = preg_replace($re, '', (string) $htmlCleaned);

        // in case html string is too long, keep the html uncleaned to avoid empty html
        if (\PREG_JIT_STACKLIMIT_ERROR === preg_last_error()) {
            $html = $htmlCleaned;
            $this->logger->debug('Failed to properly clean HTML from empty nodes');
        }

        $this->logger->debug('HTML after regex empty nodes stripping', ['html' => $html]);

        // check site config for single page URL - fetch it if found
        $isSinglePage = false;
        if ($this->config->singlepage && null === $this->prefetchedContent && null !== ($singlePageResponse = $this->getSinglePage($html, $effectiveUrl))) {
            $isSinglePage = true;
            $effectiveUrl = $singlePageResponse->getEffectiveUri();

            // check if action defined for returned Content-Type
            $mimeInfo = $this->getMimeActionInfo($singlePageResponse->getResponse());
            $infos = $this->handleMimeAction($mimeInfo, $singlePageResponse);
            if (null !== $infos) {
                return $infos;
            }

            $html = $this->convert2Utf8($singlePageResponse->getResponse());
            $this->logger->info('Retrieved single-page view from "{url}"', ['url' => (string) $effectiveUrl]);

            unset($singlePageResponse);
        }

        $this->logger->info('Attempting to extract content');

        $extractedContent = $this->extractor->process($html, $effectiveUrl);
        $readability = $extractedContent->readability;
        $contentBlock = $extractedContent->content;
        $extractedTitle = $extractedContent->title;
        $extractedLanguage = $extractedContent->language;
        $extractedDate = $extractedContent->date;
        $extractedAuthors = $extractedContent->authors;
        $extractedImage = $extractedContent->image;

        // ensure image is absolute
        if (null !== $extractedImage) {
            $extractedImage = $this->makeAbsoluteStr($effectiveUrl, $extractedImage);
        }

        // in case of no language were found, try using headers Content-Language
        $contentLanguage = $response->getResponse()->getHeaderLine('content-language');
        if (empty($extractedLanguage) && !empty($contentLanguage)) {
            $extractedLanguage = $contentLanguage;
        }

        // Deal with multi-page articles
        $isMultiPage = (!$isSinglePage && $extractedContent->isSuccess && null !== $extractedContent->nextPageUrl);
        if ($this->config->multipage && null === $this->prefetchedContent && $isMultiPage) {
            $this->logger->info('Attempting to process multi-page article');
            // store first page to avoid parsing it again (previous url content is in `$contentBlock`)
            $multiPageUrls = [
                (string) $effectiveUrl,
            ];
            $multiPageContent = [];

            $nextPageUrl = $extractedContent->nextPageUrl;
            while ($nextPageUrl) {
                $this->logger->info('Processing next page: {url}', ['url' => (string) $nextPageUrl]);
                // If we've got URL, resolve against $url
                $nextPageUrl = $this->makeAbsoluteStr($effectiveUrl, $nextPageUrl);
                if (null === $nextPageUrl) {
                    $this->logger->info('Failed to resolve against: {url}', ['url' => (string) $effectiveUrl]);
                    $multiPageContent = [];
                    break;
                }

                // check it's not what we have already!
                if (\in_array((string) $nextPageUrl, $multiPageUrls, true)) {
                    $this->logger->info('URL already processed');
                    $multiPageContent = [];
                    break;
                }

                // it's not, store it for later check & so let's attempt to fetch it
                $multiPageUrls[] = (string) $nextPageUrl;

                $response = $this->httpClient->fetch($nextPageUrl, false, $siteConfig->http_header);

                // make sure mime type is not something with a different action associated
                $mimeInfo = $this->getMimeActionInfo($response->getResponse());

                if (isset($mimeInfo['action'])) {
                    $this->logger->info('MIME type requires different action');
                    $multiPageContent = [];
                    break;
                }

                $nextPageExtractedContent = $this->extractor->process(
                    $this->convert2Utf8($response->getResponse()),
                    $nextPageUrl
                );

                if (!$nextPageExtractedContent->isSuccess) {
                    $this->logger->info('Failed to extract content');
                    $multiPageContent = [];
                    break;
                }

                $multiPageContent[] = clone $nextPageExtractedContent->content;
                $nextPageUrl = $nextPageExtractedContent->nextPageUrl;
            }

            // did we successfully deal with this multi-page article?
            if (empty($multiPageContent)) {
                $this->logger->info('Failed to extract all parts of multi-page article, so not going to include them');
                $page = $readability->dom->createElement('p');
                \assert(false !== $page); // For PHPStan
                $page->innerHTML = '<em>This article appears to continue on subsequent pages which we could not extract</em>';
                $multiPageContent[] = $page;
            }

            foreach ($multiPageContent as $page) {
                $page = $contentBlock->ownerDocument->importNode($page, true);
                $contentBlock->appendChild($page);
            }

            unset($multiPageUrls, $multiPageContent, $nextPageUrl, $page);
        }

        $res = new Content(
            effectiveResponse: $response->withEffectiveUri($effectiveUrl),
            html: $this->config->errorMessage,
            title: $extractedTitle ?: $this->config->errorMessageTitle,
            language: $extractedLanguage,
            date: $extractedDate,
            authors: $extractedAuthors,
            image: (string) $extractedImage,
            isNativeAd: $extractedContent->isNativeAd
        );

        // if we failed to extract content...
        if (!$extractedContent->isSuccess || null === $contentBlock) {
            $this->logger->info('Extract failed');

            return $res;
        }

        $res = $res->withHtml($this->cleanupHtml($contentBlock, $effectiveUrl));

        $this->logger->info('Returning data (most interesting ones): {data}', ['data' => $res->withHtml('(only length for debug): ' . \strlen($res->getHtml()))]);

        return $res;
    }

    /**
     * Validate & clean the given url.
     *
     * @param string|UriInterface $uri
     */
    private function validateUrl($uri): UriInterface
    {
        if (\is_string($uri)) {
            $uri = trim($uri);

            // Human-entered protocol-less URLs.
            if (0 === preg_match('(^(https?|feed)://.+)i', $uri)) {
                $uri = 'http://' . $uri;
            }

            $uri = $this->uriFactory->createUri($uri);
        }

        if ('feed' === $uri->getScheme()) {
            // Check for feed URL
            $uri = $uri->withScheme('http');
        }

        if (preg_match('/[\x80-\xff]/', $uri->getHost())) {
            $uriIdnSafe = idn_to_ascii($uri->getHost());

            if (false === $uriIdnSafe) {
                throw new \InvalidArgumentException(\sprintf('Url "%s" is not valid IDN to ascii.', (string) $uri));
            }

            $uri = $uri->withHost($uriIdnSafe);
        }

        if (\strlen($uri->getPath()) && preg_match('/[\x80-\xff]/', $uri->getPath())) {
            $path = [];
            foreach (explode('/', $uri->getPath()) as $value) {
                $path[] = urlencode($value);
            }

            $uri = $uri->withPath(implode('/', $path));
        }

        // everything should be converted, rebuild the final url
        $url = (string) $uri;

        if (false === filter_var($url, \FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException(\sprintf('Url "%s" is not valid.', $url));
        }

        $url = filter_var($url, \FILTER_SANITIZE_URL);

        if (false === $url) {
            throw new \InvalidArgumentException(\sprintf('Sanitizing url "%s" failed.', $url));
        }

        if (false === $this->isUrlAllowed($url)) {
            throw new \InvalidArgumentException(\sprintf('Url "%s" is not allowed to be parsed.', $url));
        }

        return $this->uriFactory->createUri($url);
    }

    private function isUrlAllowed(string $url): bool
    {
        if (!empty($this->config->allowedUrls)) {
            foreach ($this->config->allowedUrls as $allowurl) {
                if (false !== stristr($url, $allowurl)) {
                    return true;
                }
            }
        } else {
            foreach ($this->config->blockedUrls as $blockurl) {
                if (false !== stristr($url, $blockurl)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Based on content-type http header, decide what to do.
     *
     * @return array{
     *   mime: '',
     * }|array{
     *   mime: string,
     *   type: string,
     *   subtype: string,
     * }|array{
     *   mime: string,
     *   type: string,
     *   subtype: string,
     *   action: ContentTypeAction,
     *   name: string,
     * } E.g. `['mime'=>'image/jpeg', 'type'=>'image', 'subtype'=>'jpeg', 'action'=>ContentTypeAction::Link, 'name'=>'Image']`
     */
    private function getMimeActionInfo(ResponseInterface $response): array
    {
        $contentType = $response->getHeaderLine('content-type');

        // check if action defined for returned Content-Type
        $info = [
            'mime' => '',
        ];

        if (preg_match('!\s*(([-\w]+)/([-\w\+]+))!im', $contentType, $match)) {
            // look for full mime type (e.g. image/jpeg) or just type (e.g. image)
            // match[1] = full mime type, e.g. image/jpeg
            // match[2] = first part, e.g. image
            // match[3] = last part, e.g. jpeg
            $info['mime'] = trim($match[1]);
            $info['type'] = trim($match[2]);
            $info['subtype'] = trim($match[3]);

            foreach ([$info['mime'], $info['type']] as $mime) {
                if (isset($this->config->contentTypeExc[$mime])) {
                    $info['action'] = $this->config->contentTypeExc[$mime]['action'];
                    $info['name'] = $this->config->contentTypeExc[$mime]['name'];

                    break;
                }
            }
        }

        return $info;
    }

    /**
     * Handle action related to mime type detection.
     * These action can be exclude or link to handle custom content (like image, video, pdf, etc ..).
     *
     * @param array{
     *   mime: '',
     * }|array{
     *   mime: string,
     *   type: string,
     *   subtype: string,
     * }|array{
     *   mime: string,
     *   type: string,
     *   subtype: string,
     *   action: ContentTypeAction,
     *   name: string,
     * } $mimeInfo From getMimeActionInfo() function
     */
    private function handleMimeAction(array $mimeInfo, EffectiveResponse $response): ?Content
    {
        if (!isset($mimeInfo['action'])) {
            return null;
        }

        $effectiveUrl = $response->getEffectiveUri();
        $body = (string) $response->getResponse()->getBody();

        $infos = new Content(
            // at this point status will always be considered as 200
            effectiveResponse: $response,
            html: '',
            title: $mimeInfo['name'],
            language: '',
            date: null,
            authors: [],
            image: '',
            isNativeAd: false
        );

        if (ContentTypeAction::Exclude === $mimeInfo['action']) {
            throw new \Exception(\sprintf('This is url "%s" is blocked by mime action.', $effectiveUrl));
        }

        $infos = $infos->withHtml('<a href="' . $effectiveUrl . '">Download ' . $mimeInfo['name'] . '</a>');

        if ('image' === $mimeInfo['type']) {
            $infos = $infos->withHtml('<a href="' . $effectiveUrl . '"><img src="' . $effectiveUrl . '" alt="' . $mimeInfo['name'] . '" /></a>');
        }

        if ('application/pdf' === $mimeInfo['mime']) {
            $parser = new PdfParser();
            $pdf = $parser->parseContent($body);

            // tiny hack to avoid character like �
            $html = mb_convert_encoding(nl2br($pdf->getText()), 'UTF-8', 'UTF-8');

            // strip away unwanted chars (that usualy came from PDF extracted content)
            // @see http://www.phpwact.org/php/i18n/charsets#common_problem_areas_with_utf-8
            $html = preg_replace('/[^\x{0009}\x{000a}\x{000d}\x{0020}-\x{D7FF}\x{E000}-\x{FFFD}]+/u', ' ', (string) $html);
            \assert(null !== $html); // For PHPStan

            $infos = $infos->withHtml($html);

            // update title in case of details are present
            $details = $pdf->getDetails();

            // Title can be a string or an array with one key
            if (isset($details['Title'])) {
                if (\is_array($details['Title']) && isset($details['Title'][0]) && '' !== trim((string) $details['Title'][0])) {
                    $infos = $infos->withTitle($details['Title'][0]);
                } elseif (\is_string($details['Title']) && '' !== trim($details['Title'])) {
                    $infos = $infos->withTitle($details['Title']);
                }
            }

            if (isset($details['Author'])) {
                if (\is_array($details['Author']) && isset($details['Author'][0]) && '' !== trim((string) $details['Author'][0])) {
                    $infos = $infos->withAuthors([$details['Author'][0]]);
                } elseif (\is_string($details['Author']) && '' !== trim($details['Author'])) {
                    $infos = $infos->withAuthors([$details['Author']]);
                }
            }

            if (isset($details['CreationDate'])) {
                if (\is_array($details['CreationDate']) && isset($details['CreationDate'][0]) && '' !== trim((string) $details['CreationDate'][0])) {
                    $infos = $infos->withDate($this->extractor->validateDate($details['CreationDate'][0]));
                } elseif (\is_string($details['CreationDate']) && '' !== trim($details['CreationDate'])) {
                    $infos = $infos->withDate($this->extractor->validateDate($details['CreationDate']));
                }
            }
        }

        if ('text/plain' === $mimeInfo['mime']) {
            $infos = $infos->withHtml(
                '<pre>' .
                $this->cleanupXss(
                    $this->convert2Utf8($response->getResponse()->withBody($this->streamFactory->createStream($body)))
                ) . '</pre>'
            );
        }

        $cleanHtml = $this->cleanupXss((string) $infos->getHtml());

        return $infos->withHtml($cleanHtml);
    }

    /**
     * returns single page response, or null if not found.
     */
    private function getSinglePage(string $html, UriInterface $url): ?EffectiveResponse
    {
        $this->logger->info('Looking for site config files to see if single page link exists');
        $siteConfig = $this->configBuilder->buildFromUrl($url);

        // no single page found?
        if (empty($siteConfig->single_page_link)) {
            $this->logger->info('No "single_page_link" config found');

            return null;
        }

        // Build DOM tree from HTML
        $readability = new Readability($html, (string) $url);
        $readability->loadHtml();
        $xpath = new \DOMXPath($readability->dom);

        // Loop through single_page_link xpath expressions
        $singlePageUrl = null;

        foreach ($siteConfig->single_page_link as $pattern) {
            // Do we have conditions?
            $condition = $siteConfig->getIfPageContainsCondition('single_page_link', $pattern);

            if ($condition) {
                $elems = $xpath->evaluate($condition, $readability->dom);

                // move on to next single_page_link XPath in case condition isn't met
                if (!($elems instanceof \DOMNodeList && $elems->length > 0)) {
                    continue;
                }
            }

            $elems = $xpath->evaluate($pattern, $readability->dom);

            if (\is_string($elems)) {
                $singlePageUrl = trim($elems);
                break;
            } elseif ($elems instanceof \DOMNodeList && $elems->length > 0) {
                foreach ($elems as $item) {
                    if ($item instanceof \DOMElement && $item->hasAttribute('href')) {
                        $singlePageUrl = $item->getAttribute('href');
                        break 2;
                    } elseif ($item instanceof \DOMAttr && $item->value) {
                        $singlePageUrl = $item->value;
                        break 2;
                    }
                }
            }
        }

        if (!$singlePageUrl) {
            $this->logger->info('No single page url found');

            return null;
        }

        // try to resolve against $url
        $singlePageUrl = $this->makeAbsoluteStr($url, $singlePageUrl);

        // check it's not what we have already!
        if (null !== $singlePageUrl && $singlePageUrl !== $url) {
            // it's not, so let's try to fetch it...
            $headers = $siteConfig->http_header;

            if ($url->getHost() !== $singlePageUrl->getHost()) {
                $targetSiteConfig = $this->configBuilder->buildForHost($singlePageUrl->getHost());
                $headers = $targetSiteConfig->http_header;
            }
            $response = $this->httpClient->fetch($singlePageUrl, false, $headers);

            if ($response->getResponse()->getStatusCode() < 300) {
                $this->logger->info('Single page content found with url', ['url' => (string) $singlePageUrl]);

                return $response;
            }
        }

        $this->logger->info('No content found with url', ['url' => (string) $singlePageUrl]);

        return null;
    }

    /**
     * Make an absolute url from an element.
     *
     * @param \DOMElement $elem Element on which we'll retrieve the attribute
     */
    private function makeAbsolute(UriInterface $base, \DOMElement $elem): void
    {
        $tagAttrMap = ['a' => 'href', 'img' => 'src', 'iframe' => 'src'];

        $nodeName = strtolower($elem->nodeName);
        if (isset($tagAttrMap[$nodeName])) {
            $this->makeAbsoluteAttr($base, $elem, $tagAttrMap[$nodeName]);
        }

        foreach ($tagAttrMap as $tag => $attr) {
            foreach ($elem->getElementsByTagName($tag) as $e) {
                $this->makeAbsoluteAttr($base, $e, $attr);
            }
        }

        $this->makeAbsoluteSrcset($base, $elem);

        foreach (['img', 'source'] as $tag) {
            foreach ($elem->getElementsByTagName($tag) as $e) {
                $this->makeAbsoluteSrcset($base, $e);
            }
        }
    }

    /**
     * Make an attribute absolute (href or src).
     *
     * @param \DOMNode $e    Element on which we'll retrieve the attribute
     * @param string   $attr Attribute that contains the url to absolutize
     */
    private function makeAbsoluteAttr(UriInterface $base, \DOMNode $e, string $attr): void
    {
        if (!$e instanceof \DOMElement || !$e->attributes->getNamedItem($attr)) {
            return;
        }

        // Trim leading and trailing white space. I don't really like this but
        // unfortunately it does appear on some sites. e.g.  <img src=" /path/to/image.jpg" />
        $url = trim(str_replace('%20', ' ', $e->getAttribute($attr)));
        $url = str_replace(' ', '%20', $url);

        $absolute = $url;

        // avoid converting anchor link to absolute anchor link (it'll then be broken in the UI)
        if (!preg_match('!^(https?://|#)!i', $url)) {
            try {
                $absolute = $this->makeAbsoluteStr($base, $url);
            } catch (\Exception) {
                $this->logger->info('Wrong content url', ['url' => (string) $url]);
            }
        }

        if (null !== $absolute) {
            $e->setAttribute($attr, (string) $absolute);
        }
    }

    /**
     * Make every url of a srcset attribute absolute.
     *
     * @param \DOMElement $e Element on which we'll retrieve the attribute
     */
    private function makeAbsoluteSrcset(UriInterface $base, \DOMElement $e): void
    {
        if (!$e->hasAttribute('srcset')) {
            return;
        }

        // An url can contain commas but can't end with one, and is followed by an optional descriptor (like `2x` or `800w`).
        $srcset = preg_replace_callback(
            '/([^\s,]\S*(?<!,))(\s[^,]*)?/',
            function (array $matches) use ($base): string {
                $url = $matches[1];

                // already absolute (or a data uri)
                if (preg_match('!^[a-z][a-z0-9+.-]*:!i', $url)) {
                    return $matches[0];
                }

                try {
                    $url = $this->makeAbsoluteStr($base, $url) ?? $url;
                } catch (\Exception) {
                    $this->logger->info('Wrong content url', ['url' => $url]);
                }

                return $url . ($matches[2] ?? '');
            },
            $e->getAttribute('srcset')
        );

        if (null !== $srcset) {
            $e->setAttribute('srcset', $srcset);
        }
    }

    /**
     * Make an $url absolute based on the $base.
     *
     * @param string $url Url to make it absolute
     */
    private function makeAbsoluteStr(UriInterface $base, string $url): ?UriInterface
    {
        if (!$url) {
            return null;
        }

        $url = $this->uriFactory->createUri($url);

        if (Uri::isAbsolute($url)) {
            return $url;
        }

        // in case the url has no host
        if ('' === $base->getAuthority()) {
            return null;
        }

        return UriResolver::resolve($base, $url);
    }

    /**
     * Truncate text.
     *
     * @see https://github.com/twigphp/Twig-extensions/blob/449e3c8a9ffad7c2479c7864557275a32b037499/lib/Twig/Extensions/Extension/Text.php#L40
     */
    private function getExcerpt(string $text, int $length = 250, ?string $separator = ' &hellip;'): string
    {
        // use regex instead of strip_tags to left some spaces when removing tags
        $text = preg_replace('#<[^>]+>#', ' ', (string) $text);

        // trim whitespace at beginning or end of string
        // See: http://stackoverflow.com/a/4167053/569101
        $text = preg_replace('/^[\pZ\pC]+|[\pZ\pC]+$/u', '', (string) $text);
        // clean new lines and tabs
        $text = trim((string) preg_replace("/[\n\r\t ]+/", ' ', (string) $text), ' ');

        if (mb_strlen($text) > $length) {
            // If breakpoint is on the last word, return the text without separator.
            $breakpoint = mb_strpos($text, ' ', $length);
            if (false === $breakpoint) {
                return $text;
            }

            return rtrim(mb_substr($text, 0, $breakpoint)) . $separator;
        }

        return $text;
    }

    /**
     * Convert string to utf8
     * (uses HTTP headers and HTML to find encoding).
     *
     * Adapted from http://stackoverflow.com/questions/910793/php-detect-encoding-and-make-everything-utf-8
     */
    private function convert2Utf8(ResponseInterface $response): string
    {
        $contentType = $response->getHeaderLine('content-type');
        $html = (string) $response->getBody();

        if (empty($html) || empty($contentType)) {
            return $html;
        }

        $encoding = null;
        // remove strange things
        $html = str_replace('</[>', '', $html);

        if (!preg_match_all('/([^;]+)(?:;\s*charset=["\']?([^;"\'\n]*))?/im', $contentType, $match, \PREG_SET_ORDER)) {
            // error parsing the response
            $this->logger->info('Could not find Content-Type header in HTTP response', ['headers' => $response->getHeaders()]);
        } else {
            // get last matched element (in case of redirects)
            $match = end($match);

            if (isset($match[2])) {
                $encoding = trim($match[2], "\"' \r\n\0\x0B\t");
            }
        }

        // TODO: check to see if encoding is supported (can we convert it?)
        // If it's not, result will be empty string.
        // For now we'll check for invalid encoding types returned by some sites, e.g. 'none'
        // Problem URL: http://facta.co.jp/blog/archives/20111026001026.html
        if (empty($encoding) || 'none' === $encoding) {
            // search for encoding in HTML - only look at the first 50000 characters
            // Why 50000? See, for example, http://www.lemonde.fr/festival-de-cannes/article/2012/05/23/deux-cretes-en-goguette-sur-la-croisette_1705732_766360.html
            // TODO: improve this so it looks at smaller chunks first
            $html_head = substr($html, 0, 50000);
            if (preg_match('/^<\?xml\s+version=(?:"[^"]*"|\'[^\']*\')\s+encoding=("[^"]*"|\'[^\']*\')/s', $html_head, $match)) {
                $encoding = trim($match[1], '"\'');
            } elseif (preg_match('/<meta\s+http-equiv\s*=\s*["\']?Content-Type["\']? content\s*=\s*["\'][^;]+;\s*charset=["\']?([^;"\'>]+)/i', $html_head, $match)) {
                $encoding = trim($match[1]);
            } elseif (preg_match_all('/<meta\s+([^>]+)>/i', $html_head, $match)) {
                foreach ($match[1] as $_test) {
                    if (preg_match('/charset\s*=\s*["\']?([^"\']+)/i', $_test, $_m)) {
                        $encoding = trim($_m[1]);
                        break;
                    }
                }
            }
        }

        $encoding = strtolower(trim((string) $encoding));

        // Prefetched HTML has no HTTP charset, but may already be UTF-8.
        if ('' === $encoding && null !== $this->prefetchedContent && mb_check_encoding($html, 'UTF-8')) {
            $encoding = 'utf-8';
        }

        // fix bad encoding values
        if ('iso-8850-1' === $encoding) {
            $encoding = 'iso-8859-1';
        }

        if (empty($encoding) || 'iso-8859-1' === $encoding) {
            // replace MS Word smart qutoes
            $trans = [];
            $trans[\chr(130)] = '&sbquo;'; // Single Low-9 Quotation Mark
            $trans[\chr(131)] = '&fnof;'; // Latin Small Letter F With Hook
            $trans[\chr(132)] = '&bdquo;'; // Double Low-9 Quotation Mark
            $trans[\chr(133)] = '&hellip;'; // Horizontal Ellipsis
            $trans[\chr(134)] = '&dagger;'; // Dagger
            $trans[\chr(135)] = '&Dagger;'; // Double Dagger
            $trans[\chr(136)] = '&circ;'; // Modifier Letter Circumflex Accent
            $trans[\chr(137)] = '&permil;'; // Per Mille Sign
            $trans[\chr(138)] = '&Scaron;'; // Latin Capital Letter S With Caron
            $trans[\chr(139)] = '&lsaquo;'; // Single Left-Pointing Angle Quotation Mark
            $trans[\chr(140)] = '&OElig;'; // Latin Capital Ligature OE
            $trans[\chr(145)] = '&lsquo;'; // Left Single Quotation Mark
            $trans[\chr(146)] = '&rsquo;'; // Right Single Quotation Mark
            $trans[\chr(147)] = '&ldquo;'; // Left Double Quotation Mark
            $trans[\chr(148)] = '&rdquo;'; // Right Double Quotation Mark
            $trans[\chr(149)] = '&bull;'; // Bullet
            $trans[\chr(150)] = '&ndash;'; // En Dash
            $trans[\chr(151)] = '&mdash;'; // Em Dash
            $trans[\chr(152)] = '&tilde;'; // Small Tilde
            $trans[\chr(153)] = '&trade;'; // Trade Mark Sign
            $trans[\chr(154)] = '&scaron;'; // Latin Small Letter S With Caron
            $trans[\chr(155)] = '&rsaquo;'; // Single Right-Pointing Angle Quotation Mark
            $trans[\chr(156)] = '&oelig;'; // Latin Small Ligature OE
            $trans[\chr(159)] = '&Yuml;'; // Latin Capital Letter Y With Diaeresis
            $html = strtr($html, $trans);
        }

        if ('utf-8' !== $encoding) {
            // https://www.w3.org/International/articles/http-charset/index#charset
            // HTTP 1.1 says that the default charset is ISO-8859-1
            $encoding = $encoding ?: 'iso-8859-1';
            $this->logger->info('Converting to UTF-8', ['encoding' => $encoding]);

            $converted = Misc::change_encoding($html, $encoding, 'utf-8');

            return false === $converted ? $html : (string) $converted;
        }

        $this->logger->info('Treating as UTF-8', ['encoding' => $encoding]);

        return $html;
    }

    /**
     * Try to cleanup XSS using htmLawed.
     */
    private function cleanupXss(string $html): string
    {
        if (false === $this->config->xssFilter) {
            return $html;
        }

        $this->logger->info('Filtering HTML to remove XSS');

        $html = htmLawed(
            $html,
            [
                'safe' => 1,
                // Keep iframe, but remove meta, style and link elements.
                'elements' => '*+iframe-meta-style-link',
                'deny_attribute' => 'style,srcdoc',
                'comment' => 1,
                'cdata' => 1,
            ]
        );

        return mb_scrub($html, 'UTF-8');
    }
}
