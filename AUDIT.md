# Advanced Search audit

Baseline: `c260f1f8be29899199657a26b3998ab8c80b6d27`; branch: `arena/6d4d242c-roundcube-advanced-search`. Reviewed against the public [Roundcube 1.7.7 source](https://github.com/roundcube/roundcubemail/tree/1.7.7). The source version remains `3.7.1`; this is not a release bump and no release tag was created.

**Result:** No current exploitable vulnerability was confirmed in the tested paths. The baseline IMAP-input and folder-label risks below were fixed; live browser and IMAP probes returned no injection or XSS execution. Multifolder sorting/pagination, Drafts compose/send, folder display and Elastic settings/mobile rendering were verified end-to-end.

## Security findings and fixes

| Severity | Finding | Resolution and verification |
| --- | --- | --- |
| Medium — fixed | Baseline `quote()` skipped escaping when a value already contained a double quote; it did not use Roundcube's IMAP escaping. An authenticated caller could alter search predicates; arbitrary command execution or cross-account access was not established. | Use `rcube_imap_generic::escape()` (forced quotes except for the native subject-header path, which uses Roundcube's safe atom/quote selection), whitelist configured filters and AND/OR, cap criteria at 100 and values at 4096 bytes, reject NUL, normalize CR/LF in criterion values and reject ASCII controls in folder names. The live quote/OR probe and CRLF/`UID STORE` probe both returned no matches; an independent IMAP check found no `\Deleted` flags in INBOX. |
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
| Medium | Advanced subject searches used `SUBJECT` while Roundcube quick search uses `HEADER SUBJECT`; a message with repeated subject headers was missed. The Elastic And/Or dropdown was vertically centered across a wrapped row. | Use native subject-header search and escaping. Top-align the operator with the field dropdown; a live test compares native subject-only and advanced AND/OR results and verifies identical control positions. |
| Medium | Roundcube's default quick search checks Subject and From in Inbox, so a message from eBay with `order` only in its subject can match native search but not two Subject Contains fields. The earlier parity test forced Subject only and did not expose this distinction. | Keep Subject Contains subject-only; add an in-dialog hint and documentation for `From ebay AND Subject Contains order`. Live tests reproduce a native-only sender match and verify the workaround. |
| Low | The plugin's About version did not identify the exact deployed master commit. | Append the short Git revision from the checkout, an exported archive or Composer metadata; the live About page verifies the displayed version. |
| Low | The default config filename was incorrect; installation docs had a misspelled Composer package and outdated version examples. | Load `config.inc.php.dist` by default, preserve local config overrides, correct documentation and align docblocks with `3.7.1`. |
| Low | Fork metadata and README links still identified the upstream project; the original live audit could not be rerun from the repository. | Composer and runtime metadata identify Aaron Johnson's fork, preserve the stable plugin ID and credit upstream; README installation/links target the fork. Add a repeatable live harness and CI artifact upload. |

## Live verification

Authenticated Chromium **131** against Roundcube **1.7.7**, Elastic, SQLite, PHP **8.2.36** through PHP WASM, PyMap **0.36.7** for IMAP and aiosmtpd for SMTP capture. The server used a disposable `audit@example.test` account and a 10-message page size. The repeatable browser suite exited 0 with **16 steps, zero console/page errors and zero browser HTTP errors**; the intentional authenticated no-token probe separately returned 403. The live browser and IMAP data are synthetic; no external mail was sent. The suite starts its own local services, seeds 26 search messages, three native-action messages, eight subject/sender probes and a folder-name probe, and runs the assertions below.

