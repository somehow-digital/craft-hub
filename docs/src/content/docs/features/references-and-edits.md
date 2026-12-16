---
title: References and edits
description: How Hub tells what is referenced, where it's shown and what is stale.
---

## References

A **reference** is either:

- a relation made by a relation field, like Entries, Assets or Link fields, or
- a reference tag by ID in another field's content, like the links and images of rich text, e.g. `{entry:123@1:url}`.

Being the photo of a user counts as a reference of an asset too, as deleting the asset takes it from them.

Craft keeps no record of reference tags, so Hub indexes them as elements are saved.

| When                                                                | What happens                                                        |
| ------------------------------------------------------------------- | ------------------------------------------------------------------- |
| Hub is installed or updated                                         | The index is built in the queue.                                    |
| Content changes without saving elements, e.g. by _Find and Replace_ | Run `./craft hub/references` (or `./craft hub/references --queue`). |

:::note
Reference tags of drafts and revisions aren't indexed, and neither are tags by anything but an ID, e.g. `{entry:news/hello}`.
:::

## Edits

Craft's update date changes with every save, also those of scripts, imports, propagating entries to other sites or changing their status. So Hub records when entries were **last edited by a person**: saves of signed-in users outside the queue that change an entry's fields or attributes other than its status.

This tells whether entries are stale.

- Entries existing when Hub is installed or updated get the date of their newest revision or change tracked by Craft made by a user, or of their last update if Craft knows neither.
- Entries never edited since fall back to their last update.

## Usage on the site

References tell what _can_ show an element. To tell where it _is_ shown, Hub records the entries and assets each HTML page of the site loads, while `enableUsage` is on.

- Pages are told by their site and path, without the query string, so they're opened by the site's current URL, like on staging, and recorded at most once an hour, or on their next visit once content (entries, assets, categories, globals or tags) is saved.
- A page keeps what it loaded on its last visit, so what it no longer shows drops off.
- Pages not visited for `usageRetentionDays` are forgotten.

The **Usage** tab of entries and assets, and their edit sidebar, list these pages under _Pages_, with the element each page is of, the template that loaded it (e.g. an included partial), the site, on multi-site installs, and when it was last seen. An entry's own URL is marked as its own page, with the templates the entry was passed to instead (e.g. `index → entries/page`), leaving out the layouts they extend.

The entries and assets lists show the number of pages in a _Pages_ column, sortable, and filter by whether and on how many pages they're shown, with the predefined filters _Entries not on any page_ and _Assets not on any page_.

:::note
Previews, action requests (like GraphQL), error pages and other content types (like `sitemap.xml`) aren't recorded. Loaded isn't necessarily printed, pages served from a static cache are only seen as the cache is generated, parts served from `{% cache %}` tags keep the elements seen before, and files requested directly by their URL never reach Craft, so hotlinks aren't seen.
:::
