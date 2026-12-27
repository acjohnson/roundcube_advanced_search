# Changelog

All notable changes to `advanced_search` should be documented in this file.

## [Unreleased]

## [3.7.2] - 2026-12-26

- Use Roundcube's native multifolder search, pagination, sorting and message actions; preserve qualified message UIDs and Drafts handling.
- Validate and escape search criteria, preserve saved-search names safely, harden saved-preference loading, and acknowledge saves/deletes only after preference persistence succeeds.
- Restore folder headers and folder-column preferences without interfering with list navigation or selection; improve the Elastic dialog (including mobile resizing and controls) and handle interrupted or incomplete searches.
- Correct installation and configuration documentation, align the docblock versions, and add standalone PHP and JavaScript regressions.
- Identify the fork consistently in Composer, runtime metadata and README installation/credits; add repeatable live Roundcube/IMAP/SMTP/Chromium regressions and CI artifact upload.
- Correct the Composer package name to `acjohnson/advanced_search` so it resolves from the fork and Roundcube installs it in `plugins/advanced_search`.
- Align Elastic And/Or controls with the field dropdown and use Roundcube's native `HEADER SUBJECT` search semantics for subject criteria.
- Show the installed Git commit's short hash beside the plugin version on Roundcube's About screen for Git, archive and Composer deployments.
- Clarify that Roundcube quick search also checks From by default and add live regressions for sender/subject matches versus subject-only searches.
- Match native quick-search word/phrase behavior in Subject Contains (unquoted words are ANDed; quoted phrases stay together) and expose an explicit Subject or From criterion for Inbox's native default headers.
- Add a default Quick search fields criterion that follows Roundcube's folder-specific native search options and displays the effective fields; explicit Subject Contains remains subject-only.
- Preserve Elastic's light and dark search-field colors when Chrome autofills a criterion without disabling browser suggestions.
- Add Search within results for native and Advanced Search results, with repeatable narrowing, exact UID snapshots and saved refinements that remain reusable. Oversized snapshots stay out of IMAP commands; unavailable snapshots fail explicitly instead of broadening results.
- Add native attachment-presence criteria, inclusive received/sent date ranges and rolling/calendar presets, multifolder selection and Trash/Spam exclusions; preserve per-folder quick-search fields.
- Add nested criteria groups, group/criterion exclusion and a live criteria preview; improve saved searches with Run, Favorite, Rename and explicit Overwrite.
- Refactor the Advanced Search form into aligned scope, criteria and action areas in Elastic and Larry; remove the duplicate Search button and keep saved controls and criterion tools usable on mobile.
- Preserve complete multifolder sorting and pagination above Roundcube's 1,000-message-per-folder sorting limit; fetch headers in bounded chunks.

## [2.1.7] - 2026-04-11

- Formalized the plugin's self-metadata through `advanced_search::PLUGIN_VERSION` and `advanced_search::info()`.
- Aligned self-versioning with a cleaner release workflow while keeping existing plugin behavior intact.