| Area | Verified result | Evidence |
| --- | --- | --- |
| Multifolder search | Subject Contains `auditmail` (`HEADER SUBJECT auditmail`), All Folders: **26** matches across Archive (12), Drafts (2), INBOX (12), Sent (0), Trash (0); three pages of **10/10/6**, distinct qualified UIDs; native `multifolder_listing=true`. | [Full JSON](audit-evidence/live-report.json), [page 1](audit-evidence/live-search.png), [page 2](audit-evidence/live-page2.png) |
| Chrome autocomplete | Forced Chromium's native autofill state on the first and dynamically added criterion fields. In light and dark mode, focused and blurred field interiors were pixel-identical to normal fields; native focus rings, text and caret colors were retained. Browser suggestions were not disabled. | Generated `tests/live/artifacts/report.json` (`autofill`) and `tests/live/artifacts/autofill-*.png` |
| Subject parity and alignment | With native quick search explicitly restricted to Subject, Inbox `ebay order` and Advanced Search `ebay AND order` both returned three fixtures, including a repeated subject header; `OR` returned six. Native default Subject+From returned four, including `Order received` from eBay; `Order confirmation` from another sender did not match the default or subject AND. The And/Or dropdown and field dropdown had identical top coordinates. | Generated `tests/live/artifacts/report.json` (`subjectSearch`) and `tests/live/artifacts/subject-search.png` |
| Sender-only search | Archive `Order confirmed` from `eBay <orders@ebay.com>` matched native default quick search `ebay order` (one result); Advanced Search with two Subject Contains fields returned zero, while `From ebay AND Subject Contains order` returned the same message. | Generated `tests/live/artifacts/report.json` (`senderOnly`), `tests/live/artifacts/sender-subject-zero.png` and `tests/live/artifacts/sender-subject-search.png` |
| Sorting | Native Elastic Options → subject ascending began `Alpha auditmail`; descending began `Zulu auditmail`; sorted page 2 contained 10 distinct UIDs in the expected order. | [Full JSON](audit-evidence/live-report.json) (`sort`, `sortReversed`, `sortPage2`) |
| Folder headers/column | Inbox, Archive and Drafts headers with counts appeared; native folder column displayed Inbox/Archive/Drafts. The malicious folder name was literal in both its header and folder column. | [Page 1](audit-evidence/live-search.png), [folder XSS probe](audit-evidence/live-folder-security.png) |
| Drafts compose/send | Multifolder result `112-Drafts` opened compose with draft UID `112`, subject, body and original recipient. The recipient was changed to `recipient@example.test`; SMTP capture matched the unique subject and body. The plugin returned to Drafts with the other draft remaining. The repeatable fixture assigns its own UID and checks the same qualified-to-native behavior without assuming a UID. | [Compose screenshot](audit-evidence/live-draft.png), [captured SMTP message](audit-evidence/smtp-capture.eml), [JSON](audit-evidence/live-report.json) |
| Native message actions | The repeatable suite verifies move to Archive, delete to Trash, reply with SMTP capture and `In-Reply-To`, flag/unflag, and copy to Archive while preserving the INBOX original. It checks IMAP state independently. | Generated `tests/live/artifacts/report.json` and `tests/live/artifacts/smtp/` |
| Preferences and mobile | Header/column checkboxes were checked, menu was `messagemenu`, and all three preference images loaded (180/180/177 px). At 390×844 the dialog was at `(0,0)`, had no horizontal overflow, a 786 px content area, a hit-testable search field and a working close button. The repeatable suite also toggles, saves and reloads a preference. | [Preferences](audit-evidence/live-preferences.png), [desktop dialog](audit-evidence/live-dialog.png), [mobile dialog](audit-evidence/live-mobile.png) |
| About revision | Roundcube's Settings → About listed `advanced_search` as `3.7.1+0123456` from simulated Composer metadata, preserving the source link. | Generated `tests/live/artifacts/report.json` (`aboutVersion`) and `tests/live/artifacts/about-version.png` |

## Regression verification

- PHP standalone harness: **124 assertions passed** on PHP **7.4** and **8.2** (PHP WASM; native PHP was unavailable). It also checks runtime metadata against Composer, Git/archive/Composer revision resolution, sender/subject criteria and the stable plugin ID.
- JavaScript/jQuery harness: **13 tests passed** under Node.js 22 with jsdom 27.4.0, jQuery 3.7.1 and jQuery UI 1.13.3; `npm audit --prefix tests --audit-level=high` reported zero vulnerabilities. Tests include form validation, saved-search safety, responsive dialog geometry/styling, folder headers, checkbox/navigation protection, native pagination parameters, continuation cancellation, folder-column behavior and fork metadata/README consistency.
- Live harness: **16 browser/integration steps passed** under Node.js **24.18.0** and Chromium **131**; npm/Python dependencies are pinned and GitHub source archives use immutable commit refs. `npm ci --prefix tests/live` and `npm run test:live --prefix tests/live` passed locally.
- PHP syntax, JavaScript syntax and `git diff --check` passed.

Run the repository regressions:

```sh
php tests/advanced_search_test.php
npm ci --prefix tests
npm test --prefix tests
npm ci --prefix tests/live
npm run test:live --prefix tests/live
node --check advanced_search.js
git diff --check
```

## Limits

- The live environment used PHP WASM and PyMap/SQLite, not a native PHP deployment or a production IMAP provider. No production mail account, external SMTP delivery, shared-folder ACLs or cross-user attack was tested. Other Roundcube versions, browsers and skins were not exercised; this was an Elastic/Chromium audit.
- GitHub Actions runs the standalone regressions (PHP 7.4/8.2 and Node.js 22) and starts the disposable live Roundcube/IMAP/SMTP environment (Node.js 24.18.0, Python 3.11). The `live-integration` artifact includes the report, screenshots and service logs, including on failure. The suite does not exercise production provider-specific behavior or shared-folder ACLs.
- The live harness pins TinyMCE 5.10.9 because that is the version declared by Roundcube 1.7.7; npm reports known advisories for that test-only upstream editor asset. The plugin's production dependency manifest was not changed to add it.
- The inherited `LICENSE` text is GNU AGPL v3 while Composer and existing PHP/JavaScript declarations say GPL v3. This PR documents that discrepancy rather than changing the license terms.
- This is a targeted plugin audit, not a full dependency, infrastructure or Roundcube core security assessment.
