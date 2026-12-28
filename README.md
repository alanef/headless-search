# Headless Search

Semantic search for headless WordPress sites, using OpenAI embeddings and the REST API.

- **What it does and how to use it:** [headless-search/readme.txt](headless-search/readme.txt)
- **What changed:** [headless-search/changelog.txt](headless-search/changelog.txt)
- **Download:** the zip attached to the [latest release](https://github.com/alanef/headless-search/releases/latest).
  Install it from Plugins > Add New > Upload Plugin.

You need your own OpenAI API key.

<!-- tooling:start (managed by wordpress-plugin-boilerplate/tooling - do not edit by hand) -->
## Development

This repository uses the standard Fullworks free-plugin tooling, documented in
[wordpress-plugin-boilerplate](https://github.com/alanef/wordpress-plugin-boilerplate/blob/main/CLAUDE.md).

[![Plugin Check](https://github.com/alanef/headless-search/actions/workflows/checks.yml/badge.svg)](https://github.com/alanef/headless-search/actions/workflows/checks.yml)

```
headless-search/                     # repository root: development tooling
├── .github/workflows/             # checks.yml on push/PR, release.yml on tag
├── tests/                         # PHPUnit suite, run inside wp-env
├── .wp-env.json                   # dev :8760, tests :8761
├── composer.json                  # dev dependencies and quality scripts
├── package.json                   # wp-env and test scripts
├── phpunit.xml.dist / run-tests.sh
└── headless-search/                # the plugin (shipped as-is via .distignore)
```

```bash
composer install && npm install        # dev tools
npm run start                          # http://localhost:8760  (admin / password)
composer run check                     # PHPCompatibility + security sniffs
npm test                               # PHPUnit in the wp-env tests container
composer run build                     # zipped/headless-search-free.zip
```

Changes go in `headless-search/changelog.txt` under `= Unreleased =`. Releases run through
`/tk-release X.Y.Z` then `/tk-deploy live` (see CLAUDE.md): the tag makes CI build the zip,
create the GitHub release and deploy wherever the readme `Type:` says.
<!-- tooling:end -->
