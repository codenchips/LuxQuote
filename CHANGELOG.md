# Changelog

## 0.2.29 - 2026-12-23

Version: `0.2.28` -> `0.2.29`

Changes included:

- `74d96fb` Keep deployed files readable while protecting database backups

## 0.2.28 - 2026-12-23

Version: `0.2.27` -> `0.2.28`

Changes included:

- `a676b67` Update OpenSpout and preserve Filament spreadsheet exports

## 0.2.27 - 2026-12-23

Version: `0.2.26` -> `0.2.27`

Changes included:

- `416ab44` deployment ok
- `d2c4cd2` Business Unit
- `8e18d84` deployment update

## 0.2.26 - 2026-12-22

Version: `0.2.26`

Changes included:

- `dc3a626` Verify manifest against assembled release

## 0.2.26 - 2026-12-22

Version: `0.2.25` -> `0.2.26`

Changes included:

- `2c9abd6` Update vulnerable Composer dependencies

## 0.2.25 - 2026-12-22

Version: `0.2.24` -> `0.2.25`

Changes included:

- `5efa47f` Docs
- `958f9ca` update for cloudways testing endpoints
- `f3efc6b` cover fixes - defaults
- `1c7eee7` Pricing mode
- `af15213` Table formatting
- `fad6f41` cover changes apply to existing lines. pdf padding removed to avoid blank pages. No offer now appears on PDF Bugfixes
- `5ff231b` Set up GitHub deployments for Cloudways

## Unreleased

- Customer Cover suggestions now fall back to 5%, 5%, 0% with Added direction when no customer-specific values have been saved. Existing saved defaults remain unchanged.
- New Salesforce projects show the verified customer's Cover suggestions in the create sidebar. Users with project Cover permission can override the values, change direction, or disable Cover for that project without changing the customer record. Customer default editing retains its separate permission.
- Project details and Customer Details Cover inputs accept whole-number percentages, hide spinner arrows, and ignore scroll-wheel changes. Existing fractional stored values are retained.

## 0.2.24 - 2026-11-20

Version: `0.2.23` -> `0.2.24`

Changes included:

- `f0b9f61` UI tweaks

The output screen aligns its orange Select areas actions with the option columns, removes the duplicate approval badge and calls the optional design cover **Cover Page**. History references link to accessible project pages.

## 0.2.23 - 2026-11-20

Version: `0.2.22` -> `0.2.23`

Changes included:

- `df143c5` Install Ghostscript for release verification

## 0.2.22 - 2026-11-20

Version: `0.2.21` -> `0.2.22`

Changes included:

- `3b1c20d` Fix deployment verification runner dependencies

## 0.2.21 - 2026-11-20

Version: `0.2.20` -> `0.2.21`

Changes included:

- `944ceda` bugfix: no slashes in project ref
- `8901f50` Switch cover buttons and default
- `9a48bd5` Edit location, do not adujust project name from SF
- `b54f2ca` created by and date editable by permission
- `a7c6f66` Refresh allows field selection
- `d9e7b9c` Enter goes down a row, no arrows on numeric fields
- `5d8ba59` full cursor control
- `c5e8248` Qty can be Each (e)
- `45ad7f8` pdf updated and sf accounts table, default cover
- `4889c93` reorganised left nav
- `9021bd1` New schedule cover sheets.  Salesforce accounts and projects improved and  tables linking.  Cant list projects  by customer
- `d6faf35` security and safeguaring updates
- `b167eec` maintenance mode

This rollout also reorganised navigation; added Salesforce Customers, customer Cover defaults and customer project history; refined project refresh and PDF cover output; and introduced administrator Tools for maintenance, Salesforce push control, database export and guarded import. See [PROJECT_STATUS.md](PROJECT_STATUS.md) for the week-by-week operational and feature summary.

## 0.2.20 - 2026-10-23

Version: `0.2.19` -> `0.2.20`

Changes included:

- `ac9b89c` filament updated

## 0.2.19 - 2026-10-23

Version: `0.2.18` -> `0.2.19`

Changes included:

- `f6a58ab` Reassign LuxQuote project creator
- `5c88c36` database documentation and mockups for new work
- `becb082` docker php upxdate

## 0.2.18 - 2026-09-10

