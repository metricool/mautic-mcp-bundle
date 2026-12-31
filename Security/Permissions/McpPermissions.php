<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Security\Permissions;

use Mautic\CoreBundle\Security\Permissions\AbstractPermissions;
use MauticPlugin\KopexaMcpBundle\Service\ToolGroups;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * A box in Mautic's roles for each group of tools this Mautic offers.
 */
final class McpPermissions extends AbstractPermissions
{
    /** The bit of each group in a saved role. A bit never moves to another group. */
    private const BITS = [
        'emails'    => 1,
        'segments'  => 2,
        'contacts'  => 4,
        'campaigns' => 8,
        'points'    => 16,
        'stages'    => 32,
        'projects'  => 64,
    ];

    /**
     * Takes the groups of tools.
     *
     * @param ToolGroups $toolGroups the groups this Mautic offers
     */
    public function __construct(private readonly ToolGroups $toolGroups)
    {
        parent::__construct([]);
    }

    /**
     * Returns the first part of the permission names.
     *
     * @return string the name
     */
    public function getName(): string
    {
        return 'kopexa_mcp';
    }

    /** Defines one permission per group, such as "kopexa_mcp:tools:emails". */
    public function definePermissions(): void
    {
        $this->addCustomPermission('tools', array_diff_key(self::BITS, array_flip($this->toolGroups->disabledGroups())));
    }

    /**
     * Adds the boxes to the page of a role.
     *
     * @param FormBuilderInterface        $builder the form of the role
     * @param array<string, mixed>        $options its options
     * @param array<string, list<string>> $data    the ticked boxes
     */
    public function buildForm(FormBuilderInterface &$builder, array $options, array $data): void
    {
        $choices = [];
        foreach (array_keys($this->permissions['tools']) as $group) {
            $choices['mautic.kopexa_mcp.permissions.'.$group] = $group;
        }

        $this->addCustomFormFields($this->getName(), 'tools', $builder, 'mautic.kopexa_mcp.permissions.tools', $choices, $data);
    }
}
