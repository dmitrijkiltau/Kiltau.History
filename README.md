# Kiltau.History

A backend module for Neos CMS that shows who changed what on the live site, when it was edited and when it was published, with the values before and after.

It adds *Management → History* to the backend and only reads: it does not change content or write events.

## Features

- List of publishes and direct changes to the live workspace, newest first
- Changes grouped by page, with before/after values, text differences and images
- Filters for site, person, date range, language and page (which gives the history of a page)
- With several sites, the list names the site of each publish
- Technical changes, such as automatically created content, are hidden by default
- Repeated edits within one publish are merged, and edits that cancel each other out are left out
- English and German

## Requirements

- Neos 9.2 or later (9.x)
- `neos/workspace-ui` and `neos/diff` 9.2 or later (installed by Composer)

## Installation

Run these in the root of your Neos installation:

```bash
composer require kiltau/history
./flow flow:cache:flush
./flow cr:setup
./flow subscription:replay Kiltau.History:HistoryProjection --force
./flow resource:publish
```

`cr:setup` creates the history tables. The replay fills them from the events that already exist. It only rebuilds these tables and does not change content.

Run `cr:setup` and the replay again after every update that changes the projection.

### Several content repositories

Each content repository has its own history tables. The commands above only cover the repository `default`, so run these once for every other one, and again after every update that changes the projection:

```bash
./flow cr:setup --content-repository <id>
./flow subscription:replay Kiltau.History:HistoryProjection --content-repository <id> --force
```

The module shows the history of one repository: the one of the site whose domain you are logged in on.

The package registers its projection in the `default` content repository preset. If a content repository uses another preset, add the projection to that preset first:

```yaml
Neos:
  ContentRepositoryRegistry:
    presets:
      yourPreset:
        projections:
          'Kiltau.History:HistoryProjection':
            factoryObjectName: Kiltau\History\Projection\HistoryProjectionFactory
```

## Access

All editors (`Neos.Neos:AbstractEditor`) can open the module. To limit it, change the permission for the privilege target `Kiltau.History:Backend.Module.Management.History`.

Within the module:

- Sites that a user is not allowed to read are left out completely, including who published them and when. A user can see a site if they can read its site node in at least one language.
- A site that no longer exists is shown to administrators only.
- Values of content that a user is not allowed to read are hidden.
- Values of content that no longer exists are shown to administrators only.

## Limits

- Titles of deleted pages stay visible to everyone who can open the module. Once a deleted page is permanently removed, this includes pages that were restricted before.
- A page moved to another site keeps its older entries on the old site. The move itself belongs to the new site, so users of the old site only do not see it.
- Drafts and discarded changes are not recorded, nor are logins, users, media or settings.
- The module uses Fusion components that `neos/workspace-ui` marks as internal, so check it after Neos updates.

## Development

The sources of the styles and scripts are in `Resources/Private/`. The built files in `Resources/Public/` are committed, so that installations need no asset build. After changing a source, build it and commit the result.

The package has no build of its own. It is built with [Carbon.Pipeline](https://github.com/CarbonPackages/Carbon.Pipeline) from a Neos installation, with these entries in `pipeline.yaml`:

```yaml
packages:
  - package: Kiltau.History
    folder:
      input: Styles
    files:
      - Main.css
  - package: Kiltau.History
    folder:
      input: Scripts
    files:
      - Main.js
```

## License

[MIT](LICENSE)
