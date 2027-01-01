# Kiltau.History

A backend module for Neos CMS, *Management → History*, that shows who changed what on the live site and when, with the values before and after. Restoring an old value goes into your own workspace, never directly to the live site.

![The history timeline with filters on the left and one publish opened, showing values before and after](Documentation/history.png)

## Features

- Timeline of publishes and direct changes to the live workspace, grouped by day, loading older ones while scrolling
- Each entry names the changed pages and what changed; opened, it shows before/after values, text differences and images
- Filters for date range, person, site, language and page, and shortcuts to recently changed pages
- Technical changes, such as automatically created content, are hidden by default
- Repeated edits within one publish are merged, and edits that cancel each other out are left out
- Restore the old value of a property or reference, or the old type of a content element, into your workspace, to check and publish it as usual
- A button in the toolbar of the page editor opens the history of the current page
- English and German

## Requirements

- Neos 9.2 or later (9.x)

## Installation

Run these in the root of your Neos installation:

```bash
composer require kiltau/history
./flow flow:cache:flush
./flow cr:setup
./flow subscription:replay Kiltau.History:HistoryProjection --force
./flow resource:publish
```

The replay fills the history tables from the existing events and does not change content. Run `cr:setup` and the replay again after every update that changes the projection.

### Several content repositories

The commands above cover the repository `default`. For every other one, run `cr:setup` and the replay with `--content-repository <id>`. The module shows the repository of the site whose domain you are logged in on.

A content repository with its own preset needs the projection added to it:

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

Users see only the sites and values they are allowed to read. Sites that no longer exist, and values of content that no longer exists, are shown to administrators only.

## Restoring

*Restore* puts the value from before a change into your personal workspace, with the same permissions as editing by hand. A disabled button says why on hover.

Nothing is restored if your workspace differs from the live site in this value, or if the content, or a file or page the old value refers to, no longer exists. Moves, deletions, hiding and references with properties of their own cannot be restored.

Restoring a type change brings back the old type and the values lost with it, and removes values that only the new type has. It is also refused if your workspace differs in the type or in one of those values, or if the old type or the existing child elements are not allowed. Child content that the change has hidden stays hidden.

## Limits

- Titles of deleted pages stay visible to everyone who can open the module, including formerly restricted pages once they are permanently removed.
- A page moved to another site keeps its older entries on the old site. Users of the old site only do not see the move.
- Drafts, discarded changes, logins, users, media and settings are not recorded.

## Development

The module is built on `kiltau/module-ui`. The built files in `Resources/Public/` are committed: after changing a source, run `npm install && npm run build` in the package directory.

The tests in `Tests/Unit/` need nothing but PHPUnit. Those in `Tests/Functional/` run with Flow's functional test setup. They need MariaDB or MySQL, so set `driver: 'pdo_mysql'` and the database of your choice under `Neos.Flow.persistence.backendOptions` in `Configuration/Testing/Settings.yaml`. **Use a database of its own: it gets changed.** The tests bring their own content repository and node types.

```bash
FLOW_CONTEXT=Testing bin/phpunit -c Build/BuildEssentials/PhpUnit/FunctionalTests.xml <path to the package>/Tests/Functional
```

## License

[MIT](LICENSE)
