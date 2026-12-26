# Advanced Search Plugin for Roundcube

[![Packagist Downloads](https://img.shields.io/packagist/dt/texxasrulez/advanced_search?style=plastic&logo=packagist&logoColor=white&label=Downloads&labelColor=blue&color=gold)](https://packagist.org/packages/texxasrulez/advanced_search)
[![Packagist Version](https://img.shields.io/packagist/v/texxasrulez/advanced_search?style=plastic&logo=packagist&logoColor=white&label=Version&labelColor=blue&color=limegreen)](https://packagist.org/packages/texxasrulez/advanced_search)
[![Github License](https://img.shields.io/github/license/texxasrulez/advanced_search?style=plastic&logo=github&label=License&labelColor=blue&color=coral)](https://github.com/texxasrulez/advanced_search/LICENSE)
[![GitHub Stars](https://img.shields.io/github/stars/texxasrulez/advanced_search?style=plastic&logo=github&label=Stars&labelColor=blue&color=deepskyblue)](https://github.com/texxasrulez/advanced_search/stargazers)
[![GitHub Issues](https://img.shields.io/github/issues/texxasrulez/advanced_search?style=plastic&logo=github&label=Issues&labelColor=blue&color=aqua)](https://github.com/texxasrulez/advanced_search/issues)
[![GitHub Contributors](https://img.shields.io/github/contributors/texxasrulez/advanced_search?style=plastic&logo=github&logoColor=white&label=Contributors&labelColor=blue&color=orchid)](https://github.com/texxasrulez/advanced_search/graphs/contributors)
[![GitHub Forks](https://img.shields.io/github/forks/texxasrulez/advanced_search?style=plastic&logo=github&logoColor=white&label=Forks&labelColor=blue&color=darkorange)](https://github.com/texxasrulez/advanced_search/forks)
[![Donate Paypal](https://img.shields.io/badge/Paypal-Money_Please!-blue.svg?style=plastic&labelColor=blue&color=forestgreen&logo=paypal)](https://www.paypal.me/texxasrulez)

## Installation Instructions

### Composer
In the root of your Roundcube directory, run `composer require texxasrulez/advanced_search` to install the plugin.

### FTP
Download latest release from Github and upload via FTP to /roundcube_root/plugins/advanced_search.  
Add to Roundcube main config.inc.php in plugin array  

### GIT
* Clone the GitHub repository to 'advanced_search':

 >     git clone https://github.com/texxasrulez/advanced_search.git advanced_search

* Change to the 'stable' branch:

 >     cd advanced_search
 >     git checkout -b stable origin/stable

## Install

* Place the 'advanced_search' plugin folder into the plugins directory of Roundcube.
* If using git and not wanting all the '.git' repository data in your live webmail:

 >     cd advanced_search
 >     git archive --format=tar --prefix=advanced_search/ stable | tar -x -C /path/to/roundcube/plugins/

  This will give you a git-free copy of the stable branch.
* Add advanced_search to $rcmail_config['plugins'] in your Roundcube config

* To override defaults, copy `config.inc.php.dist` to `config.inc.php` and modify it.

## Configuration

* Configure the available search criteria and the default Roundcube menu for the search button in `config.inc.php`.
* The `LARGER` and `SMALLER` criteria accept bytes or sizes such as `1 KB`, `1.5 MB` and `2 GB`.
* Folder headers and the folder column can be enabled independently in Settings → Advanced Search.

:moneybag: **Donations** :moneybag:

If you use this plugin and would like to show your appreciation by buying me a cup of coffee, I surely would appreciate it. A regular cup of Joe is sufficient, but a Starbucks Coffee would be better ... \
Zelle (Zelle is integrated within many major banks Mobile Apps by default) - Just send to texxasrulez at yahoo dot com \
No Zelle in your banks mobile app, no problem, just click [Paypal](https://paypal.me/texxasrulez?locale.x=en_US) and I can make a Starbucks run ...

I forked this long since updated plugin that I personally love and will try to keep it alive.

Thanks and enjoy!

## Credits

* Wilwert Claude
* Ludovicy Steve
* Moules Chris
* [Global Media Systems](http://www.gms.lu)
* Gene Hawkins

## Versioning
- The current source version is `3.7.1`, defined by `advanced_search::PLUGIN_VERSION` in `advanced_search.php`.
- `advanced_search::info()` exposes the plugin metadata array used for self-identification.
- Development builds may use a `+dev` suffix; release builds use a clean version without a suffix.

For a release bump:
1. Update `advanced_search::PLUGIN_VERSION` and the PHP/JavaScript docblock versions.
2. Update `CHANGELOG.md`.
3. Create the matching release tag after verification.

## Tests

- `php tests/advanced_search_test.php` runs the standalone PHP regressions (no Roundcube installation or IMAP server is required).
- `npm install --prefix tests && npm test --prefix tests` runs the JavaScript/jQuery UI regressions (Node.js 20.19.x, 22.12+ in the 22.x line, or 24+).
- GitHub Actions runs the PHP regressions and syntax checks on PHP 7.4 and 8.2, and the JavaScript regressions on Node.js 22, for pull requests and pushes to `master`.

The standalone tests use mocks for Roundcube and IMAP. See [AUDIT.md](AUDIT.md) for the disposable live Roundcube/IMAP and Chromium audit, screenshots, security findings and remaining staging limits.

