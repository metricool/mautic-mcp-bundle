<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\EmailBundle\Entity\Email;
use Mcp\Exception\ToolCallException;
use MauticPlugin\GrapesJsBuilderBundle\Entity\GrapesJsBuilder;

/**
 * The links of an email: in its HTML, in its plain text and in the version for Mautic's builder (MJML).
 */
class EmailLinks
{
    /** The address of any element with a link, such as <a>, <mj-button> or Outlook's <v:roundrect>, but not of a file to load. */
    private const HREF_PATTERN = '~(?<start><(?!(?:link|base|mj-font)\b)[a-z][^\s>]*\s(?:[^>"\']|"[^"]*"|\'[^\']*\')*?(?<=[\s"\'])href\s*=\s*)(?<value>"[^"]*"|\'[^\']*\'|[^\s"\'>][^\s>]*)~i';

    /** A whole address in plain text, with everything up to the next space, quote or closing bracket. */
    private const TEXT_URL_PATTERN = '(?<![\w.-])(?:[A-Za-z][\w+.-]*+://|mailto:|[\w-]++\.[\w.-]++[/?])[^\s<>)"\'\]]++';

    private const NEW_URL_PATTERN ='#^(https://[^\s"<>]+|mailto:[^\s"<>]+|\{[a-z_]+(=[^}]*)?\})$#i';

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * Returns the links in the HTML of an email, each address once.
     *
     * @param Email $email the email
     *
     * @return list<array{url: string, texts: list<string>}> the addresses with the texts a reader clicks
     */
    public function links(Email $email): array
    {
        $html  = (string) $email->getCustomHtml();
        $links = [];
        preg_match_all(self::HREF_PATTERN, $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $match) {
            $url                   = $this->url($match['value'][0]);
            $links[$url]['url']    = $url;
            $links[$url]['texts'] ??= [];
            $text                  = $this->linkText($html, $match[0][1]);
            if ('' !== $text && !in_array($text, $links[$url]['texts'], true)) {
                $links[$url]['texts'][] = $text;
            }
        }

        return array_values($links);
    }

    /**
     * Checks which links of an email to change.
     *
     * @param Email                                 $email        the email
     * @param list<array{from: string, to: string}> $replacements the addresses to change and the new ones
     *
     * @return array<string, string> the new address by the old one, only where they differ
     *
     * @throws ToolCallException when the email has no link with an address, or a new address is not valid
     */
    public function newUrls(Email $email, array $replacements): array
    {
        $urls    = array_column($this->links($email), 'url');
        $newUrls = [];
        foreach ($replacements as $replacement) {
            $from = trim($replacement['from']);
            $to   = trim($replacement['to']);
            if (!in_array($from, $urls, true)) {
                throw new ToolCallException(sprintf('The email has no link with the address "%s". get_email returns its links.', $from));
            }
            if (1 !== preg_match(self::NEW_URL_PATTERN, $to)) {
                throw new ToolCallException(sprintf('The new address "%s" must be an https or mailto URL, or a Mautic token such as {unsubscribe_url}.', $to));
            }
            if ($from !== $to) {
                $newUrls[$from] = $to;
            }
        }

        return $newUrls;
    }

    /**
     * Changes links of an email in its HTML, its plain text and its version for the builder. The caller saves the email.
     *
     * @param Email                 $email   the email
     * @param array<string, string> $newUrls the new address by the old one
     */
    public function replace(Email $email, array $newUrls): void
    {
        $email->setCustomHtml($this->replaceInHtml((string) $email->getCustomHtml(), $newUrls));
        if (null !== $email->getPlainText()) {
            $email->setPlainText($this->replaceInText($email->getPlainText(), $newUrls));
        }
        $builder = $this->em->getRepository(GrapesJsBuilder::class)->findOneBy(['email' => $email]);
        if (null !== $builder?->getCustomMjml()) {
            $builder->setCustomMjml($this->replaceInHtml($builder->getCustomMjml(), $newUrls));
            $this->em->persist($builder);
        }
    }

    /**
     * Replaces the addresses of links in HTML or MJML, and nothing else.
     *
     * @param string                $html    the HTML or MJML
     * @param array<string, string> $newUrls the new address by the old one
     *
     * @return string the HTML or MJML with the new addresses
     */
    private function replaceInHtml(string $html, array $newUrls): string
    {
        return preg_replace_callback(
            self::HREF_PATTERN,
            function (array $match) use ($newUrls): string {
                $newUrl = $newUrls[$this->url($match['value'])] ?? null;
                $quote  = "'" === $match['value'][0] ? "'" : '"';

                return null === $newUrl ? $match[0] : $match['start'].$quote.htmlspecialchars($newUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').$quote;
            },
            $html
        ) ?? throw new \RuntimeException(preg_last_error_msg());
    }

    /**
     * Replaces addresses in plain text, but not where they are only a part of a longer one.
     *
     * @param string                $text    the text
     * @param array<string, string> $newUrls the new address by the old one
     *
     * @return string the text with the new addresses
     */
    private function replaceInText(string $text, array $newUrls): string
    {
        $urls = implode('|', array_map(fn (string $url): string => preg_quote($url, '~'), array_keys($newUrls)));

        return preg_replace_callback(
            '~(?<![\w.@-])(?:'.$urls.')(?=[.,;:!?]*(?:[\s<>)"\'\]]|$))|'.self::TEXT_URL_PATTERN.'(*SKIP)(*FAIL)~',
            fn (array $match): string => $newUrls[$match[0]],
            $text
        ) ?? throw new \RuntimeException(preg_last_error_msg());
    }

    /**
     * Returns the address in an attribute.
     *
     * @param string $value the value of the attribute, with its quotes if it has them
     *
     * @return string the address
     */
    private function url(string $value): string
    {
        $url = in_array($value[0], ['"', "'"], true) ? substr($value, 1, -1) : $value;

        return trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Returns what a reader sees of a link: its text, or the description of its image.
     *
     * @param string $html   the HTML
     * @param int    $offset where the link starts
     *
     * @return string the text, or an empty one when there is none
     */
    private function linkText(string $html, int $offset): string
    {
        if (1 !== preg_match('~\G<a\s(?:[^>"\']|"[^"]*"|\'[^\']*\')*>(.*?)</a>~is', $html, $link, 0, $offset)) {
            return '';
        }
        preg_match('~<img\s[^>]*?\balt\s*=\s*("[^"]*"|\'[^\']*\')~i', $link[1], $image);
        $text = html_entity_decode(strip_tags($link[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return '' === $text && isset($image[1]) ? $this->url($image[1]) : $text;
    }
}
