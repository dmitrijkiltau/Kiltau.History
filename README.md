# Kiltau.History

A backend module for Neos CMS that shows who changed what on the live site, when it was edited and when it was published, with the values before and after.

It adds *Management → History* to the backend. Showing the history only reads. The one thing that writes is restoring an old value, and that goes into your own workspace, never directly to the live site.

![The history list with one publish opened, showing titles and descriptions before and after](Documentation/history.png)

## Features

- Timeline of publishes and direct changes to the live workspace, newest first and grouped by day
- Each item says in short what was changed on which page; older ones are loaded while scrolling
- Changes grouped by page, with before/after values, text differences and images
- A sidebar with filters for date range, person, site, language and page (which gives the history of a page), and shortcuts to the recently changed pages
- With several sites, the timeline names the site of each publish
- Technical changes, such as automatically created content, are hidden by default
- Repeated edits within one publish are merged, and edits that cancel each other out are left out
- Restore the old value of a property or reference into your workspace, to check and publish it as usual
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

Nothing is restored if

- your workspace differs from the live site in this value, so that an unpublished change is not overwritten
- the content no longer exists, or the old value refers to a file or page that no longer exists

Only changed values can be restored: not moves, deletions, hiding or changes of the node type. References that have properties of their own are left out, because the history does not record these.

## Limits

- Titles of deleted pages stay visible to everyone who can open the module. Once a deleted page is permanently removed, this includes pages that were restricted before.
- A page moved to another site keeps its older entries on the old site. The move itself belongs to the new site, so users of the old site only do not see it.
- Restoring builds the command with the property converter of the content repository, which Neos marks as internal, so check it after Neos updates.
- Drafts and discarded changes are not recorded, nor are logins, users, media or settings.
- The module uses Fusion components that `neos/workspace-ui` marks as internal, so check it after Neos updates.

## Development

The Fusion code is in `NodeTypes/`: one file per prototype in `Component/<Name>/`, and the views of the controller in `Actions/`. `Resources/Private/Fusion/Root.fusion` only includes them.

The sources of the styles and scripts are in `Resources/Private/`. The built files in `Resources/Public/` are committed, so that installations need no asset build. After changing a source, build it and commit the result.

The package builds them itself with [esbuild](https://esbuild.github.io/) and needs nothing from the Neos installation around it. With Node.js installed, run in the package directory:

```bash
npm install
npm run build
```

## License

[MIT](LICENSE)
