# finetune-export

A WordPress plugin that exports your published posts as JSONL for fine-tuning, with field selection, redaction of names and addresses, a sample preview and a local token estimate. It exists because the easy ways out of WordPress (database dumps, the XML export, files in uploads) leak drafts, personal data and private files.

Written from scratch; not derived from any third-party plugin.

Redaction is best-effort. It will miss some personal data. The export, and what you do with it, is your responsibility under the data-protection law that applies to you.

This project came out of the work on indianopinion.org and is written from scratch; it is independent of and not affiliated with any third-party plugin it integrates with.

By default only published posts are exported and redaction is on. The plugin makes no model calls and uploads nothing. Files are written to a protected directory (the plugin refuses to run if none is safe) and reached only through an expiring link for a signed-in user. Files are removed only by the retention setting or by an explicit operator delete, and each removal is logged.

**Measured result:** on the site this came from, private export archives written under uploads were reachable by direct URL through the media mirror; writing to a protected directory with a signed-in download route closed it.

## Install

Requires WordPress 6.4+, PHP 8.1+ with `dom`, `json` and `mbstring`. `intl` (Unicode NFC) and `zlib` (gzip output) are optional.

**Without Composer:** download the source zip from the [latest release](https://github.com/IndianOpinion/finetune-export/releases/latest), unzip it, rename the folder (for example `finetune-export-0.1.0`) to `finetune-export` and put it in `wp-content/plugins/`. Activate it. The plugin loads its classes with `autoload.php`; nothing else is needed.

**With Composer:** the package is not on Packagist yet (the listing is pending), so tell Composer where it lives first. The package type is `wordpress-plugin`, and Composer puts such a package in `vendor/`, where WordPress never loads it, unless the project uses [`composer/installers`](https://github.com/composer/installers). This package does not pull that in, so the project has to. Run these where your `composer.json` is (run `composer init` first if there is none):

```sh
composer config repositories.finetune-export '{"type": "vcs", "url": "https://github.com/IndianOpinion/finetune-export", "no-api": true}'
composer config allow-plugins.composer/installers true
composer require composer/installers
composer require indianopinion/finetune-export
```

- `allow-plugins`: `composer/installers` is a Composer plugin, and Composer 2.2 and later refuse to run a plugin that `allow-plugins` does not list. Without that line, `composer require composer/installers` stops with "blocked by your allow-plugins config" when it cannot ask (CI, scripts, `--no-interaction`).
- Where the plugin lands: `composer/installers` puts it in `wp-content/plugins/finetune-export/` relative to `composer.json`. That is your site's plugins folder only when `composer.json` sits in the WordPress root (next to `wp-config.php`). If it sits elsewhere, say where the plugins folder is **before** requiring the plugin, with the path relative to `composer.json`, for example for WordPress in `web/`:

  ```sh
  composer config --json extra.installer-paths '{"web/wp-content/plugins/{$name}/": ["type:wordpress-plugin"]}'
  ```

  Bedrock and similar projects already set `installer-paths` and allow the plugin, so there only the first and last commands are needed.
- `"no-api": true` makes Composer read the repository with git over HTTPS instead of the GitHub API. A plain `vcs` entry reads every branch and tag through the API, which allows anonymous callers 60 requests an hour, so it often fails without a GitHub token on shared machines and CI runners. With `no-api`, no token is needed, but the machine running Composer needs `git`.

Then activate the plugin as usual. It has no runtime Composer dependencies and loads its classes with `autoload.php`, so no other repository entry is needed. When the Packagist listing is live, the `repositories` entry can go.

**As a must-use plugin:** copy the plugin folder to `wp-content/mu-plugins/finetune-export/` and copy `examples/mu-loader.php` to `wp-content/mu-plugins/finetune-export-loader.php`. The loader requires `autoload.php`, registers the plugin and runs the activation once (tables, capabilities, daily event).

## Quick start

1. Choose where files go. Best: a directory outside the web root, in `wp-config.php`:
   ```php
   define('FINETUNE_EXPORT_DIR', '/srv/private/finetune-exports');
   ```
   Without it the plugin uses `finetune-exports` one level above the WordPress root, if that parent is writable. If no safe directory exists, nothing runs. When WordPress lives in its own subdirectory (site URL `/wp` under the home URL, as in many Composer layouts), that default is inside the served home directory and is refused: set `FINETUNE_EXPORT_DIR`.
2. Tools > Fine-tune export > Profiles: pick fields, shape and templates. Press **Preview these settings** to see the first records after cleaning and redaction. Nothing is written.
3. Press **Run export**. The job runs in batches through WP-Cron. Watch it on the Jobs tab.
4. On the Jobs tab press **Create train download link**. The link works only for you, while signed in, for 60 minutes by default.
5. When you are done, press **Delete files**.

From WP-CLI:

```sh
wp finetune-export check-directory
wp finetune-export preview --limit=3
wp finetune-export count
wp finetune-export run --foreground
wp finetune-export link 12 --user=1 --ttl=30
wp finetune-export delete 12 --yes
```

## Configuration

Site settings (Settings tab). A constant `FINETUNE_EXPORT_<NAME>` in `wp-config.php` wins and makes the field read-only.

| Setting | Default | Constant | Note |
|---|---|---|---|
| Export directory | `finetune-exports` above ABSPATH | `FINETUNE_EXPORT_DIR` | Or the `finetune_export_directory` filter. Never inside uploads. |
| Retention in days | 0 (keep until you delete) | `FINETUNE_EXPORT_RETENTION_DAYS` | Counted from the end of the job |
| Link lifetime | 60 minutes | `FINETUNE_EXPORT_LINK_TTL_MINUTES` | 5 minutes to 7 days (filterable maximum) |
| Email me the link | off | `FINETUNE_EXPORT_EMAIL_LINK` | Sends only to your own account address |
| Preview size | 5 | `FINETUNE_EXPORT_PREVIEW_SIZE` | At most 50 |
| Directory inside the web root | not acknowledged | | Needs `finetune_export_sensitive`; void when the path changes |

Profile settings (Profiles tab, or `wp finetune-export profiles import`):

| Setting | Default | Note |
|---|---|---|
| Post types | `post` | Public types only |
| Statuses | `publish` | Others need "allow unpublished content" and `finetune_export_sensitive` |
| Password-protected posts | excluded | Including them needs `finetune_export_sensitive` |
| Date range, categories, tags, authors | none | Include and exclude lists; dates inclusive, site time |
| Minimum and maximum body length | none | Characters after cleaning |
| Record limit | none | |
| Fields | title, body | Also id, excerpt, date, modified, permalink, categories, tags, author, image_alt, allowlisted meta keys |
| Keep empty fields | off | Off drops template lines whose placeholders are all empty |
| Text format | `text` | `text`, `markdown` or `html` (small tag allowlist) |
| Apply content filters / render dynamic blocks / keep image alt text | off | |
| Shape | `chat` | `chat`, `prompt_completion`, `text` |
| Templates | `Write an article with the headline: {title}` and `{body}` | Generic; replace them |
| Include metadata | off | Adds post id, permalink, date |
| Redaction, each type | on | url, email, ip, aadhaar, pan, phone, address, name. Turning one off needs `finetune_export_sensitive` |
| Placeholders | `[NAME]`, `[EMAIL]`, `[PHONE]`, `[ADDRESS]`, `[POSTCODE]`, `[IP]`, `[AADHAAR]`, `[PAN]` | |
| Name sources | users, my list, honorifics, filter | Users include display, first, last, nick names and logins |
| Allowlist | empty | Names and phrases never replaced |
| Consistent pseudonyms | off | `[NAME_1]`, `[NAME_2]` per record |
| Maximum tokens per record | none | Policy `skip` or `truncate` (at a paragraph break) |
| Validation split | 0 percent | Stable split by job seed and post id |
| Compress | off | gzip |

Per post: the **Exclude from training exports** switch in the editor. Per category: the same switch on the category screen. Both are shown only to holders of `finetune_export_run`.

### Capabilities

- `finetune_export_run`: preview, count, run, download, delete your own jobs. Administrators get it on activation.
- `finetune_export_sensitive`: unpublished or password-protected posts, turning off any redaction type or name source, the web root acknowledgement, acting on other users' jobs. Administrators on a single site; super admins only on multisite.

### Personal data

Job records name users: who created a job, who issued links, who cancelled or resumed it, who downloaded (with the IP address if `finetune_export_log_download_ip` is on). The plugin registers a personal data exporter and eraser with WordPress (Tools > Export Personal Data and Erase Personal Data). The export lists every job that names the user, with those entries. The eraser anonymises: each reference to the user becomes user 0, the IP addresses of their downloads are dropped and their links are revoked; the job records and their counts stay. Export files hold post content, not data about the requester, and are not touched.

### Hooks

| Filter | Receives | Default |
|---|---|---|
| `finetune_export_query_args` | query arguments, profile | published posts of the profile's types |
| `finetune_export_fields` | field map, post data, profile | |
| `finetune_export_clean_text` | cleaned text, field name, post data | unchanged |
| `finetune_export_redaction_rules` | list of rules, profile | built-in rules in order |
| `finetune_export_names` | list of names, profile | empty |
| `finetune_export_name_stoplist` | list of words | shipped list |
| `finetune_export_honorifics` | list of words | shipped list |
| `finetune_export_street_types` | list of words | shipped list |
| `finetune_export_record` | record array, post data, profile | unchanged; return null to skip |
| `finetune_export_token_estimator` | `TokenEstimator` | `HeuristicEstimator` |
| `finetune_export_directory` | path or null | null |
| `finetune_export_batch_size` | int | 100 |
| `finetune_export_link_ttl_max` | seconds | 604800 |
| `finetune_export_log_download_ip` | bool | false |
| `finetune_export_privacy_erase` | bool, user id | true; false keeps job records' user ids as an audit trail when a personal data erasure runs |
| `finetune_export_strip_unknown_shortcodes` | bool | true |
| `finetune_export_log` | handled, level, message, context | false (writes to `error_log`) |

"Post data" is an `IndianOpinion\FinetuneExport\Content\PostData` object; `$post->id` gives the post id.

Actions: `finetune_export_job_started`, `finetune_export_job_completed`, `finetune_export_job_failed` (job id, counters), `finetune_export_file_removed` (job id, reason), `finetune_export_downloaded` (job id, user id, outcome).

REST: `GET|HEAD /wp-json/finetune-export/v1/download/<token>`, `POST /finetune-export/v1/preview`, `GET /finetune-export/v1/jobs` and `/jobs/<id>` (no file contents).

## How it works

1. **Select.** Posts are read in ascending id order through `get_posts`, in batches. Every narrowing rule that drops a post counts a reason (`out_of_range`, `excluded_term`, `excluded_author`, `too_short`, `too_long`, `opted_out`, `opted_out_category`, `duplicate`, and so on). Revisions, attachments, trash and autosaves are never selected.
2. **Clean.** Block comments and shortcode tags go, enclosed shortcode text stays, scripts, iframes, forms and similar elements go with their content, entities are decoded, whitespace and invisible characters are normalised.
3. **Fill templates, then redact** in a fixed order: URLs, emails, IPs, Aadhaar numbers, PAN numbers, phones, addresses and postcodes, names. Placeholders are protected markers, so a later rule never matches an earlier placeholder.
4. **Estimate** tokens locally (see below), apply the token limit, encode one JSON object per line.
5. **Write** batch by batch to a `.part` file (0600) in the protected directory (0700, with deny files). On completion it is renamed. A dead batch is cut back to the last good offset and resumed.
6. **Download** through a signed link: 83 characters, no file extension, HMAC-SHA256 over job, user, expiry and a nonce, keyed by the site salts and a per-site secret. Anonymous requests get 401 before any lookup; every other refusal, including an expired link, is the same 404.

The **token estimate**: ASCII letter and digit runs count `ceil(length / 4)`, other ASCII punctuation 1, whitespace 0, Han, Kana and Hangul 1 per character, every other character `ceil(bytes / 2)`, plus 4 per chat message or 3 per record. It can be off by 25 percent or more, most for non-Latin scripts. Measure it against your model's tokeniser with `php tools/calibrate.php` (offline, see the script header) and plug in your own estimator if you need better.

The **web root** is ABSPATH, the content directory, the home directory when WordPress lives in a subdirectory of the site, and the server's document root when PHP reports one. A directory inside any of them needs the acknowledgement.

If the directory is inside the web root (acknowledged), a **self-check** on save and once a day writes a random canary file and asks for it over HTTP through the site's URL. If it is served, jobs and downloads stop until the check passes. A network error, a redirect or a server error is reported as "unknown", never as safe; only a 4xx refusal counts as safe.

## Limitations

- Redaction is lists and patterns. It misses names not on a list and not after an honorific, unusual address and phone formats, and personal data in images. It also replaces some text that is not personal. Review the preview and the redaction report.
- **Aadhaar numbers** are caught as 12 digits, unbroken or in 4-4-4 groups with the same separator twice (space, no-break or thin space, hyphen, figure dash or en dash), in ASCII or Indic-script digits (Devanagari, Bengali, Gurmukhi, Gujarati, Odia, Tamil, Telugu, Kannada, Malayalam), when the first digit is 2 to 9 and the Verhoeff check digit is right, or when the word Aadhaar (or Aadhar, UID, UIDAI, or the word in an Indic script) is within 40 characters before the number. After the keyword, dotted groups count and the number may touch the keyword (`आधार२३४५...`). The Indic word must stand alone, so `आधारभूत` ("basic") does not count, and the Hindi phrase `आधार पर` ("on the basis of") does not count. A short number next to it (a serial number, "2 copies") does not stop it. Masked forms such as `XXXX XXXX 1234` are replaced too. Left alone: three years in groups (`2022 2023 2024`, even after the keyword), a number after a currency sign or word (`₹`, `Rs.`, `रु.`, `रुपये`, `টাকা`) or followed by a rupee or taka word, and a number next to another group of four or more digits. Missed: a mistyped number with no keyword before it, other groupings (`2345 67890123`), an em dash between groups, numbers glued to letters other than the keyword, a number after the Hindi `आधार पर` that fails the check, and the 16-digit Virtual ID. About one in ten unrelated 12-digit numbers that start with 2 to 9 passes the check and is replaced, in any script or language, for example an unbroken phone number with its country code or a 12-digit amount.
- **PAN numbers** are caught as five letters, four digits and one letter, in capitals, with a fourth letter that is a holder type (P, C, H, F, A, T, B, L, J, G or E). After a PAN keyword within 40 characters before it, any fourth letter counts: an unbroken PAN in any case, or one split by a space, hyphen or en dash in capitals (`ABCDE 1234 F`). A lower-case split PAN counts only straight after the keyword (`pan: abcde 1234 f`). The keyword is `PAN` in capitals, `Pan` or `pan` followed by card, no, number or a colon, Permanent Account Number in any case, or `पैन` as a word (not `पैनल`). `Pan` or `pan` alone only lets through an unbroken PAN with a holder-type fourth letter, so "Peter Pan" and "pan masala" do not trigger it. Missed: a lower-case or split PAN with no keyword before it, a lower-case split PAN with words between it and the keyword, full-width letters and digits, and an em dash between the parts. A GSTIN (`27ABCPE1234F1Z5`) is replaced whole with `[PAN]`, because characters 3 to 12 of a GSTIN are the holder's PAN: two digits, the PAN with a holder-type fourth letter, an entity number from 1 to Z, `Z`, and a check character, all in capitals or all in lower case. The check character is not verified, so a GSTIN with a typo is replaced too. A GSTIN in mixed case, or glued to other Latin letters or digits, is missed; one written straight after Devanagari or CJK text is replaced. Capitalised product or batch codes of the same shape are replaced, and after a PAN keyword so is any capitalised code of that shape, such as `APRIL 2025 A` in shouted text.
- Other Indian identity numbers (voter ID, driving licence, passport, UPI IDs) have no rule.
- Single-word names from site users need 4 or more letters, a capital, and not to start a sentence; this trades recall for fewer false hits.
- The token estimate is advisory.
- No multi-turn chat records in 0.1.0.
- Downloads have no byte ranges or resume.
- Tested up to 200,000 posts in design; the user list for redaction is capped at 50,000 names.
- **Phone numbers** are matched in ASCII digits and in Devanagari, Bengali, Gurmukhi, Gujarati, Odia, Tamil, Telugu, Kannada and Malayalam digits, mixed or not. Arabic-Indic and full-width digits (`０３-１２３４-５６７８`) are not matched and stay in the export. A national number has 10 or 11 digits; 12 digits count only as India's code `91` without the plus followed by a mobile number (`919876543210`, `91 98765 43210`). `0091` and other country codes without a plus are missed.

## Uninstall

Uninstall removes the options, the two job tables, the per-post and per-category opt-out meta, and the capabilities. **It never removes export files**, because the job history that records removals goes with the tables. Delete files first with **Delete files** or `wp finetune-export delete <job> --yes`. Any files left stay in your export directory (`FINETUNE_EXPORT_DIR`, or `finetune-exports` one level above the WordPress root, with a `site-<id>` subdirectory on multisite).

## FAQ

**Does it send anything to a model or provider?** No. It makes no model call and uploads nothing. The only outbound request is the self-check to your own site.

**Why does my link return 404?** It has expired, been revoked, belongs to another user, the file was deleted, or you lost the capability. These look the same on purpose. Create a new link on the Jobs tab.

**Why not write to uploads?** Uploads are often copied to object storage or a CDN that serves them without asking the web server, so a deny rule does not protect them. Uploads are refused even with the acknowledgement.

**Can I export drafts?** Yes, with "allow unpublished content" and the `finetune_export_sensitive` capability. The screen warns while it is on.

**How do I keep a public figure's name?** Add it to the profile's allowlist.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## Licence

MIT. See [LICENSE](LICENSE).
