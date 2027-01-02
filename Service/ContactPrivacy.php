<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\LeadBundle\Entity\LeadField;
use Mcp\Exception\ToolCallException;
use Mcp\Server\RequestContext;

/**
 * Keeps contact data out of the answers for users without the tools for contacts. The size of a segment for one address
 * would tell if that person is in Mautic, so these users get no such filters, and no exact number of contacts below
 * MIN_EXACT_COUNT.
 */
final class ContactPrivacy
{
    /** Smaller numbers of contacts are not shown. */
    public const MIN_EXACT_COUNT = 100;

    /** Operators that tell nothing about one person. */
    private const SAFE_OPERATORS = ['empty', '!empty'];

    /** Text fields that identify a person. Email, phone and link fields, unique fields and social profiles do so too. */
    private const PERSONAL_TEXT_FIELDS = ['firstname', 'lastname', 'address1', 'address2', 'company', 'companyname', 'companyaddress1', 'companyaddress2'];

    /** @var list<string>|null the personal fields as "object.alias", once they are read */
    private ?array $personalFields = null;

    public function __construct(
        private readonly McpUserContext $auth,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * Returns a number of contacts as the user may see it.
     *
     * @param RequestContext $context the request
     * @param int|null       $count   the number, or null when it is unknown
     *
     * @return int|string|null the number, or a text in its place when it is too small to show
     */
    public function visibleCount(RequestContext $context, ?int $count): int|string|null
    {
        if (null === $count || $count >= self::MIN_EXACT_COUNT || $this->auth->canUseToolGroup($context, 'contacts')) {
            return $count;
        }

        return sprintf('fewer than %d', self::MIN_EXACT_COUNT);
    }

    /**
     * Returns the operators the user may use in a segment filter.
     *
     * @param RequestContext $context   the request
     * @param string         $object    where the field lives, as in Mautic's filters ("lead", "company", "behaviors")
     * @param string         $field     its alias
     * @param list<string>   $operators the operators Mautic has for it
     *
     * @return list<string> the operators
     */
    public function allowedOperators(RequestContext $context, string $object, string $field, array $operators): array
    {
        return $this->isHidden($context, $object, $field) ? array_values(array_intersect($operators, self::SAFE_OPERATORS)) : $operators;
    }

    /**
     * Rejects a segment filter that could tell if a person is in Mautic.
     *
     * @param RequestContext $context  the request
     * @param string         $object   where the field lives, as in Mautic's filters
     * @param string         $field    its alias
     * @param string         $operator the operator of the filter
     *
     * @throws ToolCallException when the user may not use the filter
     */
    public function requireAllowedFilter(RequestContext $context, string $object, string $field, string $operator): void
    {
        if (!in_array($operator, self::SAFE_OPERATORS, true) && $this->isHidden($context, $object, $field)) {
            throw new ToolCallException(sprintf('The field "%s" identifies a person, so a filter on it can only use "empty" or "!empty" here. The user can create this segment in Mautic.', $field));
        }
    }

    /**
     * Returns true when the user may not see the values of a field, because they identify a person.
     *
     * @param RequestContext $context the request
     * @param string         $object  where the field lives, as in Mautic's filters
     * @param string         $field   its alias
     */
    public function isHidden(RequestContext $context, string $object, string $field): bool
    {
        return !$this->auth->canUseToolGroup($context, 'contacts')
            && in_array(('company_all' === $object ? 'company' : $object).'.'.$field, $this->personalFields(), true);
    }

    /**
     * Reads the fields that identify a person.
     *
     * @return list<string> the fields as "object.alias"
     */
    private function personalFields(): array
    {
        return $this->personalFields ??= array_map(
            fn (array $field): string => $field['object'].'.'.$field['alias'],
            $this->em->createQuery(sprintf(
                "SELECT field.object, field.alias FROM %s field
                 WHERE field.isUniqueIdentifer = true OR field.group = 'social' OR field.type IN ('email', 'tel', 'url') OR field.alias IN (:textFields)",
                LeadField::class
            ))->setParameter('textFields', self::PERSONAL_TEXT_FIELDS)->getArrayResult()
        );
    }
}
