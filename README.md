# Kiltau.History

A backend module for Neos CMS that shows who changed what on the live site, when it was edited and when it was published, with the values before and after.

It adds *Management → History* to the backend. Showing the history only reads. The one thing that writes is restoring an old value, and that goes into your own workspace, never directly to the live site.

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

## Restoring

*Restore* puts the value from before a change into your personal workspace. It needs the same permissions as editing the content by hand. If your workspace has no changes and is behind the live site, it is updated first.

The button is disabled if the content already has the old value or type, or if the old file has been deleted. Hovering it says which. This is checked when the entry is opened.

Nothing is restored if

- your workspace differs from the live site in this value, so that an unpublished change is not overwritten
- the content no longer exists, or the old value refers to a file or page that no longer exists

### Node types

*Restore* on a type change gives the content element its old type again, and writes back the values that were lost because the new type does not have them. Values that only the new type has are removed, as with any change of the type.

It is also refused if

- your workspace differs from the live site in the type, or in a value that only the new type has
- the old type is not allowed in this place any more
- the content has child elements that the old type does not allow

Child content that a type change has hidden stays hidden. If a file that was lost with the type has since been deleted, the type and the other values are restored without it.

Moves, deletions and hiding cannot be restored. References that have properties of their own are left out, because the history does not record these.

## Limits

- Titles of deleted pages stay visible to everyone who can open the module. Once a deleted page is permanently removed, this includes pages that were restricted before.
- A page moved to another site keeps its older entries on the old site. The move itself belongs to the new site, so users of the old site only do not see it.
- Restoring builds the command with the property converter of the content repository, which Neos marks as internal, so check it after Neos updates.
- Drafts and discarded changes are not recorded, nor are logins, users, media or settings.
- The module uses Fusion components that `neos/workspace-ui` marks as internal, so check it after Neos updates.

## Development

Fusion is in `NodeTypes/`: one prototype per file in `Component/<Name>/`, controller views in `Actions/`.

The sources of the styles and scripts are in `Resources/Private/`. The built files in `Resources/Public/` are committed, so that installations need no asset build. After changing a source, build it and commit the result.

The package builds them itself with [esbuild](https://esbuild.github.io/) and needs nothing from the Neos installation around it. With Node.js installed, run in the package directory:

```bash
npm install
npm run build
```

## License

[MIT](LICENSE)
