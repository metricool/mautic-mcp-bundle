# kopexa/mautic-mcp-bundle

[![Packagist](https://img.shields.io/packagist/v/kopexa/mautic-mcp-bundle)](https://packagist.org/packages/kopexa/mautic-mcp-bundle) [![ci](https://github.com/kopexa-grc/mautic-mcp-bundle/actions/workflows/ci.yml/badge.svg)](https://github.com/kopexa-grc/mautic-mcp-bundle/actions/workflows/ci.yml)

[Model Context Protocol](https://modelcontextprotocol.io) server for
Mautic 7 at `/mcp` (Streamable HTTP). It is built on the official
[MCP PHP SDK](https://github.com/modelcontextprotocol/php-sdk).

## Installation

Requires **Mautic 7.2+** (Composer-based installation) and **PHP 8.4+**:

```bash
composer require kopexa/mautic-mcp-bundle
php bin/console mautic:plugins:reload
```

Requires `kopexa/mautic-oauth-bundle` (installed automatically by Composer) with a signing key configured, see its README.

Already included in the hardened Mautic image
[`ghcr.io/kopexa-grc/mautic`](https://github.com/kopexa-grc/mautic-stack).


Claude, ChatGPT and other MCP clients can:

- read contacts, segments, emails, campaigns and email statistics
- create **unpublished** emails and campaigns, and change emails with all
  their settings: drafts freely, published or already sent ones (changes
  are live for their next recipients) with the opt-in scope
  `mcp:emails:publish`
- create emails in the brand theme from panels and elements (themes with a
  block library, e.g. Kopexa), editable in Mautic's builder, and send a
  test to oneself
- create and update contacts and companies (matched by their unique
  fields, up to 100 per call), add custom fields, build static and dynamic
  segments (filters on fields, tags and behaviour), e.g. to sync with a CRM.
  Adding contacts to a segment can start running campaigns and segment
  emails for them; results and dry runs report it
- read a contact's activity (opens, clicks, visits, forms, points)
- give emails their topic (Mautic categories): recipients switch topics off
  in their email preferences, Mautic then skips those emails for them;
  emails without a topic come with a warning
- set up lead scoring: point groups, point actions (points for visits,
  downloads, forms, emails) and point triggers (tag, segment, stage,
  campaign or email when a contact reaches a score), all **unpublished**,
  and give contacts points. Mautic fires published triggers when a contact
  crosses their score; dry runs list the ones that would fire
- manage stages (lifecycle phases, created **unpublished**) and move
  contacts between published stages; group emails, campaigns, segments,
  forms, stages, ... into projects (Mautic 7)
- build and edit complete campaign flows (actions, decisions, conditions,
  waits). This also works on **running** campaigns, where changes are live:
  Mautic's scheduler executes them and may send emails. Publishing and
  direct sending are not possible.

Every call runs with the Mautic permissions of the user who approved the
client. OAuth 2.1 comes from
[kopexa/mautic-oauth-bundle](https://github.com/kopexa-grc/mautic-oauth-bundle).

The parameter `kopexa_mcp_tool_groups` in `config/local.php` lists the groups
of tools this Mautic offers, e.g. `['emails', 'segments']`. The groups are
`emails`, `segments`, `contacts` (contacts and companies), `campaigns`,
`points`, `stages` and `projects`. The tools of a group that is not in the
list are off for everybody, whatever their role. An empty list, the default,
offers all groups.

Of the offered groups, a user gets the ones ticked in the Mautic role, under
"MCP Permissions". A role without a tick gets no tools, so tick the groups
after an update from a version without these boxes. An administrator gets all
offered groups. For a user without `contacts`, the project tools leave companies
out, and `send_test_email` fills an email only with sample data.

A user without `contacts` also learns nothing about single contacts from
segments and emails. Segments and pending recipients below 100 contacts show as
"fewer than 100". A segment filter on a field that identifies a person, such as
the email address, the name or the phone, can only check if the field is empty.

Before `publish_email` publishes an email, the client shows the user a form with
the start, the number of people and the segments or campaigns. The user answers
it, not the model. If the email, its start or its campaigns change in the
meantime, the answer does not count and the user gets a new form. Clients that
show no forms (MCP elicitation) publish nothing, and the user publishes the email
in Mautic. Dates are in the time zone of the user.

Mautic fills a new or changed segment with its next segment job. Until then, the
form shows how many contacts match each segment of the email now, and the email
cannot start at once.

With the parameter `kopexa_mcp_publish_notice_minutes`, e.g. `30`, a segment
email starts at least that many minutes after it is published, so there is time
to take it back. The default is `0`, no such limit. A `publishUp` in the past is
always rejected.

With the parameter `kopexa_mcp_live_email_edits` set to `false`, `update_email`
and `update_email_layout` change only drafts. A published email has to be
unpublished first. Publishing it again shows the form with the new version. An
email that was already sent, or that is part of a published campaign, can only be
changed in Mautic. The default is `true`.

With the parameter `kopexa_mcp_live_segment_edits` set to `false`,
`update_segment` does not change a segment that a published email or campaign
uses, also when they use it through the filters of another segment. The client
offers a new segment instead. The default is `true`.

Setup, tools and permission model: [docs/mcp.md](https://github.com/kopexa-grc/mautic-stack/blob/main/docs/mcp.md).


## Development

- `Tests/` has the PHPUnit tests, with their own `composer.json`. CI runs them
  on every pull request.
  - The suite `package` checks the package: PHP syntax, `composer validate` and
    the same version everywhere.
  - The suite `functional` installs a real Mautic 7 and tests the plugin over
    HTTP, on PHP 8.4 and 8.5. It needs `MAUTIC_DIR` (a Composer-based Mautic 7
    with this plugin) and an empty MySQL or MariaDB database (`DB_HOST`,
    `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`).
- [kopexa-grc/mautic-stack](https://github.com/kopexa-grc/mautic-stack)
  only tests the integration in its image: discovery behind the public
  URL, MCP sessions across replicas, the operator switch via environment,
  brand layouts with its themes.
- **Commits** follow [Conventional Commits](https://www.conventionalcommits.org)
  (`feat:`, `fix:`, `docs:`, `chore:` …); they drive versions and the changelog.
- **Releases** are automated with
  [release-please](https://github.com/googleapis/release-please): it keeps a
  release PR open that bumps `VERSION`, the plugin version and `McpServerFactory::VERSION` and
  `CHANGELOG.md`. Merging it tags `v<version>` and creates the GitHub
  release. Packagist and mautic-stack's Renovate pick the tag up.
- **Dependencies** are kept current by Renovate, once a month
  (security fixes immediately). Composer constraint updates
  are committed as `fix(deps):` and so lead to a patch release; CI-only
  updates (`ci:`) do not.

Apache-2.0 · [Kopexa](https://kopexa.com)
