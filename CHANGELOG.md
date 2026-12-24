# Changelog - subticket-manager

All notable changes to this plugin will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- `SECURITY.md` describes how to report a vulnerability privately (#28)

### Changed
- The options for maximum depth, maximum children, open parents and nested subtickets take effect when an agent links or creates a subticket (#6)
- Five options that never had an effect are gone: auto-close parent, notify on auto-close, cascade hold, cascade assignment, show subtickets in queue (#6)
- Installations where the options were never set get the defaults (3 levels, 50 subtickets, parent must be open, nesting allowed). osTicket had stored them as empty and off
- osTicket refuses to install the plugin on versions before 1.18
- The README covers requirements and installation only, everything else is in the online documentation (#29)

### Deprecated
- Nothing yet

### Removed
- The unused `create` action of `scp/ajax-subticket.php`, which failed if the parent ticket had a due date (#33)
- The method `SubticketPlugin::getPluginUrl()`, the scripts are no longer loaded from the plugin folder
- The return value of `SubticketPlugin::onTicketView()`, which only prints the panel, and the methods `ConfigCache::resetInstance()` and `SubticketPluginConfig::translate()`. The plugin itself did not use them (#26, #27)

### Fixed
- Deleting the plugin or its instance in the admin panel removes its files from `scp/`, and with "Remove Data on Uninstall" also its tables, column and indexes. Before, everything stayed. Links between tickets are kept in any case. If the web server cannot delete some of the files, osTicket's system log names them (#42)
- `scp/ajax-subticket.php` and `scp/subtickets.php` answer with HTTP status 403 while the plugin or its instance is disabled. If you update while the plugin is disabled, this applies once it has been enabled again (#42)
- The plugin works with any table prefix, not only `ost_` (#21)
- The queue indicator script no longer precedes the doctype, so osTicket's dialogs open in the visible area again (#17)
- `composer.json` names the license of the plugin, GPL-2.0-or-later (#8)
- The statements that remove the plugin data are valid on MySQL as well, not only on MariaDB
- `scp/apps.php` is no longer deployed. Nothing links to it, an existing copy can be deleted
- The queue indicator script waits for jQuery instead of failing if it loads first
- The overview page is in English like the rest of the plugin
- Printing a ticket sends a valid PDF again
- The client portal no longer loads the queue indicator script
- Links that would close a loop are refused in ticket chains of any length (#19)
- The panel buttons and queue icons work on a default Apache setup. Both scripts are now deployed to `scp/` and loaded from there, so the web server needs write access to `scp/`. If you copy the files by hand, also copy `js/subticket-panel.js` to `scp/subticket-panel.js` and `js/queue-indicator.js` to `scp/subticket-queue-indicator.js` (#14)
- Changed plugin files are deployed to `scp/` even if the version stays the same, for example after `git pull`
- When the request limit is reached, `scp/ajax-subticket.php` answers with HTTP status 429 and an empty `data` field, and the panel shows the reason (#22)
- Tickets merged into another one can no longer be unlinked. Their messages are stored in the parent ticket, so they were left empty and without a connection to it (#16)
- Merged tickets can no longer be linked to another ticket, neither as subticket nor as parent. This includes tickets that were unlinked from a merge earlier. Their messages are still in the original parent. To restore the connection, set `ticket_pid` of the ticket to the original parent in the database. Its ID is stored as `ticket_id` in the column `extra` of the ticket's row in the `thread` table (`object_type` `C`) (#31)
- `linkTicket()` and `unlinkTicket()` return `false` for merged tickets, also when another plugin calls them (#16, #31)
- Only the ticket created from the Create Subticket form is linked. An abandoned form no longer links the next ticket, and several forms can be open at the same time (#18)

### Security
- Nothing yet

## [2.1.1] - 2026-12-23

### Changed
- Both queue indicators (script and queue column) count only subtickets the agent sees in osTicket's ticket lists
- The queue indicator request has the rate limit of the other actions
- Subtickets created through the `create` action of `scp/ajax-subticket.php` store the IP address osTicket determined for the request

### Removed
- The `version` action of `scp/ajax-subticket.php`

### Fixed
- Parent tickets are found by numbers with leading zeros or letters (#20)
- Browsers load the panel script again after an update

## [2.1.0] - 2026-12-23

### Changed
- Link, unlink and auto-link require the role permission `ticket.link`, creating subtickets also requires `ticket.create`
- Administrators follow the same department rules as in osTicket itself

### Fixed
- Agents without administrator rights can link and unlink tickets again (#15)
- Leaving the subticket form no longer links the next new ticket to the earlier parent

### Security
- Use osTicket's own access rules for all ticket relationships

## [2.0.3] - 2026-05-26

### Changed
- add git workflow files to .gitignore
- untrack .phpunit.result.cache (already in .gitignore)

### Fixed
- resolve plugin directory dynamically instead of hardcoded path (#4)

## [2.0.2] - 2026-02-03

### Changed
- added test file to .gitignore
- add @disregard annotation and return type for IDE compatibility

### Fixed
- accept null changes from Signal::send() in model.updated handler

## [2.0.1] - 2025-12-16

### Fixed
- prevent duplicate event handlers and double AJAX requests
- allow admin users to bypass department access check
- support alphanumeric ticket numbers in parent linking

## [2.0.0] - 2025-12-16

### Changed
- improve vendor section documentation in .releaseinclude
- extract God Class into PSR-4 service architecture
- improve code quality and security

### Fixed
- remove debug logging calls causing production errors

## [1.0.2] - 2025-11-08

### Changed
- Remove console logs and reduce production log noise

## [1.0.1] - 2025-11-06

### Changed
- Add build artifacts to .gitignore

### Fixed
- Load queue indicators on all queue pages, not just tickets.php

## [1.0.0] - 2025-11-06

### Changed
- Add FAQ page reference and fix GitHub links
- Add GitHub Actions workflow for PHP testing
- Initial repository setup for Subticket Manager Plugin

### Fixed
- Update SQL query assertion to match actual implementation
- Update phpunit.xml.dist to match actual project structure
- Lock doctrine/instantiator to 1.x for PHP 7.4/8.0 support
- Make annotate() method static in QueueColumnAnnotation mock
- Add QueueColumnAnnotation mock for PHPUnit tests
- Add missing Queue mock for PHPUnit tests

[2.0.3]: https://github.com/markus-michalski/osticket-subticket-manager/releases/tag/v2.0.3
[Unreleased]: https://github.com/markus-michalski/osticket-subticket-manager/compare/v2.1.1...HEAD
[2.1.0]: https://github.com/markus-michalski/osticket-subticket-manager/releases/tag/v2.1.0
[2.1.1]: https://github.com/markus-michalski/osticket-subticket-manager/releases/tag/v2.1.1
