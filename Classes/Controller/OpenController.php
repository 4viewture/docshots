<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Controller;

use FourViewture\Docshots\Configuration\SettingsResolver;
use FourViewture\Docshots\Materialize\DataHandlerRunner;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\RouteRedirect;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\RedirectResponse;

/**
 * GET /typo3/docshots/open?key=textmedia__default
 *
 * Redirects a logged-in backend user to the edit form of the docshot element.
 * The edit form URL needs a session-bound token, which the runner cannot know upfront.
 */
final class OpenController
{
    public function __construct(
        private readonly UriBuilder $uriBuilder,
        private readonly DataHandlerRunner $records,
        private readonly SettingsResolver $settings,
    ) {}

    public function openAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->settings->isOpenRouteEnabled()) {
            return new HtmlResponse('Not found', 404);
        }
        $key = (string)($request->getQueryParams()['key'] ?? '');
        $backendUser = $GLOBALS['BE_USER'] ?? null;
        if (!$backendUser instanceof BackendUserAuthentication || !is_array($backendUser->user ?? null)) {
            return new RedirectResponse((string)$this->uriBuilder->buildUriWithRedirect(
                'login',
                [],
                RouteRedirect::create('docshots_open', ['key' => $key])
            ));
        }
        if ($key === '' || ($record = $this->records->findByKey('tt_content', $key)) === null) {
            return new HtmlResponse('Unknown docshot key: ' . htmlspecialchars($key), 404);
        }

        $editUrl = $this->uriBuilder->buildUriFromRoute('record_edit', [
            'edit' => ['tt_content' => [$record['uid'] => 'edit']],
            'returnUrl' => (string)$this->uriBuilder->buildUriFromRoute('web_layout', ['id' => $record['pid']]),
        ]);
        return new RedirectResponse((string)$editUrl);
    }
}
