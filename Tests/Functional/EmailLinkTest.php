<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * get_email lists the links of an email, and update_email changes their addresses without the HTML.
 */
final class EmailLinkTest extends FunctionalTestCase
{
    private const OLD_URL    = 'https://example.com/plans?plan=pro&utm_source=mail';
    private const NEW_URL    = 'https://example.org/offer?plan=free&utm_source=mail';
    private const BROKEN_URL = 'app.example.com';
    private const LONGER_URL = 'https://example.com/plans?plan=pro&utm_source=mail&lang=es';
    private const PLAIN_TEXT = <<<'TEXT'
        Plans: %1$s.
        Prices:%1$s...
        In Spanish: https://example.com/plans?plan=pro&utm_source=mail&lang=es
        Compare: https://example.org/?urls=https://example.org,https://example.com/plans?plan=pro&utm_source=mail
        Share: www.example.org/?text=Look,https://example.com/plans?plan=pro&utm_source=mail
        Forward: mailto:?body=Look,https://example.com/plans?plan=pro&utm_source=mail
        App (%2$s), help: https://app.example.com, help@app.example.com, my-app.example.com
        TEXT;
    private const HTML       = <<<'HTML'
        <html><head><link href="https://example.com/plans?plan=pro&utm_source=mail" rel="stylesheet"></head><body>
        <p>https://example.com/plans?plan=pro&utm_source=mail</p>
        <a style="color: red" href="%1$s"><img src="logo.png" alt="Logo"></a>
        <!--[if mso]><v:roundrect arcsize="8" href='%1$s'><![endif]-->
        <a HREF = "%1$s" target="_blank"> See
          <b>all</b> plans </a>
        <a href="%1$s">See all plans</a>
        <a data-href="app.example.com" href="%2$s">Open &amp; start</a>
        <a href="https://example.com/plans?plan=pro&utm_source=mail&lang=es">Planes</a>
        <a href="{unsubscribe_url}">Unsubscribe</a>
        </body></html>
        HTML;

    /** The links have their addresses and the texts a reader sees, also without the HTML. */
    public function testLinksAreListed(): void
    {
        $email = self::mcp(self::WRITE)->data('get_email', ['id' => self::createEmailWithLinks(), 'includeHtml' => false]);

        self::assertNull($email['html']);
        self::assertSame([
            ['url' => self::OLD_URL, 'texts' => ['Logo', 'See all plans']],
            ['url' => self::BROKEN_URL, 'texts' => ['Open & start']],
            ['url' => self::LONGER_URL, 'texts' => ['Planes']],
            ['url' => '{unsubscribe_url}', 'texts' => ['Unsubscribe']],
        ], $email['links']);
    }

    /** Every link with an address changes, in the HTML and the plain text, and nothing else does. */
    public function testLinksChange(): void
    {
        $emailId = self::createEmailWithLinks();
        self::mautic()->execute("UPDATE emails SET template = 'blank' WHERE id = ?", $emailId);

        $changed = self::replaceLinks($emailId, [self::OLD_URL => self::NEW_URL, self::BROKEN_URL => 'https://app.example.com']);

        self::assertSame(['links'], $changed['changed']);
        self::assertSame([[
            'custom_html' => sprintf(self::HTML, self::NEW_URL, 'https://app.example.com'),
            'plain_text'  => sprintf(self::PLAIN_TEXT, self::NEW_URL, 'https://app.example.com'),
            'template'    => 'blank',
        ]], self::mautic()->rows('SELECT custom_html, plain_text, template FROM emails WHERE id = ?', $emailId));
    }

    /** Links without quotes around their address are listed and change too. */
    public function testLinksWithoutQuotesChange(): void
    {
        $emailId = self::createEmailDraft([
            'name' => 'Without quotes',
            'html' => '<a href=https://example.com/?a=b>A</a> <a target=_blank href=https://example.com/?a=b class=x>B</a> <a href="https://example.com/?a=b">C</a>',
        ]);
        $links   = self::mcp(self::WRITE)->data('get_email', ['id' => $emailId])['links'];

        self::replaceLinks($emailId, ['https://example.com/?a=b' => 'https://example.org/']);

        self::assertSame([['url' => 'https://example.com/?a=b', 'texts' => ['A', 'B', 'C']]], $links);
        self::assertSame('<a href="https://example.org/">A</a> <a target=_blank href="https://example.org/" class=x>B</a> <a href="https://example.org/">C</a>', self::email($emailId)['customHtml']);
    }

    /** Two links can swap their addresses in one call. */
    public function testLinksSwap(): void
    {
        $emailId = self::createEmailDraft(['name' => 'Swap', 'html' => '<a href="https://example.com/a">A</a> <a href="https://example.com/b">B</a>']);

        self::replaceLinks($emailId, ['https://example.com/a' => 'https://example.com/b', 'https://example.com/b' => 'https://example.com/a']);

        self::assertSame('<a href="https://example.com/b">A</a> <a href="https://example.com/a">B</a>', self::email($emailId)['customHtml']);
    }