Version: `0.2.17` -> `0.2.18`

Changes included:

- `7991982` Admin protection, Salesforce project details refreshable
- `e8303b9` perma delete project permission
- `dbf5669` Docs

## 0.2.17 - 2026-09-08

Version: `0.2.16` -> `0.2.17`

Changes included:

- `c7b288f` Products fetch transaactionally with rollback. Salesforce queries retry and fail gracefully
- `d75589e` PDF Queue system
- `e27c68a` Document packs allow configuration of quotes and shedules
- `6317406` Document packs offer Tender options
- `99c5306` Document packs included in output  history
- `08bc427` Validation bugfix
- `611c7d7` Revision diff on validation
- `ded76ea` Document queued output and revision comparison release

## 0.2.16 - 2026-09-07

Version: `0.2.15` -> `0.2.16`

Changes included:

- `7c665f6` Stabilize clean environment verification

## 0.2.15 - 2026-09-07

Version: `0.2.14` -> `0.2.15`

Changes included:

- `73ec78d` Pin CI PDF browser executable

## 0.2.14 - 2026-09-07

Version: `0.2.13` -> `0.2.14`

Changes included:

- `2bfd7bb` Fix clean CI application bootstrap

## 0.2.13 - 2026-09-07

Version: `0.2.12` -> `0.2.13`

Changes included:

- `863567f` Document production dependency security rollout
- `5666231` Harden production headers and deployment gate

## 0.2.12 - 2026-09-07

Version: `0.2.11` -> `0.2.12`

Changes included:

- `d755a09` docs updated
- `ae52a65` Upgrade framework dependencies for security advisories

## 0.2.11 - 2026-09-04

Version: `0.2.10` -> `0.2.11`

Changes included:

- `ec58384` Stats Pagination

## 0.2.10 - 2026-09-04

Version: `0.2.9` -> `0.2.10`

Changes included:

- `aed4801` Stats Spinner
- `fb2cfee` Currency symbol

## 0.2.9 - 2026-09-04

Version: `0.2.8` -> `0.2.9`

Changes included:

- `6a5dd75` Stats hotfix

## 0.2.8 - 2026-09-04

Version: `0.2.7` -> `0.2.8`

Changes included:

- `902f00e` Stats!
- `ded64c3` Stats hardened

## 0.2.7 - 2026-09-04

Version: `0.2.6` -> `0.2.7`

Changes included:

- `0656b8c` Resources, Add to Pack and document pack templates
- `25ebc4e` Document packs preview ok.  History retains 3 months only
- `cbaa224` Hardening

## 0.2.6 - 2026-09-03

Version: `0.2.5` -> `0.2.6`

Changes included:

- `9cf9378` docs updated
- `1a0cd8f` Optional legal page and no cover option if no tenders
- `d8fbdd3` hardening
- `60f7a2d` filenaming convention tweak
- `c94acd6` housekeeping temp file cleanups

## 0.2.5 - 2026-09-01

Version: `0.2.4` -> `0.2.5`

Changes included:

- Production deployment of the application changes prepared in `0.2.4` after reconciling the previously divergent `main` and `production` histories.
- The `0.2.5` commit itself changes only `VERSION` and this changelog; no second copy of the migrations or application changes was introduced.
- Added group-controlled post-login landing pages with access-checked Dashboard fallback and preserved intended URLs.
- Made the Filament sidebar start collapsed for each authenticated session.
- Added production database automation: compressed three-hourly backups retained for 48 hours and one daily backup retained for 14 days.
- Expanded emergency recovery to select a backup and choose reset-only, restore-only, or reset-and-restore, with validation, locking, maintenance mode, and visible results.
- Added deploy-owned Laravel maintenance mode around the database snapshot, code update, build, and forward migrations, including workflow cleanup after cancellation or failure.

## 0.2.4 - 2026-09-01

Version: `0.2.3` -> `0.2.4`

Changes included:

