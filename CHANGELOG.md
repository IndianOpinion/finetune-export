# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- A personal data exporter and eraser for job records, registered with WordPress's privacy tools. The export lists every job that names the user (created it, issued a link, cancelled, resumed, removed files, downloaded, with the IP when download IP logging is on). The eraser sets each reference to the user to user 0, drops the IP of their downloads and revokes their links, keeping the records and counts. The filter `finetune_export_privacy_erase` (default true) can keep the user ids as an audit trail instead. `JobRepository::all()` takes an offset for the paged requests (#25).
- Redaction of Aadhaar numbers (`[AADHAAR]`): 12 digits, unbroken or 4-4-4, in ASCII or Indic-script digits, confirmed by the Verhoeff check digit or an Aadhaar keyword before the number; masked forms too. Lists of years and rupee amounts are left alone, and the Hindi `आधार पर` ("on the basis of") is not taken as the keyword (#12).
- Redaction of PAN numbers (`[PAN]`): capitals with a valid holder-type letter, or after a PAN keyword an unbroken PAN in any case or a split one in capitals. The keyword `PAN` is case-sensitive, so "Peter Pan" and "pan masala" do not trigger it (#13). A GSTIN is replaced whole with `[PAN]`, because characters 3 to 12 of a GSTIN are the holder's PAN.
- Both are on by default, including in profiles saved before this release, and turning either off needs `finetune_export_sensitive` like every other type.
- The two rules run after IPs and before phones, so in the list passed to the `finetune_export_redaction_rules` filter every rule from the phone rule on has moved two places. A filter that changes a rule by its position should look for the rule's class or `type()` instead.

### Changed

- README: the Composer install now works while the Packagist listing is pending. It adds the GitHub repository as a `vcs` source with `"no-api": true`, so no GitHub token is needed, and gives the steps that put the plugin in the site's plugins folder rather than `vendor/`: allowing and requiring `composer/installers`, and `installer-paths` when `composer.json` is not in the WordPress root. The zip install says which file to download and how to name the folder (#10).

### Fixed

- A failed file operation in the export directory (for example a retention removal the file system refuses) now raises only the plugin's exception, with the reason, instead of also writing a PHP warning to the log. `composer test` passes for non-root users again (#9).
- Phone redaction now replaces numbers written in Devanagari, Bengali, Gurmukhi, Gujarati, Odia, Tamil, Telugu, Kannada or Malayalam digits (for example `मोबाइल ९८७६५४३२१०`), which were left in the export. The currency guard also works after Indic text (`स्वीकृत ₹ 4500000000` is no longer replaced) and knows `रु.`, `रुपये`, `টাকা` and `৳`.
- Phone redaction now replaces an Indian mobile number written with the country code and no plus (`919876543210`, `91 98765 43210`, `91-9876543210`), which was left in the export. Twelve digits count only in that shape; groups of four (`9198 7654 3216`) are left to the Aadhaar check.
- Cleaning gives the same output on every libxml2 version for `embed`, `source` and `track`. On libxml2 2.14 and later, text written between `<embed>` and `</embed>` was kept in the export; it is now removed, as it was on older versions. On older libxml2, everything after an `<embed>`, `<source>` or `<track>` with no end tag, up to the end of the enclosing element, was dropped; that text is now kept, as on newer versions and in a browser.

## [0.1.0] - 2026-11-19

### Added

- Export of published posts as JSONL in three shapes: chat, prompt and completion, plain text.
- Profiles with selection (types, statuses, dates, terms, authors, lengths, limit), fields, templates and output format.
- Per-post and per-category opt-out switches.
- Cleaning of block markup, shortcodes, scripts and embeds into text, Markdown or a small HTML subset.
- Best-effort redaction of URLs, emails, IP addresses, phone numbers, postal addresses, postcodes and names, with placeholders, an allowlist, consistent pseudonyms and a counts-only report.
- Local token estimate with statistics, a token limit (skip or truncate) and an offline calibration script in `tools/`.
- Preview and count that write no file.
- Protected export directory that fails closed, 0700 with deny files, 0600 files, and a web root self-check.
- Signed, expiring, per-user download links on a REST route without file extensions.
- Batched, resumable background jobs with cancel, stall detection, validation split and gzip output.
- Retention setting (default: keep until deleted) and operator delete, each recorded in the job history.
- WP-CLI commands, REST routes, Site Health test.
