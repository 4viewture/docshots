<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Materialize;

use FourViewture\Docshots\Configuration\DocshotsSettings;
use Psr\Http\Message\UriInterface;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Derives frontend and backend URLs from the page id.
 *
 * The page URL comes from the site router. If a site base URL is configured,
 * it replaces scheme, host and port (the path stays as TYPO3 generates it),
 * so the runner can use e.g. https://docshots.ddev.site while the site base is "/".
 * Without a site for the page, ?id=<uid> on the site base URL is used.
 */
final class UrlBuilder
{
    public function __construct(private readonly SiteFinder $siteFinder) {}

    /**
     * @param array<string, mixed> $parameters additional query parameters (e.g. tx_news_pi1[news]),
     *        routed by the site (route enhancers, cHash)
     */
    public function pageUrl(int $pageUid, DocshotsSettings $settings, array $parameters = []): string
    {
        try {
            $site = $this->siteFinder->getSiteByPageId($pageUid);
            $uri = $site->getRouter()->generateUri($pageUid, $parameters);
        } catch (\Throwable $e) {
            if ($settings->siteBaseUrl === '') {
                throw new \RuntimeException(
                    sprintf('No URL for page %d (%s). Configure a site for it or set --base-url.', $pageUid, $e->getMessage()),
                    1760620301,
                    $e
                );
            }
            return $settings->siteBaseUrl . '/index.php?' . http_build_query(['id' => $pageUid] + $parameters);
        }
        return (string)$this->withBase($uri, $settings);
    }

    public function host(int $pageUid, DocshotsSettings $settings): string
    {
        if ($settings->siteBaseUrl !== '') {
            return $settings->siteBaseUrl;
        }
        $uri = new Uri($this->pageUrl($pageUid, $settings));
        if ($uri->getHost() === '') {
            throw new \RuntimeException('The site base has no host. Set --base-url (DOCSHOTS_BASE_URL).', 1760620302);
        }
        return $uri->getScheme() . '://' . $uri->getHost() . ($uri->getPort() !== null ? ':' . $uri->getPort() : '');
    }

    public function backendOpenUrl(string $host, DocshotsSettings $settings, string $globalKey): string
    {
        return $host . $settings->backendPath . '/docshots/open?key=' . rawurlencode($globalKey);
    }

    public function backendLoginUrl(string $host, DocshotsSettings $settings): string
    {
        return $host . $settings->backendPath . '/';
    }

    private function withBase(UriInterface $uri, DocshotsSettings $settings): UriInterface
    {
        if ($settings->siteBaseUrl === '') {
            return $uri;
        }
        $base = new Uri($settings->siteBaseUrl);
        return $uri->withScheme($base->getScheme())->withHost($base->getHost())->withPort($base->getPort());
    }
}