- Added GBP/EUR project display selection across project screens, validation, activity text, and generated documents; this is display-only and performs no currency conversion.
- Changed new-project revision numbering from `P0, R1, R2...` to `P1, P2, P3...` without rewriting existing projects.
- Made revision labels visible from `P1` on Quote and Schedule output and standardised timestamp-free exported filenames as `Reference-Project-Name-TL-Type-Pn` (`LS`, `PQ`, or `DP`).
- Reset **Design Complete** projects to **In Progress** when a new editable revision is created.
- Added the Salesforce public **Visits** calendar CLI and FullCalendar month/week/day interface, compact date navigator, business-hour/weekend defaults, all-day lanes, multi-day spans, and readable event styling.
- Added permission-controlled Salesforce Event viewing, creation, editing, and confirmed deletion with field-level metadata checks and graceful fallbacks for differing live Salesforce access.
- Added Calendar activity history with `Calendar` as Reference and green Created, blue Updated, and red Deleted action labels.
- Reorganised sidebar navigation into Salesforce, Admin, and Users sections; moved Products, Specials, History, Teams, and Visits to their requested groups.
- Polished Dashboard project tables with white project text, a roomier green Design Complete badge, and removal of the redundant Visibility column.
- Fixed Document Pack generated items so every Quote/Schedule uses the revision selected when generation starts.
- Added focused Calendar, Salesforce service, permissions, navigation, dashboard, authentication, output, revision, and filename regression coverage.
- Added the backup, emergency recovery, login default, and deployment-maintenance work described in `0.2.5`; `0.2.5` is the production-visible version after branch-history reconciliation.

## 0.2.3 - 2026-08-04

Version: `0.2.2` -> `0.2.3`

Changes included:

- `b2756f1` Specials interface
- `c04ef55` Numric validation, health check hardening
- `069bbdb` Paste Technical does not default existing SKU's

## 0.2.2 - 2026-08-03

Version: `0.2.1` -> `0.2.2`

Changes included:

- `e429c27` Restore Archived
- `96d6a76` sf cli commands
- `f7cadc8` Add Tenders!  Phase 1
- `f5588d6` Tenders Phase 2
- `adc8488` Enhanced keyboard controls on areas tables. "no offer" special condition.
- `ca86882` delete blanks without comfirmation
- `a83114a` Pick a Tender PDF By Area, Pick an area
- `a771f0b` Project Locking
- `5e329a8` Lock timeout fix
- `b541b67` Version number format change
- `20dc709` zero rrp lines flag in validation cover footer optional cover when no tenders
- `b44ab0e` Salesforce error checking

## 0.1.0-beta.12 - 2026-07-23

Version: `0.1.0-beta.11` -> `0.1.0-beta.12`

Changes included:

- `84f8791` Deployment runner fixes
- `fd10271` Salesforce Uploads Schedules and quotes as single filename by Rev - leave versioning to Saflesfoce ContentVersion

## 0.1.0-beta.11 - 2026-07-22

Version: `0.1.0-beta.10` -> `0.1.0-beta.11`

Changes included:

- `d3caf1d` Recovery script for deploy issues
- `b182921` Cover 550
- `0a4c038` Cover at 550 and show owner name on projects. tweaked log display.
- `7d1bc28` project list setting in profile and rollback script
- `40dfe91` Archive logs

## 0.1.0-beta.10 - 2026-07-17

Version: `0.1.0-beta.9` -> `0.1.0-beta.10`

Changes included:

- `d0b5c92` Teams filter better and CSV Order
- `0a5cf1b` Docs updated

## 0.1.0-beta.9 - 2026-07-16

Version: `0.1.0-beta.8` -> `0.1.0-beta.9`

Changes included:

- `1f7581f` Status docs updated
- `40b7ff5` SF Get Account CLI only
- `a6f9d8c` Teams!
- `f3d41f1` Cover fields (passive)
- `1d35d6c` Cover fields doc'd
- `de2bf82` log search tweaks
- `1b7e072` Cover maths and validation layout
- `e2cbb54` Engineer Name of PDFs (check SF User permissions)
- `6f006d6` Hardened SF failuire responses
- `6ef84eb` NET always LOWEST .  Tests updated
- `0925e45` Area rename and copy
- `9e4bb34` Branch name included

## 0.1.0-beta.8 - 2026-07-09

Version: `0.1.0-beta.7` -> `0.1.0-beta.8`

Changes included:

- `a9cfd7b` Added changelog to deployment

Deployment changelog entries are generated by `./deploy-production`.

Each production deploy records the new visible app version and the commit
subjects included between the previous `production` branch and `main`.
