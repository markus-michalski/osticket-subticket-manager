# Subticket Manager Plugin for osTicket

[![CI](https://github.com/markus-michalski/osticket-subticket-manager/actions/workflows/ci.yml/badge.svg)](https://github.com/markus-michalski/osticket-subticket-manager/actions/workflows/ci.yml)

Adds a panel to the ticket view of the Staff Control Panel for linking, unlinking and creating subtickets, an icon for parent tickets in the queue and an overview page, without changing core files.

**Documentation:** [English](https://faq.markus-michalski.net/en/osticket/subticket-manager) | [Deutsch](https://faq.markus-michalski.net/de/osticket/subticket-manager)

## Requirements

- osTicket 1.18–1.18.5
- PHP 7.4–8.5, within the range your osTicket version supports
- MariaDB 10.3 or newer, or MySQL 5.7 or newer
- Write access for the web server to osTicket's `scp/` directory

## Installation

Install the plugin files from the release ZIP or with Git.

**ZIP:** Download the latest release ZIP from the [releases page](https://github.com/markus-michalski/osticket-subticket-manager/releases) and extract it into `include/plugins/` (this creates the folder `subticket-manager/`).

**Git:**

```bash
cd /path/to/osticket/include/plugins
git clone https://github.com/markus-michalski/osticket-subticket-manager.git subticket-manager
cd subticket-manager
composer install --no-dev
```

Composer creates the autoloader the plugin needs; the release ZIP already contains it.

Then set up the plugin in osTicket:

1. Go to **Admin Panel > Manage > Plugins** and click **Add New Plugin**
2. Click **Install** next to **Subticket Manager**
3. Back in the plugin list, select **Subticket Manager** and choose **More > Enable**

Settings and usage are described in the [documentation](https://faq.markus-michalski.net/en/osticket/subticket-manager).

## Support

Please report problems in the [GitHub issues](https://github.com/markus-michalski/osticket-subticket-manager/issues), and vulnerabilities as described in the [security policy](https://github.com/markus-michalski/osticket-subticket-manager/security/policy).

## License

Copyright (C) 2025 Markus Michalski. GPL-2.0-or-later, see [LICENSE](LICENSE). Changes are listed in the [CHANGELOG](CHANGELOG.md).
