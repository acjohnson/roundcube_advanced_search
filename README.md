# Advanced Search Plugin for Roundcube

[![Tests](https://github.com/acjohnson/roundcube_advanced_search/actions/workflows/tests.yml/badge.svg?branch=master)](https://github.com/acjohnson/roundcube_advanced_search/actions/workflows/tests.yml)
[![GitHub License](https://img.shields.io/github/license/acjohnson/roundcube_advanced_search?style=plastic&logo=github&label=License&labelColor=blue&color=coral)](https://github.com/acjohnson/roundcube_advanced_search/blob/master/LICENSE)
[![GitHub Stars](https://img.shields.io/github/stars/acjohnson/roundcube_advanced_search?style=plastic&logo=github&label=Stars&labelColor=blue&color=deepskyblue)](https://github.com/acjohnson/roundcube_advanced_search/stargazers)
[![GitHub Contributors](https://img.shields.io/github/contributors/acjohnson/roundcube_advanced_search?style=plastic&logo=github&logoColor=white&label=Contributors&labelColor=blue&color=orchid)](https://github.com/acjohnson/roundcube_advanced_search/graphs/contributors)
[![GitHub Forks](https://img.shields.io/github/forks/acjohnson/roundcube_advanced_search?style=plastic&logo=github&logoColor=white&label=Forks&labelColor=blue&color=darkorange)](https://github.com/acjohnson/roundcube_advanced_search/forks)

This is Aaron Johnson's fork of [Gene Hawkins's Advanced Search plugin](https://github.com/texxasrulez/advanced_search). The Composer package is `acjohnson/advanced_search`; Roundcube installs it in `plugins/advanced_search` and uses `advanced_search` as the configuration name. The GitHub repository is named `roundcube_advanced_search`, but that is not the Composer package name.

## Installation Instructions

### Composer (this fork)

From the root of your Roundcube installation, register this fork as a VCS repository and install its default branch:

```sh
composer config repositories.roundcube-advanced-search vcs https://github.com/acjohnson/roundcube_advanced_search.git
composer require acjohnson/advanced_search:dev-master
```

The VCS repository is required unless the fork package is published on Packagist. The upstream package `texxasrulez/advanced_search` is a different package; do not use it to install this fork.

### Git

Clone this fork into Roundcube's `plugins` directory under the plugin name `advanced_search`:

```sh
cd /path/to/roundcube/plugins
git clone https://github.com/acjohnson/roundcube_advanced_search.git advanced_search
```

The default branch is `master`. From a separate checkout (outside the live plugin directory), export a copy without `.git` data:

```sh
cd advanced_search
git archive --format=tar --prefix=advanced_search/ master | tar -x -C /path/to/roundcube/plugins/
```

### FTP / archive

Download the [fork's default-branch archive](https://github.com/acjohnson/roundcube_advanced_search/archive/refs/heads/master.zip), extract it, and place it at `/path/to/roundcube/plugins/advanced_search`.

## Enable and configure

* Add `advanced_search` to `$config['plugins']` in Roundcube's `config/config.inc.php`.
* To override defaults, copy `config.inc.php.dist` to `config.inc.php` and modify it.

## Configuration

* Configure the available search criteria and the default Roundcube menu for the search button in `config.inc.php`. **Quick search fields** is the default criterion; set `default_criterion` to `SUBJECT` to keep subject-only as the default. The **Quick search fields** and **Subject or From** options are available even when an older custom configuration replaces `criteria` or `prefered_criteria`.
* The `LARGER` and `SMALLER` criteria accept bytes or sizes such as `1 KB`, `1.5 MB` and `2 GB`.
* `Subject Contains` searches only the subject. Unquoted words must all occur anywhere in it, in any order: one field containing `ebay order` is equivalent to separate `Subject Contains` fields `ebay` **And** `order`. Put quotes around `"ebay order"` to require that exact phrase in that order. Both forms use Roundcube's native `HEADER SUBJECT` criterion; use the row controls for `And`, `Or` and `Not`.
* **Quick search fields** uses the fields selected in Roundcube's native search-options menu for the selected folder (and shows the effective fields in the dialog). Roundcube checks **Subject and From** by default in Inbox and Subject and To in Sent/Drafts; custom selections such as Body or Entire message are respected. Each unquoted term may occur in any selected field and all terms are required; quoted phrases stay together. Choose **Subject or From** to explicitly search just those two headers regardless of native options. For example, both can find a message from `eBay` with `order` only in the subject; **Subject Contains** intentionally does not. The separate **From** `ebay` **And** **Subject Contains** `order` criteria are still available for explicitly requiring that split. The `From` field accepts partial sender text such as `ebay`.
* Advanced Search defaults to the current folder; select `All Folders` to match a quick search configured to search everywhere. Choose **Multiple folders** to search a selected set; **Exclude Trash** and **Exclude Spam/Junk** apply to All Folders, selected folders and subfolders. The effective quick-search fields are shown separately for each selected folder when they differ.
* **Has attachment** and **No attachment** use Roundcube's native attachment detection (MIME headers and attachment keywords). They require no value and can be combined with other criteria.
* **Date range (received)** and **Date range (sent)** accept a start and end date, inclusive; either boundary may be left blank. Choose **Today**, **Last 7/30/90 days**, **This/last month**, **This/last year**, or **Older than 1 year** to use a rolling or calendar preset. Presets remain relative when saved and rerun. The existing Before/On/Since controls also offer presets (Older than 1 year is range-only).
* Use **Search within results** from the message-list toolbar or the Advanced Search dialog to narrow a native quick search or an Advanced Search without re-entering its criteria. It can be repeated to narrow further; **New search** or **Reset search** starts fresh. Refinement keeps the original folder scope and exact result message UIDs: large snapshots are intersected locally without sending oversized UID lists to IMAP. If Roundcube cannot expose a safe snapshot, the plugin asks you to run a new search instead of silently broadening it. Saved refinements retain the original search criteria rather than message UIDs so they can be rerun, edited or copied later.
* Use **Add group** to combine nested criteria with parentheses, and **Not** or **Exclude** to negate or temporarily omit a criterion or group. The live **Criteria preview** shows how the active criteria will be combined. Groups are limited to five nested levels and 100 criteria per search.
* Saved searches support **Run**, **Favorite**, **Rename**, and **Overwrite**. Favorites appear first; **Save this search** creates a new name, while **Overwrite** explicitly replaces the selected saved search. Saved searches retain folder selection, exclusions, groups and date presets.
* The Advanced Search dialog groups folder scope, criteria and actions; it has one **Search** button and adapts to narrow screens. **Not** and **Exclude** stay together beside the criterion value and controls; opening the dialog focuses the first value when it can accept text.
* Folder headers and the folder column can be enabled independently in Settings → Advanced Search.

## Credits and upstream donations

* Wilwert Claude
* Ludovicy Steve
* Moules Chris
* [Global Media Systems](http://www.gms.lu)
* [Gene Hawkins](https://github.com/texxasrulez), original fork maintainer and author of the [upstream project](https://github.com/texxasrulez/advanced_search)
* [Aaron Johnson](https://github.com/acjohnson), maintainer of this fork

The following donation links belong to the upstream maintainer, Gene Hawkins, not this fork:

* Zelle: `texxasrulez` at `yahoo dot com`
* [PayPal](https://paypal.me/texxasrulez?locale.x=en_US)

## Versioning
- The current source version is `3.7.2`, defined by `advanced_search::PLUGIN_VERSION` in `advanced_search.php`.
- `advanced_search::info()` exposes the plugin metadata used by Roundcube for self-identification.
- The source version may use a `+dev` suffix for development and a clean version for releases; an installed Git hash is appended separately when available.
- Roundcube's **Settings → About** lists `advanced_search` with a short Git commit suffix when available, for example `3.7.2+0123456`. The suffix is generated from the installed revision; it does not require a release bump or tag.
- Git checkouts (including worktrees/submodules) use the plugin checkout's `HEAD`. Git/GitHub archives use an embedded commit ID. Composer installs without Git metadata use the package's installed reference or `composer.lock`. If none is available, the base version alone is shown.
- To inspect the exact full commit on a Git checkout: `git -C plugins/advanced_search rev-parse HEAD`. For Composer: `composer show acjohnson/advanced_search` (look for `source`/`dist`), or inspect `composer.lock`. `dev-master` is a moving branch name, not a revision; `composer update acjohnson/advanced_search` updates it to the latest commit.

For a release bump:
1. Update `advanced_search::PLUGIN_VERSION` and the PHP/JavaScript docblock versions.
2. Update `CHANGELOG.md`.
3. Create the matching release tag after verification.

## Tests

- `php tests/advanced_search_test.php` runs the standalone PHP regressions (no Roundcube installation or IMAP server is required).
- `npm ci --prefix tests && npm test --prefix tests` runs the JavaScript/jQuery UI and fork-metadata regressions (Node.js 20.19.x, 22.12+ in the 22.x line, or 24+).
- `npm ci --prefix tests/live && npm run test:live --prefix tests/live` runs the repeatable live suite. It requires Python 3.11+ and Linux; the npm package pins Node 24.18.0 and Chromium 131 (npm 11.16+ is recommended). It starts disposable Roundcube 1.7.7 (PHP WASM/SQLite), PyMap IMAP and an SMTP capture server, seeds mail, and runs Playwright. No Docker, native PHP, Composer, or external mail account is required.
- GitHub Actions runs the standalone PHP/JavaScript checks and the live suite for pull requests and pushes to `master`. The live job uploads its report, screenshots and service logs as `live-integration` artifacts, including on failure.

The live suite writes generated output to `tests/live/artifacts/` and caches downloaded sources in `tests/live/.runtime/`; both are ignored by Git. It uses synthetic mail and never sends external SMTP. Initial setup downloads pinned sources from GitHub and dependencies from npm/PyPI. See [AUDIT.md](AUDIT.md) for the audit, security findings and remaining staging limits.

## License metadata

The inherited repository contains a license discrepancy: [LICENSE](LICENSE) is GNU AGPL v3, while `composer.json` and the plugin's existing source declarations say GPL v3. This fork has not changed those license terms.