    /** The version for Mautic's builder changes too. Without it, the next save in the builder would bring the old link back. */
    public function testLinksChangeInBuilder(): void
    {
        $emailId = self::createEmailWithLinks();
        $mjml    = '<mj-button background-color="#000" href="%s">Plans</mj-button>';
        self::mautic()->execute('INSERT INTO bundle_grapesjsbuilder (email_id, custom_mjml) VALUES (?, ?)', $emailId, sprintf($mjml, htmlspecialchars(self::OLD_URL)));

        self::replaceLinks($emailId, [self::OLD_URL => self::NEW_URL]);

        self::assertSame(
            sprintf($mjml, htmlspecialchars(self::NEW_URL)),
            self::mautic()->value('SELECT custom_mjml FROM bundle_grapesjsbuilder WHERE email_id = ?', $emailId)
        );
    }

    /** A dry run changes nothing, and a link that keeps its address is no change. */
    public function testDryRunAndSameAddress(): void
    {
        $emailId = self::createEmailWithLinks();

        $dryRun = self::replaceLinks($emailId, [self::OLD_URL => self::NEW_URL], ['dryRun' => true]);

        self::assertSame(['links'], $dryRun['changed']);
        self::assertSame(self::savedHtml(), self::email($emailId)['customHtml']);
        self::assertSame('Nothing to change.', self::replaceLinks($emailId, [self::OLD_URL => self::OLD_URL])['message']);
    }

    /**
     * A call with one wrong address changes no link.
     *
     * @param array<string, mixed> $arguments the arguments of the call
     * @param string               $error     the start of the error
     */
    #[DataProvider('wrongChanges')]
    public function testWrongChangeIsRejected(array $arguments, string $error): void
    {
        $emailId = self::createEmailWithLinks();

        self::assertStringStartsWith($error, self::mcp(self::WRITE)->error('update_email', ['id' => $emailId] + $arguments));
        self::assertSame(self::savedHtml(), self::email($emailId)['customHtml']);
    }

    /**
     * Returns wrong changes of links.
     *
     * @return array<string, array{array<string, mixed>, string}> the arguments of update_email and the start of the error
     */
    public static function wrongChanges(): array
    {
        $validChange  = ['from' => self::OLD_URL, 'to' => self::NEW_URL];
        $unknownError = 'The email has no link with the address "%s". get_email returns its links.';
        $newUrlError  = 'The new address "%s" must be an https or mailto URL, or a Mautic token';

        return [
            'unknown address'       => [['replaceLinks' => [$validChange, ['from' => 'https://example.com/gone', 'to' => self::NEW_URL]]], sprintf($unknownError, 'https://example.com/gone')],
            'start of an address'   => [['replaceLinks' => [['from' => 'https://example.com', 'to' => self::NEW_URL]]], sprintf($unknownError, 'https://example.com')],
            'no scheme'             => [['replaceLinks' => [$validChange, ['from' => self::BROKEN_URL, 'to' => 'www.example.com']]], sprintf($newUrlError, 'www.example.com')],
            'script'                => [['replaceLinks' => [['from' => self::OLD_URL, 'to' => 'javascript:alert(1)']]], sprintf($newUrlError, 'javascript:alert(1)')],
            'text after an address' => [['replaceLinks' => [['from' => self::OLD_URL, 'to' => 'https://example.com" onclick="x']]], sprintf($newUrlError, 'https://example.com" onclick="x')],
            'with the HTML'         => [['replaceLinks' => [$validChange], 'html' => '<p>x</p>'], 'Use html or replaceLinks, not both'],
        ];
    }

    /** The links of a published email change only with the scope to publish. */
    public function testLinksOfPublishedEmailNeedPublishScope(): void
    {
        $emailId   = self::createEmailDraft(['name' => 'Published', 'html' => '<a href="https://example.com/a">A</a>']);
        $arguments = ['id' => $emailId, 'replaceLinks' => [['from' => 'https://example.com/a', 'to' => 'https://example.com/b']]];
        self::publish('emails', $emailId);

        $error      = self::mcp(self::WRITE)->error('update_email', $arguments);
        $liveFields = self::mcp(self::EMAILS_LIVE)->data('update_email', $arguments)['live_effects']['live_fields'];

        self::assertStringStartsWith('The email is published: changing links applies to its recipients at once. That needs the scope mcp:emails:publish', $error);
        self::assertSame(['links'], $liveFields);
    }

    /**
     * Creates a draft with links in its HTML and its plain text.
     *
     * @return int its ID
     */
    private static function createEmailWithLinks(): int
    {
        $emailId = self::createEmailDraft(['name' => 'Links', 'html' => self::savedHtml()]);
        self::mcp(self::WRITE)->data('update_email', ['id' => $emailId, 'plainText' => sprintf(self::PLAIN_TEXT, self::OLD_URL, self::BROKEN_URL)]);

        return $emailId;
    }

    /**
     * Returns the HTML of the draft with links.
     *
     * @return string the HTML
     */
    private static function savedHtml(): string
    {
        return sprintf(self::HTML, self::OLD_URL, self::BROKEN_URL);
    }

    /**
     * Changes links of an email through MCP.
     *
     * @param int                   $emailId  the email
     * @param array<string, string> $newUrls  the new address by the old one
     * @param array<string, mixed>  $settings more arguments of the call
     *
     * @return array<string, mixed> the data the tool returns
     */
    private static function replaceLinks(int $emailId, array $newUrls, array $settings = []): array
    {
        $replacements = array_map(fn (string $from, string $to): array => ['from' => $from, 'to' => $to], array_keys($newUrls), $newUrls);

        return self::mcp(self::WRITE)->data('update_email', ['id' => $emailId, 'replaceLinks' => $replacements] + $settings);
    }
}
