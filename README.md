# Tedbow Drupal Core Development Console Command

## Purpose
This Symfony console is intended run checks on Drupal core development to make developing easier.


## Instructions
1. `composer install`
2. add `do.php` to your PATH
3. To enforce checks before `git push` see `pre-push.php`.

## Current commands
* issue:info : Get basic issue info
* issue:branch : Creates branch based off a patch for an issue
* run:checks : Runs all checkers
* git:push : Runs checkers before pushing
* newcode : Composer reinstall and install drush. Leaves git clean.
* git:name-status : Shows diff against patch branch or since merge request started.
* git:rm_branch : Remove current branch
* xdebug : Checks xdebug status
* patch:create : Creates a patch and optionally an interdiff for an issue
* issue:followers : Show issue followers
* sel-server : Starts the SeleniumServer for JS tests
* issue:diffs : Applies interdiffs for a patch issue
* checker:nits : Checks for common nits defined in error_patterns.yml
* checker:phpcs : Runs PHPCS and optionally phpcbf
* checker:cspell : Runs cspell
* checker:phpunit : Runs phpunit test for changed tests. All unit tests for changed modules
* checker:core : Runs commit-code-check.sh

## Dev sites (`site:*`)

Sites live under `sites_dir` (settings.yml, default `~/sites`) and are served by
Valet as `<folder>.test`. Every site built by these commands carries a
`.site-meta.json` (project, branch, issue URL, MR, template, Drupal version) so
tooling can identify it without parsing folder names.

* `site:setup <dir> [--issue-url=URL|--branch=B] [--project=canvas]` — full build:
  shallow core clone at the version the module's CI targets, composer install,
  module clone, dev deps, drush si (sqlite), `core/phpunit.xml`, npm build.
  Slow (minutes, ~1 GB). Use it for templates and unusual setups.
* `site:template build|list|refresh` — templates are ordinary sites built by
  `site:setup` into `_templates/<project>-<branch>` (e.g. `_templates/canvas-1.x`).
  `refresh` pulls the module branch, redoes composer/npm only if those files
  changed, and reinstalls. Existing clones are never touched. A core version
  bump means building a new template.
* `site:clone <dir> [--issue-url=URL|--branch=B] [--template=NAME] [--no-install]` —
  the fast path: `cp -c -R` APFS-clones the matching template (real, independent
  files; data blocks shared copy-on-write, so a clone costs only what changes),
  checks out the MR branch from the issue fork, reruns composer/npm only if the
  branch touched them, rewrites `core/phpunit.xml` and the PhpStorm `.iml` for
  the new name, and runs a fresh `drush si`. `--no-install` keeps the template's
  database (`drush cr` only) for "reproduce on HEAD" sites. If the template is
  missing it offers to build it.
* `site:sync [<dir>] [--check] [--all] [--install-hooks]` — `site:setup` and
  `site:clone` install the module's `require-dev` once; a later pull, merge or
  rebase that changes the module's `composer.json` leaves the site on the old
  packages (symptom: PHPStan cannot boot). `site:sync` compares each module
  `require-dev` constraint with the site root `composer.json` and, when they
  differ, reruns the same dev dependency install as `site:clone`. Without
  `<dir>` it uses the site the current directory is in. `--check` only reports
  (exit 1 on drift); `--all --check` reports every site and template. `--all`
  never runs composer.

  Warn-only git hooks tell you when to run it: `site:setup`, `site:clone`,
  `site:template refresh` and `site:sync` symlink `hooks/site-deps-check` as
  `post-merge`, `post-checkout` and `post-rewrite` in the module's
  `.git/hooks`. The hook prints the drifted packages and the `site:sync`
  command; it never blocks git and never installs. APFS clones keep the
  links, so a template passes them on. `site:sync --all --install-hooks` adds
  them to sites built before the hooks existed. The links hold the absolute
  path of this repository: rerun that command if the repository moves.
* `site:gc [--format=md|json] [--only F]... [--delete F]...` — report for every
  site: its issue(s) (from meta, the folder name and the checked-out branch),
  open/closed state (GitLab first for drupalcode projects, then drupal.org),
  and local-only work (commits on no remote, stashes, dirty files). Verdicts:
  `delete-safe`, `closed-has-local-work`, `open`, `unknown`. `--delete` only
  removes folders whose verdict is `delete-safe`, after confirmation.

Measured on canvas-1.x (172k files, 1.6 GB of them in `node_modules`): the
`cp -c` step takes ~45 s (APFS clones per file, so file count dominates), a
`--no-install` clone of HEAD is ready in ~55 s / ~70 MB of new disk, and an MR
clone with a fresh install is ~75 s. When the MR's `package-lock.json` differs
from the template a delta `npm install` adds ~15 s and whatever the changed
packages weigh (~700 MB for a branch far behind 1.x, near zero for a fresh
branch); `site:template refresh` keeps that delta small.

### Drupal core sites

When the project is `drupal` (from `--project=drupal` or a core issue URL),
`site:template` and `site:clone` treat core itself as the project:

```
do.php site:template build --project=drupal --branch=main   # once, ~1 minute
do.php site:clone 3641952-security-coverage --issue-url=https://www.drupal.org/project/drupal/issues/3641952
```

* The site directory is the git checkout: a full (never shallow) clone of the
  core branch, with the MR branch checked out in the site root. There is no
  `modules/contrib/<project>` clone, no Drush and no npm build.
* Every CLI step runs under the PHP binary in settings.yml `core_php`
  (default `/opt/homebrew/opt/php@8.5/bin/php`): core `main` needs PHP >= 8.5.
* The directory name gets the settings.yml `core_site_prefix` (default
  `core-`) if it lacks it. The web server must route `core-*.test` to a PHP-FPM
  pool of the same PHP version; other sites keep the default PHP.
* Drupal is installed on sqlite with core's own CLI (`vendor/bin/dr install`,
  or `core/scripts/drupal install` before `dr` existed), as `admin` / `admin`.
  The login link comes from `dr user:login`.
* `vendor/` is reinstalled only when `composer.json`, `composer.lock` or
  `core/composer.json` differ from the template.
* Build output is listed in `.git/info/exclude`, so `git status` stays clean.
* `.site-meta.json` gets `core_site: true`, `repo_dir: "."`, `php` (the binary
  to use for composer, phpunit and `dr`) and `cli`. Read these instead of
  assuming the contrib layout.
* `site:sync` has nothing to do for a core site and says so; `site:gc` works
  unchanged because it already inspects the site root repository.
