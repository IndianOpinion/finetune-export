# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Fixed

- Phone redaction now replaces numbers written in Devanagari, Bengali, Gurmukhi, Gujarati, Odia, Tamil, Telugu, Kannada or Malayalam digits (for example `मोबाइल ९८७६५४३२१०`), which were left in the export. The currency guard also works after Indic text (`स्वीकृत ₹ 4500000000` is no longer replaced) and knows `रु.`, `रुपये`, `টাকা` and `৳`.
- Phone redaction now replaces an Indian mobile number written with the country code and no plus (`919876543210`, `91 98765 43210`, `91-9876543210`), which was left in the export. Twelve digits count only in that shape; groups of four (`9198 7654 3216`) are left to the Aadhaar check.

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
