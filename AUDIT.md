# Advanced Search audit

Baseline: `c260f1f8be29899199657a26b3998ab8c80b6d27`; branch: `arena/6d4d242c-roundcube-advanced-search`. Reviewed against the public [Roundcube 1.7.7 source](https://github.com/roundcube/roundcubemail/tree/1.7.7). The source version remains `3.7.1`; this is not a release bump and no release tag was created.

**Result:** No current exploitable vulnerability was confirmed in the tested paths. The baseline IMAP-input and folder-label risks below were fixed; live browser and IMAP probes returned no injection or XSS execution. Multifolder sorting/pagination, Drafts compose/send, folder display and Elastic settings/mobile rendering were verified end-to-end.

## Security findings and fixes

| Severity | Finding | Resolution and verification |
| --- | --- | --- |
| Medium — fixed | Baseline `quote()` skipped escaping when a value already contained a double quote; it did not use Roundcube's IMAP escaping. An authenticated caller could alter search predicates; arbitrary command execution or cross-account access was not established. | Use `rcube_imap_generic::escape($value, true)`, whitelist configured filters and AND/OR, cap criteria at 100 and values at 4096 bytes, reject NUL, normalize CR/LF in criterion values and reject ASCII controls in folder names. The live quote/OR probe and CRLF/`UID STORE` probe both returned no matches; an independent IMAP check found no `\Deleted` flags in INBOX. |
| Medium — fixed, impact conditional | Baseline `advanced_search_add_mbox()` interpolated the IMAP folder name directly into HTML (`advanced_search.js:176` at the baseline). An HTML-bearing folder name could become a stored DOM-XSS sink if an attacker can introduce such a folder into a victim's visible mailbox set. The baseline sink was identified in source; cross-account/shared-folder exploitation was not tested. | Create folder headers with jQuery DOM nodes and `.text()`; the native folder selector/column escape names. A live folder named `Audit <img src=x onerror=window.auditFolderXss=1>` rendered literally, produced escaped header HTML and no image node, and did not execute. See [folder probe](audit-evidence/folder-security.json) and [screenshot](audit-evidence/live-folder-security.png). |
| Low — fixed / hardening | Baseline saved-search handlers accepted GET/POST, emitted success before checking persistence, and returned entire stored preference objects without validating their shape. Saved names were sanitized as identifiers, and invalid UTF-8 could reach the UI. No cross-user access or file traversal was identified. | Save, delete and search/continuation mutations use POST; continuation also requires an exact session search ID. Saved names preserve Unicode/punctuation up to 128 characters and reject invalid UTF-8; loaded searches validate criteria/folder and return only approved fields, with the key as canonical name. Legacy valid folders remain supported; invalid stored keys are hidden. GET save/delete were rejected even with a valid token; a path-like saved name round-tripped as a preference key and was deleted. |

### Authentication, CSRF and data paths

- An authenticated POST to `plugin.save_search` without a token returned HTTP **403**. An anonymous request carrying the authenticated token returned Roundcube's session-error/login JSON (HTTP 200), not plugin success. Core `rcmail::action_handler()` enforces request security before plugin execution; plugin mutation handlers also explicitly read POST data.
- GET `save_search` and `delete_search` returned an explicit empty-name rejection; a wrong continuation ID returned “The search result is not available anymore. Please repeat the search.” Overlong criterion values and a CRLF-bearing folder were rejected.
- The saved name `<img src=x onerror=window.auditXss=1>` was saved, displayed literally in the option and confirmation, loaded and deleted. The confirmation HTML contained `&lt;img ...&gt;`; `window.auditXss` stayed false and no image node was inserted. The baseline had already used `rcube::Q()` for saved-name feedback and `.text()` for options; this probe verifies the current path, not a newly claimed saved-name XSS.
- `../../audit-path` was saved, loaded and deleted as a literal Roundcube preference key; saved-search names are never passed to a filesystem API. The plugin's image helper uses fixed filenames and Roundcube's selected skin; no user-controlled path sink was identified in this plugin. Saved preferences are scoped to the authenticated user.

## Functional findings and fixes

| Severity | Finding | Resolution |
| --- | --- | --- |
| High | The plugin intercepted native list/mark actions and used its own `__MB__` UID convention. It could lose sort/column parameters, rerun searches instead of paginating saved results and interfere with native actions or Drafts. | Use native multifolder search results and qualified `UID-folder` identifiers. Remove native list/mark interception; use query-specific IDs so another tab cannot silently reuse a different set. Legacy `__MB__` links are still accepted; only configured Drafts UIDs are normalized for compose/send. |
| Medium | Folder headers and folder columns could become stale or intercept list navigation and checkbox selection. The Elastic dialog lost Bootstrap styling on reset and clipped/hid controls on mobile. | Build headers from native folder subsets; skip headers/hidden rows during traversal and suppress header checkboxes. Synchronize native and widescreen folder columns. Restyle reset/dynamic controls, recenter and resize the dialog, hide the duplicate mobile Search button and restore a visible mobile close button. |
| Medium | Incomplete or interrupted AJAX searches could leave the interface locked or continue after navigation. | Debounce continuation, tie it to the active search ID, cancel timers/in-flight plugin requests when leaving and clear loading state on completion or failure. |
| Low | The default config filename was incorrect; installation docs had a misspelled Composer package and outdated version examples. | Load `config.inc.php.dist` by default, preserve local config overrides, correct documentation and align docblocks with `3.7.1`. |

## Live verification

Authenticated Chromium **131** against Roundcube **1.7.7**, Elastic, SQLite, PHP **8.2.36** through PHP WASM, PyMap **0.36.7** for IMAP and aiosmtpd for SMTP capture. The server used a disposable `audit@example.test` account and a 10-message page size. The browser run exited 0 with **zero console/page errors and zero browser HTTP errors**; the intentional authenticated no-token probe separately returned 403. The live browser and IMAP data are synthetic; no external mail was sent.

| Area | Verified result | Evidence |
| --- | --- | --- |
| Multifolder search | SUBJECT `auditmail`, All Folders: **26** matches across Archive (12), Drafts (2), INBOX (12), Sent (0), Trash (0); three pages of **10/10/6**, distinct qualified UIDs; native `multifolder_listing=true`. | [Full JSON](audit-evidence/live-report.json), [page 1](audit-evidence/live-search.png), [page 2](audit-evidence/live-page2.png) |
| Sorting | Native Elastic Options → subject ascending began `Alpha auditmail`; descending began `Zulu auditmail`; sorted page 2 contained 10 distinct UIDs in the expected order. | [Full JSON](audit-evidence/live-report.json) (`sort`, `sortReversed`, `sortPage2`) |
| Folder headers/column | Inbox, Archive and Drafts headers with counts appeared; native folder column displayed Inbox/Archive/Drafts. The malicious folder name was literal in both its header and folder column. | [Page 1](audit-evidence/live-search.png), [folder XSS probe](audit-evidence/live-folder-security.png) |
| Drafts compose/send | Multifolder result `112-Drafts` opened compose with draft UID `112`, subject, body and original recipient. The recipient was changed to `recipient@example.test`; SMTP capture matched the unique subject and body. The plugin returned to Drafts with the other draft remaining. | [Compose screenshot](audit-evidence/live-draft.png), [captured SMTP message](audit-evidence/smtp-capture.eml), [JSON](audit-evidence/live-report.json) |
| Preferences and mobile | Header/column checkboxes were checked, menu was `messagemenu`, and all three preference images loaded (180/180/177 px). At 390×844 the dialog was at `(0,0)`, had no horizontal overflow, a 786 px content area, a hit-testable search field and a working close button. The desktop dialog was centered and styled. | [Preferences](audit-evidence/live-preferences.png), [desktop dialog](audit-evidence/live-dialog.png), [mobile dialog](audit-evidence/live-mobile.png) |

## Regression verification

- PHP standalone harness: **96 assertions passed** on PHP **7.4** and **8.2** (PHP WASM; native PHP was unavailable).
- JavaScript/jQuery harness: **7 tests passed** under Node.js 22 with jsdom 27.4.0, jQuery 3.7.1 and jQuery UI 1.13.3; `npm audit --prefix tests --audit-level=high` reported zero vulnerabilities. Tests include form validation, saved-search safety, responsive dialog geometry/styling, folder headers, checkbox/navigation protection, native pagination parameters, continuation cancellation and folder-column behavior.
- PHP syntax: **89 files passed** (plugin, config, test harness and localizations); JavaScript syntax and `git diff --check` passed.

Run the repository regressions:

```sh
php tests/advanced_search_test.php
npm install --prefix tests
npm test --prefix tests
node --check advanced_search.js
git diff --check
```

## Limits

- The live environment used PHP WASM and PyMap/SQLite, not a native PHP deployment or a production IMAP provider. No production mail account, external SMTP delivery, shared-folder ACLs or cross-user attack was tested. Other Roundcube versions, browsers and skins were not exercised; this was an Elastic/Chromium audit.
- The live suite covered Drafts compose/send, not message deletion/move/reply end-to-end. Native list/mark interception was removed and selection/header behavior was tested; production staging should still cover provider-specific IMAP behavior and other native actions.
- GitHub Actions runs the standalone regressions (PHP 7.4/8.2 and Node.js 22); it does not start the disposable live Roundcube/IMAP environment.
- This is a targeted plugin audit, not a full dependency, infrastructure or Roundcube core security assessment. The production dependency manifest was not changed.
