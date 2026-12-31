<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;

/**
 * A person who signs in to Mautic in a browser and lets an MCP client in (OAuth 2.1 with PKCE).
 */
final class SignIn
{
    private const REDIRECT_URI = 'http://127.0.0.1:33418/callback';

    private readonly HttpBrowser $browser;
    private readonly string $clientId;
    private readonly string $codeVerifier;

    /**
     * Logs the user in and registers an MCP client.
     *
     * @param MauticInstallation $mautic   the Mautic to sign in to
     * @param string             $username the user name
     * @param string             $password the password
     */
    public function __construct(private readonly MauticInstallation $mautic, string $username, string $password)
    {
        $this->browser = new HttpBrowser($mautic->http);
        $this->browser->followRedirects(false);
        $this->browser->setServerParameter('HTTP_ORIGIN', $mautic->baseUrl);

        $loginPage = $this->browser->request('GET', $mautic->baseUrl.'/s/login');
        $this->browser->submit($loginPage->filter('input[name="_username"]')->closest('form')->form([
            '_username' => $username,
            '_password' => $password,
        ]));

        $this->clientId = $mautic->http->request('POST', $mautic->baseUrl.'/oauth2/register', [
            'json' => ['client_name' => 'Functional test', 'redirect_uris' => [self::REDIRECT_URI]],
        ])->toArray()['client_id'];
        $this->codeVerifier = self::base64Url(random_bytes(48));
    }

    /**
     * Opens the page that asks the user what the client may do.
     *
     * @param list<string> $scopes the scopes the client asks for
     *
     * @return Crawler the page
     */
    public function consentPage(array $scopes): Crawler
    {
        return $this->page('/s/oauth2/authorize?'.http_build_query([
            'response_type'         => 'code',
            'client_id'             => $this->clientId,
            'redirect_uri'          => self::REDIRECT_URI,
            'code_challenge'        => self::base64Url(hash('sha256', $this->codeVerifier, true)),
            'code_challenge_method' => 'S256',
            'state'                 => 'functional',
            'scope'                 => implode(' ', $scopes),
            'resource'              => $this->mautic->baseUrl.'/mcp',
        ]));
    }

    /**
     * Opens a page of Mautic.
     *
     * @param string $path its path
     *
     * @return Crawler the page
     */
    public function page(string $path): Crawler
    {
        return $this->browser->request('GET', $this->mautic->baseUrl.$path);
    }

    /**
     * Sends a form of a Mautic page.
     *
     * @param Form $form the form, with its new values
     */
    public function submit(Form $form): void
    {
        $this->browser->submit($form);
    }

    /**
     * Lets the client in with every scope it asks for.
     *
     * @param list<string> $scopes the scopes
     *
     * @return string the access token
     */
    public function accessToken(array $scopes): string
    {
        $form = $this->consentPage($scopes)->selectButton('Allow')->form();
        foreach ($form['scopes'] as $checkbox) {
            $checkbox->tick();
        }
        $this->browser->submit($form);
        parse_str((string) parse_url((string) $this->browser->getInternalResponse()->getHeader('Location'), PHP_URL_QUERY), $answer);

        return $this->mautic->http->request('POST', $this->mautic->baseUrl.'/oauth2/token', [
            'body' => [
                'grant_type'    => 'authorization_code',
                'client_id'     => $this->clientId,
                'code'          => $answer['code'] ?? '',
                'redirect_uri'  => self::REDIRECT_URI,
                'code_verifier' => $this->codeVerifier,
            ],
        ])->toArray()['access_token'];
    }

    /**
     * Encodes bytes for a URL.
     *
     * @param string $bytes the bytes
     *
     * @return string the text, without padding
     */
    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
