# Changelog

## 1.2.4 - 2027-01-02
### Fixed
- Tables created by early releases now match the declared schema, so `occ db:schema:check` no longer reports Dupli. Existing rows are kept; no column is narrowed
- Paths longer than 1024 characters no longer fail to save on those installs

## 1.2.3 - 2026-12-25
### Fixed
- Scans failing with error 1130 when `dbhost` is `localhost`: the scanner now uses the Unix socket, like Nextcloud does ([#12](https://github.com/UrbanTechIO/urbanduplicati/pull/12), thanks @fcol95)
- Stopping or deleting a scan failed under PHP-FPM / mod_php ([#13](https://github.com/UrbanTechIO/urbanduplicati/pull/13), thanks @fcol95)
- Log no longer floods with `Notifier::prepare()` warnings ([#11](https://github.com/UrbanTechIO/urbanduplicati/pull/11), thanks @fcol95)
- Layout of forms, tables, pagination and narrow screens; reloading an inner page no longer returns 404 ([#10](https://github.com/UrbanTechIO/urbanduplicati/pull/10), thanks @FiberJack)

## 1.2.2 - 2026-12-25
### Fixed
- Scans failing on PostgreSQL (e.g. Nextcloud AIO): the scanner now connects with psycopg/psycopg2 when `dbtype` is `pgsql` and uses PostgreSQL upsert syntax ([#14](https://github.com/UrbanTechIO/urbanduplicati/issues/14), reported by @szafar)
- The dependency check asks for the driver matching your database instead of always PyMySQL
- Scans no longer appear "Running" forever after the server restarts or the scanner is killed: such a task is now marked as interrupted with a clear message (already-hashed files are cached, so starting it again is quick)
- The duplicate-grouping step no longer takes hours on large libraries: the BK-tree (weak pruning at high thresholds) is replaced by a vectorised numpy popcount search. Same groups, 33,500 files in about 30 seconds on a Raspberry Pi 5

### Added
- `urbanduplicati.python_path` system setting to use a virtual environment's Python
- Progress lines in the scan log while grouping ("Grouping: N/M files checked, G groups so far")

## 1.2.1 - 2026-10-12
### Fixed
- `info.xml` now validates against the Nextcloud App Store schema: removed the unsupported `<command>python3</command>` element (the dependency banner still checks for Python at runtime) and fixed the order of `<settings>` / `<navigations>`

## 1.2.0 - 2026-10-12
### Added
- Dependency check: a banner lists missing server components (Python 3, Pillow, NumPy, PyMySQL, ImageHash, optional pillow-heif and FFmpeg) with links and the install command
- `GET /api/v1/dependencies` endpoint reporting the status of each component
- Database migration that creates the app tables on fresh installs (contributed by @Nuhser)
- README requirements table and Docker guidance

### Changed
- New scans are refused with a clear error (HTTP 412) when required components are missing, instead of staying "pending" forever
- `info.xml` supports Nextcloud 25 to 35

### Fixed
- Scans stuck at "pending" after a Nextcloud image update wiped the Python packages
- Removed a leftover debug file from the package

## 1.1.3 - 2026-05-13
### Added
- Per-file selection checkboxes inside each duplicate group card with "Delete X selected" button for manual precise cleanup
- Stop button in the bulk-delete progress overlay to halt the operation between batches
- Conflict resolution modal (Rule 4): when the largest unprotected file is bigger than the largest protected file, the group is skipped and a resolution dialog is shown at the end

### Changed
- Rule 1 (all-unprotected groups): now keeps the LARGEST file and deletes the rest, instead of deleting all
- Rule 3 ("Delete all but one protected copy" opt-in): now keeps the single LARGEST protected file and deletes everything else
- Bulk delete now processes one group per HTTP request (batch size 1) to stay within proxy timeout limits
- Duplicate files are permanently deleted, bypassing the Nextcloud trash bin — prevents multi-minute copy-to-trash operations that caused timeouts for large video files

### Fixed
- Bulk delete no longer fails or times out on large video files: trash bin copy step is bypassed, enabling fast permanent deletion
- Cloudflare 524 timeout errors eliminated for large video group deletes
- HTTP 500 errors on video deletes caused by failed trash-bin move operations are resolved
- Bulk delete operation no longer aborts on a single failed batch; failures are logged and skipped gracefully


## 1.1.2 - 2026-05-11
### Added
- Hash cache: perceptual hashes are stored in the database after the first scan and reused on subsequent runs — only new or changed files are re-hashed, making re-scans of large libraries (400 GB+) dramatically faster
- BK-tree comparison: replaced the O(n²) pairwise hash comparison with an O(n log n) BK-tree nearest-neighbour search, reducing the grouping phase from hours to seconds for large libraries

### Fixed
- HEIC/HEIF photos (iPhone) now supported via pillow-heif — previously skipped silently
- Very large images (>89 MP) no longer crash the scanner (PIL decompression bomb limit raised to 300 MP)
- Scan completion notification now uses the internal container URL instead of the external Cloudflare domain, fixing broken notifications


## 1.1.1 - 2026-05-10
### Fixed
- Nextcloud 33 compatibility: replace removed OC_App::getAppPath() and OC::$server->getConfig() with supported NC33 APIs
- App now boots correctly on Nextcloud 33.x without crashing every request


## 1.1.0 - 2026-03-30
### Added
- Perceptual hash duplicate detection (dHash, pHash, wHash)
- Bulk delete with glob filter patterns
- Protection rules for folders
- Audit log with CSV export
- Inline image preview lightbox
- Scan progress polling

### Fixed
- Filter pattern correctly applied during bulk delete
- Group cleanup respects active filter
