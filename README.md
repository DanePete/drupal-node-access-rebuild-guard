# Node Access Rebuild Guard

Keeps listings from being cached empty while content access permissions are
rebuilt, and clears the stale caches when the rebuild ends.

## Contents

- [Introduction](#introduction)
- [Requirements](#requirements)
- [Compatibility](#compatibility)
- [Installation](#installation)
- [Configuration](#configuration)
- [Usage](#usage)
- [Architecture](#architecture)
- [API](#api)
- [Troubleshooting](#troubleshooting)
- [FAQ](#faq)
- [Maintainers](#maintainers)

## Introduction

On a site with a module that controls content access through node grants
(Domain Access, Content Access, Permissions by Term or any other
`hook_node_grants()` implementation), rebuilding the content access
permissions first deletes every grant and then writes them back, node by node.
Anything rendered in between is filtered against a half-empty grants table:
listings come out empty or incomplete and node pages are denied. Drupal then
caches that output, and nothing invalidates it when the rebuild has finished,
because grants are a cache context, not a cache tag. Visitors keep seeing the
empty listings until someone clears every cache. It looks like lost content.

The same mechanism works in reverse: pages cached before a rebuild keep showing
content the new grants hide.

A rebuild runs whenever an administrator presses **Rebuild permissions**, when
a grant module asks for one on install, from deploy scripts that call core's
`Drupal\node\NodeAccessRebuild` service, and after an update hook. Drupal 7
cleared the page and block caches at the end of every rebuild; Drupal 8 dropped
that call when cache tags arrived and nothing replaced it.

This module watches every rebuild, by every path:

- **While a rebuild runs**, output that depends on content access is kept out
  of the internal page cache, the dynamic page cache, the render cache (the
  output of Views included), the Views results cache and proxies or CDNs
  (through `Cache-Control: no-cache`). Pages cached before the rebuild are
  still served, so visitors see the old, complete content rather than a cold,
  half-empty site. A busy site can choose to reuse output for up to a few
  minutes instead.
- **When it ends**, successfully or not, the caches that could hold the old or
  the partial state are invalidated, the listings once more a little later for
  requests that were already running, and search indexes that store content
  access are queued for reindexing.
- **If it dies halfway**, the site is never left uncacheable: a rebuild that
  reports no progress for longer than the stale limit stops being protected and
  is closed as abandoned, and core's *needs rebuild* flag is set again, even
  if a second rebuild call cleared it early.
- **When a grant module is uninstalled**, core 11.4 misses that access changed
  and neither rebuilds nor asks for a rebuild. The module does what core
  means to: with other grant modules left it flags the rebuild, so content only
  the removed module granted does not stay hidden unnoticed; with none left it
  rebuilds at once, which takes milliseconds.
- **The status report and Drush** show whether a rebuild is running, how the
  last one ended, how many responses it kept out of the caches, whether the
  content access records are missing altogether, and whether core still works
  the way the module expects.

Project page: https://www.drupal.org/project/node_access_rebuild_guard

## Requirements

- Drupal 11.4 or later, or Drupal 12. The module decorates
  `Drupal\node\NodeAccessRebuild`, the service core introduced in 11.4.0
  ([change record](https://www.drupal.org/node/3534610)); earlier versions
  rebuild in a procedural function that gives no signal when it ends.
- PHP 8.3 or later.
- Drush 13.7 or later, or Drush 14, for the Drush commands (optional). The
  module conflicts with Drush 12 to 13.6: those load every
  `src/Drush/Commands/*Command.php` file at bootstrap, and these commands use
  a trait Drush added in 13.7, so every Drush command would end in a fatal
  error. Composer says so instead.

It is useful only on sites with at least one module implementing
`hook_node_grants()`. Without one, core ignores the grants table and nothing
can go wrong; the module then only records rebuilds, and invalidates nothing.

## Compatibility

The module watches core's rebuild service and core's node access query tag, so
it works with whatever sits around them. See the project's compatibility
matrix for what was tested and what is only expected to work.

- **Node access modules.** Any module that implements `hook_node_grants()`:
  Domain Access, Content Access, Permissions by Term, core's own test grant
  module, custom modules, and several at once. Group, since it stopped using
  node grants, filters content through its own query access; a grants rebuild
  does not affect what it shows, and the guard stays idle unless another grant
  module is installed.
- **Caches.** Internal page cache on or off, dynamic page cache, render
  cache, Views results cache.
- **Search API.** The *Content access* processor copies each node's grants
  into the index, so after a rebuild the index holds the grants of whenever
  each node was last indexed: possibly the half-written ones, possibly access
  the rebuild revoked. When a rebuild ends, the node and comment items of every
  enabled index with that processor are marked for reindexing (on by default;
  the checkbox appears on the settings page where Search API is installed).
  Cron then reindexes them in its usual batches.
- **Varnish and CDNs.** While a rebuild runs, responses that depend on content
  access are sent with `Cache-Control: no-cache`, so a proxy does not store
  them. When it ends, the tags are invalidated through Drupal's cache tags
  invalidator, which the Purge module's *Core tags* queuer passes on to
  Varnish, Cloudflare, Fastly or Acquia purgers. That queuer skips the tags
  on its exclusion list, which by default includes `4xx-response`, so a 403
  page a CDN cached before the rebuild lasts until its own TTL. Sites that
  also exclude `rendered`, `http_response` or `_list` (a substring match) to
  keep purge volume down should purge from a `RebuildFinishedEvent`
  subscriber instead. Without Purge, a CDN in front
  relies on its TTL, as it does for every other content change. A CDN rule
  that caches pages for a fixed time whatever the origin's `Cache-Control`
  says is not protected during a rebuild.
- **Databases.** MySQL, MariaDB, PostgreSQL and SQLite, through the database
  API only.
- **Languages.** Multilingual sites (core filters grants by language; nothing
  here depends on it), right-to-left layouts, any locale, date format and time
  zone. All interface text is translatable.
- **Themes.** The admin pages use core's form, table and message elements and
  follow any admin theme (tested with Default Admin, left to right and right to
  left, on Drupal 11 and 12). The module renders nothing on the front end.
- **Hosting.** No files, paths, environment variables or host services are
  used: one database table and four State values. Read-only file systems,
  multisite and containers need nothing special.
- **Scale.** No configuration is needed. Tested with 10,000 nodes and
  1,000,000 grant rows; Drush offers a batch mode for very large sites, and
  *Performance* under *Architecture* gives how long a rebuild of 10,000 nodes
  takes, which is how long the site renders protected output each time.

## Installation

Install as you would normally install a contributed Drupal module:

```bash
composer require drupal/node_access_rebuild_guard
drush pm:install node_access_rebuild_guard
```

See [Installing Drupal modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules)
for further information.

## Configuration

Configuration → System → **Node access rebuild guard**
(`/admin/config/system/node-access-rebuild-guard`), with the *Administer Node
Access Rebuild Guard* permission:

- **Caches to invalidate when a rebuild ends.**
  - *Content listings only*: the node list tags (`node_list` and
    `node_list:BUNDLE`), cached 403 and 404 pages (`4xx-response`) and the
    config tag of every view filtered by content access.
  - *Listings and all rendered HTML*: also `rendered`, which every render cache
    entry and every HTML page carries.
  - *Listings and every cached response* (default): also `http_response`, which
    every cached response carries, JSON:API and REST included. A rebuild can
    change what anyone may see anywhere, so this is the safe choice; the price
    is a cold cache after a rare, deliberate operation (twice, a couple of
    minutes apart, after a rebuild shorter than the *Longest request time*).

  With *Content listings only*, a node page or menu cached before the rebuild
  stays cached, so content the rebuild hides stays visible there.
- **Additional cache tags**, one per line, for custom listings that carry their
  own tags.
- **Reindex content in search indexes that check content access** (on; shown
  only where Search API is installed). See *Compatibility*.
- **Reuse output for** (default 0 seconds): 0 renders every response that
  depends on content access afresh until the rebuild ends. Above 0, up to 300,
  such output may be reused for that long and pages are cached as usual, so
  visitors can see incomplete listings until the rebuild ends and everything
  is invalidated. For a busy site and a long rebuild. Only allowed with
  *Listings and every cached response*, the scope whose invalidation reaches
  the pages stored in the meantime.
- **Also invalidate the caches when a rebuild starts** (off): pages cached
  before a rebuild keep showing what it revokes until it ends. For a rebuild
  that withdraws access, this stops serving them at once, at the cost of a cold
  cache for the length of the rebuild.
- **Stale limit** (default 600 seconds): a rebuild that reports no progress for
  this long counts as abandoned. A batch rebuild reports progress with every
  batch request, an immediate rebuild every few seconds.
- **Longest request time** (default 120 seconds): see *Architecture* for why a
  short rebuild gets a second invalidation of the same tags. Set it to PHP's
  `max_execution_time`; 0 turns the second pass off.
- **Rebuild lost content access records on cron** (off by default): when cron
  runs from the command line, rebuild the permissions if the records are
  missing altogether, or a watched rebuild did not complete (it failed, was
  abandoned or was released by an administrator). At most three attempts, an
  hour apart.

Permissions:

- *Administer Node Access Rebuild Guard* (restricted): the settings and the
  release form.
- *View site reports* (core): the **Content access rebuilds** report.

## Usage

Nothing to do: install it and every rebuild is guarded.

- **Reports → Content access rebuilds** (`/admin/reports/node-access-rebuilds`)
  lists the last 50 rebuilds: when they started, how long they took, where
  they were started from, how they ended, how many responses they kept out of
  the caches and what was invalidated.
- **Reports → Status report** has a *Node access rebuild guard* entry, and a
  *Content access records* error when the grants table is empty although grant
  modules are installed and published content exists (a rebuild that died
  right after deleting the grants, or a database import without the table).
  While a rebuild is running and reporting progress, an empty table is its
  own doing and shows as *Rebuilding* instead, for information only.
- A rebuild that has died, for example because its process was killed, can be
  released at once from the report or with Drush, instead of waiting out the
  stale limit.

### Drush

```bash
drush node-access-rebuild-guard:status         # alias narg-status
drush narg-status --format=json
drush narg-status --fail-on-problems           # exit 1 on a problem
drush node-access-rebuild-guard:rebuild        # alias narg-rebuild
drush narg-rebuild --if-needed                 # only when needed
drush narg-rebuild --batch                     # flat memory use
drush node-access-rebuild-guard:release --yes  # alias narg-release
```

`--fail-on-problems` reports a problem when a rebuild stopped responding, when
core still flags the permissions as needing a rebuild, or when the records are
missing and no rebuild is running (during a healthy rebuild the status says
`records: rebuilding`, which is no problem). `--if-needed` rebuilds only when
core flags a rebuild or the records are missing; `--batch` runs core's batch in
Drush's batch processes. After cloning a database to another environment:

```bash
drush narg-status --fail-on-problems || drush narg-rebuild --if-needed
```

Any rebuild is guarded, also `drush php:eval` calls to core's service
(`\Drupal::service(\Drupal\node\NodeAccessRebuild::class)->rebuild();`); the
commands add `--if-needed`, `--batch` and a summary. `node_access_rebuild()` is
deprecated in Drupal 11.4.

## Architecture

### What core does (11.4)

`NodeAccessRebuild::rebuild()` sets the *needs rebuild* flag, calls
`NodeAccessControlHandler::deleteGrants()`, which truncates `{node_access}`
through `NodeGrantDatabaseStorage::delete()`, and then either writes the
grants of every node in the same request (immediate mode, newest node first)
or queues a batch whose operation writes 20 nodes per call, oldest first, over
as many requests as it takes. The flag is cleared at the end of an immediate
rebuild or in the batch's finished callback on success; on failure it stays
set.

While the table is incomplete, `hook_query_node_access_alter()` adds an
`EXISTS` subquery on `{node_access}` to every query tagged `node_access`
(Views, access-checked entity queries, search, taxonomy listings) and
`NodeGrantDatabaseStorage::access()` denies single nodes. The results carry
only the `user.node_grants:view` cache context, whose value for a given user
is the same before, during and after the rebuild, and the `node_list` tag,
which a rebuild never invalidates because it saves no node. So:

- the internal page cache stores the empty page permanently (it ignores
  max-age) and a denied node page for an hour (`cache_ttl_4xx`);
- the dynamic page cache and the render cache store the same for signed-in
  users;
- the Views results cache stores the empty result under the view's tags;
- proxies and CDNs get `Cache-Control: public`.

### Where the module hooks in

| Point | Mechanism | Why there |
|---|---|---|
| Start and end of every rebuild | Decorates `Drupal\node\NodeAccessRebuild` | The only seam that sees both paths end. Core's batch callbacks are `Drupal\node\NodeAccessRebuild:batchOperation` and `:batchFinished`; the callable resolver fetches them from the container, so they reach the decorator too, and keep working if this module is uninstalled mid-batch. |
| Immediate rebuild failing | `catch` plus a shutdown function | `catch` and `finally` do not run on a fatal error, a time limit or `exit()`; shutdown functions do. |
| Progress (heartbeat) | Each batch operation, and `hook_node_access_records_alter()` during an immediate rebuild, throttled to one write every 5 s | Grants are acquired once per node, so that hook is the natural pulse. |
| Listings | `hook_query_node_access_alter()` | Every listing filtered by node access passes through it. |
| Single nodes | `hook_node_access()` | Node pages, references and menu links. Core's result combining drops a max-age 0 that is not the deciding result, so the module does not rely on the result alone. |
| Views results cache | `hook_views_pre_execute()` / `hook_views_post_execute()` | That cache ignores bubbled max-age; the view runs with the *none* cache plugin for one execution and gets its own back. |
| Views render cache | `hook_views_pre_execute()` | Views caches its output under the view element's own `#cache`, which the output shares by reference; the max-age a query bubbles lands in the parent's render context instead, so the element's max-age is set too. |
| Bookkeeping | `kernel.terminate`, cron | Writes happen after the response is sent; page cache hits skip it. |
| Grant module uninstall | `hook_module_preuninstall()` and `hook_modules_uninstalled()` | Whether a module grants node access can only be asked before it leaves. Once it has gone, the rebuild is flagged (other grant modules left) or run (none left), and the tags are invalidated: core empties its cache bins after an uninstall but sends no tag invalidation, which a CDN purged by tag needs. |
| Search indexes | `RebuildFinishedEvent` subscriber | Only Search API's tracker knows which items to reindex. |
| Core changing under it | Status report | If core's rebuild service loses a method the module overrides, node stops altering `node_access` queries, or a batch rebuild is queued in a way the module does not recognize, the status report says so. Such a batch is protected until the stale limit, never merely reported as failed. |

Each protection point does three things while a window is open: it triggers
the page cache kill switch (`page_cache_kill_switch`, which is also a dynamic
page cache response policy, and makes `FinishResponseSubscriber` send
`Cache-Control: no-cache`), it bubbles max-age 0 into the current render
context, and it notes the request so the window can count it. It does nothing
for accounts with *bypass node access* and on sites without grant modules,
mirroring the early returns of core's own alter. With *Reuse output for* set,
it bubbles that many seconds instead and leaves the kill switch alone.

The decorator's overrides end in a variadic parameter that they pass on, so
core can add optional parameters to these methods without the class failing
to load; an exact copy of today's signatures would be a fatal error on every
page that builds the service.

### Windows

A *window* runs from just before the grants are deleted until the last
overlapping rebuild has ended. Overlapping rebuilds (a batch running while a
module install triggers an immediate rebuild) join the open window as
participants; it closes when the last one finishes, and records the worst
outcome. Windows are rows in `{node_access_rebuild_guard_window}`, because the
per-request counter needs an atomic `UPDATE … SET n = n + 1`. State mirrors the
open window's ID, because State is read from memory and so costs the hot path
nothing.

A batch carries its window IDs in the batch set's `results`, which the Batch
API stores with the batch and passes to the finished callback, however many
requests or processes the batch takes.

Outcomes: *completed*, *failed* (exception, failed batch, process died),
*abandoned* (no progress for longer than the stale limit) and *released* (by an
administrator). A rebuild that finishes after its window closed (a batch that
resumed after being declared abandoned) invalidates the caches again.

### Why not invalidate at the start, or keep everything uncacheable?

By default the window does not invalidate when it opens: that would only make
every page render from the grants about to be deleted. Pages cached before the
rebuild show the old, complete state, which is better than a cold, half-empty
site, so they stay. Everything rendered during the window is uncacheable
instead, and everything is invalidated when it ends. The price is that those
pages also keep showing what the rebuild revokes until it ends; for a rebuild
done to withdraw access, *Also invalidate the caches when a rebuild starts*
removes them at once.

Keeping the site uncacheable while core's *needs rebuild* flag is set would be
simpler, but that flag stays set forever after a failed rebuild. The window is
bounded by the stale limit instead.

### The second invalidation

A request that read "no window" just before the grants were deleted, ran its
listing query against the half-empty table, and stored the result after the
window's invalidation would leave a stale entry behind. Such a request began
before the window opened, so it has ended by *window start + longest request
time*. When a rebuild is shorter than that (a small site rebuilds in a second),
the same tags are invalidated again at that moment, by the first request or
cron run after it. The broad tags are included: such a request can also have
checked access to single nodes, and a menu link or a referenced teaser it left
out is cached under its menu's or its page's tags, not under a listing tag.
Rebuilds longer than the longest request time get no second pass, so a large
site still sees one cold cache, unless *Reuse output for* is above 0: then the
page cache, which ignores max-age, may store a page rendered just before the
last grants were written by a request that ends after the close, so the second
pass runs at *window end + longest request time* whatever the window's
length. A new window cancels the pending pass, since its own close invalidates
again; a rebuild with no grant module left, such as the one after uninstalling
the last, invalidates nothing and leaves it pending.

### Performance

Measured by `PerformanceBudgetTest` (run it by setting
`NODE_ACCESS_REBUILD_GUARD_BENCHMARK` to a results file) with MariaDB 11.8 and
PHP 8.4, on a development machine shared with other test runs:

| What | Budget | Measured |
|---|---|---|
| Protection check per node access query, no rebuild running | under 2 µs, no query | 0.17 µs, no query |
| The same during a rebuild | under 5 µs | 1.46 µs |
| Database work per request during a rebuild | | 1 read, 1 counter update after the response |
| Added to an immediate rebuild of 10,000 nodes | under 5% | 1.5% (best of five: 118.2 s core, 120.0 s guarded) |
| Closing a window: 52 content types, 200 views, 160 tags | under 250 ms | 103 ms |
| Records check on the status report, 1,000,000 grant rows | under 10 ms | 0.76 ms (core's own count: 68.7 ms) |

The query budgets, which do not depend on the machine, are checked on every
test run.

### Core issues found on the way

- **Uninstalling a grant module.** `NodeModuleHooks::modulesUninstalled()`
  asks `hasImplementations('node_grants', $module)` after the module has left
  the hook list, so core 11.4 neither flags a rebuild nor rebuilds. With other
  grant modules left, content only the removed module granted is hidden from
  everyone, unnoticed, until someone rebuilds. The module asks in
  `hook_module_preuninstall()` and then does what core meant to do.
- **A second batch rebuild in one process.** Core registers its batch set once
  per process (`BatchBuilder::registerSetId('rebuild')`). Called again after
  that batch has run, `rebuild(TRUE)` deletes every grant, queues nothing and
  clears the *needs rebuild* flag; the module rebuilds immediately, inside the
  same window. Called twice before the batch runs, it clears the flag while the
  batch is still pending, so a failing batch would look like a success; the
  module sets the flag again.
- **A node deleted during a batch rebuild.** `batchOperation()` counts the
  nodes when the batch starts and reports the batch finished only once it has
  processed that many. With one deleted meanwhile, every later call finds no
  node left and reports the same fraction again: the batch never ends, and
  each call would keep the window alive. The module ends the batch when an
  operation finds no node after the last one processed.
- **The root cause.** `NodeAccessRebuild::rebuild()` and `::batchFinished()`
  invalidate no cache tag, so output rendered during a rebuild survives it.
  That is the problem this module exists for, met through every trigger
  (a module install, for example, rebuilds the router and so invalidates
  `http_response`, but the render and Views cache entries of a listing carry no
  such tag). Drupal 7 called `cache_clear_all()` in both places.

### Related work

- No core issue addresses empty listings cached during a rebuild, as far as
  could be found (November 2026). Drupal 7 called `cache_clear_all()` at the
  end of `node_access_rebuild()` and in `_node_access_rebuild_batch_finished()`,
  failure included.
- [nodeaccess #3354058](https://www.drupal.org/project/nodeaccess/issues/3354058)
  proposes invalidating `node_list`, `node_list:BUNDLE` and `4xx-response` when
  that module changes grants: the same gap, for one module.
- [Node Access Rebuild Progressive](https://www.drupal.org/project/node_access_rebuild_progressive)
  replaces core's rebuild form with a Drush and cron rebuild that rewrites
  grants node by node instead of truncating the table, invalidating node and
  list tags per chunk. It and this module combine well: its own rebuilds never
  empty the table, and this module still covers every other path (code and
  update hooks calling core's rebuild, grant modules rebuilding on install,
  uninstalls).

## API

### Events

Subscribe by class name.

- `Drupal\node_access_rebuild_guard\Event\RebuildStartedEvent`: a window
  opened, before any grant is deleted. `$event->window`.
- `Drupal\node_access_rebuild_guard\Event\RebuildFinishedEvent`: a window
  closed, for any outcome, just before the caches are invalidated.
  `$event->window`, `$event->outcome`, `$event->late`, `getCacheTags()`,
  `addCacheTags()`. Use it to invalidate your own tags, purge an external
  cache or queue reindexing in a search backend other than Search API, which
  is handled. An exception thrown by a subscriber is logged and cannot stop
  the invalidation.

See `node_access_rebuild_guard.api.php` for examples.

### Services

- `Drupal\node_access_rebuild_guard\RebuildGuard`: `begin()`, `finish()`,
  `heartbeat()`, `activeWindow()`, `openWindow()`, `lastClosedWindow()`,
  `history()`, `release()`. Code that deletes and rewrites grants itself,
  instead of through core's service, can wrap its work in `begin()` and
  `finish()` to get the same protection.
- `Drupal\node_access_rebuild_guard\ResponseProtector`: `applies($account)`,
  `protectFor($account)`, for custom code that reads the grants table directly.
- `Drupal\node_access_rebuild_guard\GrantsHealth`: `recordsMissing()`.

## Troubleshooting

- **Listings are still empty after a rebuild.** Look at *Reports → Content
  access rebuilds*. If the last rebuild failed or was abandoned, the grants
  really are incomplete: rebuild again. If it completed, the listing may be
  cached under a tag the chosen scope does not cover; add the tag under
  *Additional cache tags* or choose a wider scope. An external CDN that ignores
  cache tag purges needs its own purge from a `RebuildFinishedEvent` subscriber.
- **The site is slow during a rebuild.** Expected: output that depends on
  content access is rendered for every request while the grants are
  incomplete, and one block that lists content makes every page it is on
  depend on it. *Performance* under *Architecture* gives how long a rebuild of
  10,000 nodes takes.
  Rebuild outside peak hours, from Drush rather than the form, or set *Reuse
  output for* to 30 to 60 seconds.
- **"Rebuild stopped responding".** The rebuild's process died or its browser
  tab was closed. Caching has already resumed; the window is closed on the next
  request or cron run. Rebuild the permissions to restore the records.
- **"Content access records: Missing".** The table is empty while grant
  modules are installed and no rebuild is running: rebuild the permissions, or
  turn on the automatic repair. *Rebuilding* means a running rebuild has not
  written the records back yet; nothing needs doing.

## FAQ

**Does it change who can see what?**
No. It never touches grants. During a rebuild visitors see exactly what core
gives them at that moment; the module only stops that moment from being cached.

**Does it slow down normal requests?**
No. Outside a rebuild the hooks read one State value from memory and issue no
database query; a test fails if that changes. Page cache hits run none of it.

**What does it cost during a rebuild?**
Pages that depend on content access are rendered for every request instead of
served from cache; that is the point, and *Reuse output for* softens it. On
top of that, each such request reads the window's row once and, after the
response is sent, increments one counter. See *Performance* under
*Architecture* for measured figures.

**Does it work with Varnish, Cloudflare or another CDN?**
Responses rendered during a rebuild are sent with `Cache-Control: no-cache`.
The invalidation at the end goes through Drupal's cache tags invalidator, so
Purge and similar modules pass it on.

**Why is the default to invalidate every cached response?**
A rebuild can change what anyone may see on any page and in any API response.
Narrow it on the settings page if a full flush after a rebuild costs too much.

## Maintainers

- Dane Petersen - [deadnorth](https://www.drupal.org/u/deadnorth)
