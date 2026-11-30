TESTING
=======

What this add-on touches, what breaks quietly, and who has to check it.

## Surfaces

**Code event listeners** — three entry points, plus two declarations that are not.

| Event | Callback | Why |
|---|---|---|
| `app_setup` | `Listener::appSetup` | binds `sparkpostmail.api` (the SubContainer) and `sparkpostmail.log` |
| `app_admin_setup` | `Listener::appAdminSetup` | registers the `sparkpostmail.test` factory for the ACP test page |
| `mailer_transport_setup` | `Listener::mailerTransportSetup` | substitutes the SparkPost transport when SparkPost is the selected transport |
| `hampel_admin_api_redaction` | `Listener::adminApiRedaction` | declares which settings are secrets, so the rest can be reported. Returns an array and does nothing else; no add-on defines this event unless the Admin API is installed, in which case it is never fired |
| `hampel_admin_api_validate` | `Listener::adminApiValidate` | declares `sparkpost:validate`'s checks in `Check\HealthCheck`, so the Admin API can run them and return their outcomes. All but *Credentials* are marked safe to run over the API; that one calls SparkPost and is listed and skipped there |

**Class extensions** — seven, and all but one exist to mark mail transactional or not.

| Extended | Purpose |
|---|---|
| `XF\Mail\Mail` | swaps in `SparkPostEmail`; sets campaign id from the template name, user metadata, and the test-mode recipient rewrite |
| `XF\Mail\Mailer` | `applyMailDefaults` marks everything transactional, applies the tracking options |
| `XF\Job\UserEmail` | marks bulk user email non-transactional |
| `XF\Service\User\Welcome` | marks welcome email non-transactional |
| `XF\Admin\Controller\Tools` | adds the test page; marks What's New Digest's test digest non-transactional (execute order 100, above that add-on's 10) |
| `XF\Admin\Controller\Option` | adds the SparkPost branch to the email transport setup flow |
| `Hampel\WhatsNewDigest\Job\SendDigest` | marks digests non-transactional — only loads if that add-on is installed |

**Template modifications** — two, both on the email transport options UI:
`option_email_transport_setup` (adds the SparkPost choice) and
`option_template_advancedEmailTransport` (swaps in this add-on's display when SparkPost is selected).

**Other artifacts**: one option (`sparkpostmailMessageEventsBatchSize`) and its group; an admin
navigation entry under Checks & Tests; three cron entries (fetch, process, prune); one code event
(`sparkpostmail_non_transactional_stop_map`); four admin/email templates; six `sparkpost:*` CLI
commands; and the `xf_sparkpost_mail_message_event` table created by `Setup.php`.

## Fragile points

- **The API key does not live in its own option.** It is stored inside XenForo's core
  `emailTransport` option value, alongside the tracking and test-mode flags. Nothing but
  `Option\EmailTransport` should read that structure. A core change to how that option is stored
  breaks this add-on silently — mail keeps sending until the transport is re-selected.
- **Template modifications against core option templates.** These are the things that break on an
  XF upgrade without any error: the modification simply stops matching and the SparkPost choice
  disappears from the options page. One such modification had already died this way, targeting a
  template a later XF removed entirely.
- **Unsubscribe routing keys off the mail template name.** `XF\Mail\Mail::setTemplate` sets it as
  the SparkPost campaign id, and `MessageEventService::processUnsubscribe` prefix-matches that
  against a stop map. A new mail type whose template name is not in the map falls through to the
  catch-all, which stops **all** of that user's email of that class. Adding a mail type means
  checking the map.
- **The fetch watermark is in the simpleCache, not the database.** A cache flush silently resets
  it, and the next run reaches back eleven days. There is a sixty-second minimum window width
  because SparkPost rejects narrower ones.
- **Logging is a soft dependency.** The logger must never resolve to null — everything that logs
  passes the container value straight into `setLogger(LoggerInterface)`. Covered by a regression
  test now, because it shipped broken once.
- **The add-on's `vendor/` is mostly shadowed by XenForo's own.** XF's autoloader registers first,
  so any package XF also ships resolves to XF's copy regardless of what this lock says. Composer
  constraints here do not govern what actually runs. Check versions against XF's `src/vendor`
  before assuming an upgrade takes effect.
- **A `debug` log level writes recipient addresses to the log store**, and before
  `hampel/sparkpost` 1.1.1 it wrote every email body, subject and credential-bearing link as well.
  Fixed upstream on 2026-10-04, and records written before the fix are still in the store. A trial
  can now be scoped to one channel — `Hampel/Monolog` 5.x takes a per-channel level in `config.php`
  — which it could not when this add-on met the problem. See `CLAUDE.md`.
- **Building the mail transport must not resolve the logger.** They are on a cycle through
  Hampel/Monolog's email handler, and closing it recurses until the stack is exhausted. 5.0.0
  shipped exactly that. `Log\LazyLogger` keeps the resolution deferred; `TransportLoggerCycleTest`
  pins it. **Neither half of the cycle exists on a development install** — `monologSendEmail` is
  off by default and a dev board rarely selects SparkPost — so this is a class of defect the
  suite can only catch by simulating it, never by encountering it.
- **Dropping the last Composer package that declares a `files` autoload takes the site down on
  the *next* upgrade, not on the release that drops it.** `Setup::postUpgrade()` queues
  `XF\Job\FileCleanUp`, which deletes whatever the new release's `hashes.json` does not list —
  `vendor/composer/autoload_files.php` included. XenForo caches per add-on that the file exists and
  `require`s it unconditionally on every request, so once the job runs, every page fatals, `cmd.php`
  with them, and there is no CLI left to recover from. The upgrade itself looks clean; the damage
  lands when the queue drains, which on a customer's forum is after they have walked away.

  Not a present risk here — six production packages declare a `files` autoload, so a release would
  have to drop them all — but it has taken two other add-ons' sites down, so check it whenever a
  dependency is removed: if the new `hashes.json` omits that file, `postUpgrade()` must unlink it
  and rebuild the add-on cache in the same request, before queuing the job.
- **A failed `composer install` cannot fail the build.** XF's release builder discards the exit
  status of `build.json` exec steps, so a broken install produces a release zip with no `vendor/`
  at all. `Setup::checkRequirements()` is the only thing standing between that and the user.

## Automated

```bash
composer install                  # first time; vendor/ is gitignored
vendor/bin/phpunit                # the unit suite
composer analyse                  # PHPStan at max; checks the forum's generated stubs first
php cmd.php xf-dev:class-lint     # whole install, not add-on scoped - check the path on a failure
php cmd.php sparkpost:config      # settings and sources; prints no credential
php cmd.php sparkpost:validate    # the forum's own answer to "can this work"
```

**`sparkpost:validate` is the first thing to run on a forum you did not configure**, and the only
one of these that needs no checkout. It makes one authenticated read from SparkPost; `--unattended`
skips it. A warning exits 0 and `--strict` makes it 2; a failure is always 1.

The suite is a starter set, not full coverage — see `CLAUDE.md` for what it covers and what is
still missing. When adding to it, mutation-check each assertion: break the behaviour the test
names and confirm that test fails.

What the suite settles that used to need a person or a sandbox:

- **Both template modifications still apply.** `TransportOptionTemplateTest` reads the apply
  count, so a `find` that stops matching after a XenForo upgrade fails here instead of removing
  the SparkPost choice from the options page quietly. Checked by breaking a `find` and
  re-importing, which is what an upgrade does to it.
- **The campaign id and user metadata reach the message.** `MailMetadataTest` — the values the
  unsubscribe routing depends on, and the assertion that the add-on is wholly inert when another
  transport is selected.
- **Every `sparkpost:*` command loads.** `tests/Feature/CommandsTest.php`, which asserts the whole
  list. The runner walks `Cli/Command` and loads every file, so a command that cannot be constructed
  breaks `cmd.php` for every add-on on the forum, not just this one.
- **Which mail is transactional.** `TransactionalMarkingTest` drives XenForo's own mailer, welcome
  service and mass-email job and reads the flag off the sent message: transactional by default,
  non-transactional for the welcome and mass emails. Each case fails with its opt-out removed.
- **The admin flow.** `tests/Feature/AdminControllersTest.php` dispatches the routes as an
  administrator: choosing SparkPost returns the add-on's form and any other transport is left to
  core, saving writes the keys into core's `emailTransport` option and refuses a `GET`, and the
  Tools test page renders and requires the `option` permission. It acts as user id 0, so XenForo
  writes no admin log row, and the option save is a mocked repository.
- **Both halves of the Monolog soft dependency.** `LoggerFallbackTest` covers the add-on present
  and absent; the present half uses a fake container key rather than loading that add-on, which
  would collide with its vendored PHPUnit.
- **That a forum below the PHP floor is refused cleanly, and left alone.** Proven on 2026-10-14
  in a PHP 8.2 sandbox: 4.0.1 installs, the 5.0.2 upgrade is refused with exit 1 and
  `requires PHP 8.3.0+`, **nothing from the new zip is extracted**, `addon.json` stays at 4.0.1
  and the add-on keeps working. Worth redoing whenever the floor rises — and from a clean file
  state, because a reused instance makes this read the wrong way round: XenForo's uninstall
  removes database rows and not files, so files left by an earlier upgrade look exactly like
  files the refusal extracted.
- **Both self-check commands, including the failure path.** `tests/Feature/CommandsTest.php`
  asserts the exit contract in each combination, that `config` prints no credential and sends
  nothing, and that a key SparkPost rejects fails the run — reached offline by faking the
  untrusted HTTP path, so the `[fail]` row needs no real bad credential to prove.

**The suite also runs inside a sandbox** — `xenforo-addon-sandbox` mode 1, the working copy
mounted read-only — and that is worth doing, not just repeating the host run. The sandbox image is
Alpine, so its PHP is built against musl rather than glibc: on 2026-11-30 a test using
`GLOB_BRACE` passed on the host and errored there, because musl does not define it. Compare the
test and skip counts with the host run; they should match. Mode 1 installs from `_data/`, so run
`xf-addon:export` first if `_output/` has changed since the last build.

The modifications are also checkable against a XenForo release that is not installed, which is
how the declared floor gets covered rather than just the version in front of you: every product
zip carries its master templates at `upload/src/addons/<Product>/_data/templates.xml`. **Branch on
the modification's `action`** — a `preg_replace` `find` counted as a literal substring reports zero
matches on every version, which reads as a broken modification and is not one.

Also settled without a human, by script:

- Every `_output/class_extensions/*.json` `to_class` resolves to a file under the add-on.
- Every template modification's `find` still matches its core template — worth running after any
  XenForo upgrade, since nothing else reports it.
- Every option key referenced in code or templates exists in `_output/options/`. Expect false
  positives from the legacy option ids `Setup::upgrade()` reads directly for the pre-2.0
  migration, and from the admin navigation section id.
- The release zip contains no `CLAUDE*`, `TESTING.md`, `phpunit.xml`, `phpstan.neon`, `tests/`
  or dev dependencies, and *does* contain `vendor/`. Build it and unzip; do not read the exec lines and
  assume.

### The upgrade path, in a disposable sandbox

**A session can settle this, and it should on every release.** A `Setup.php` step that works on a
fresh install and fails upgrading from the previous version is the classic failure here, and no
amount of testing the working copy finds it.

**Upgrade from the last *published* version, not the last tag.** They are not the same — this
add-on was built and deployed at 4.0.0 without ever reaching the resource page — and the published
version is the range users actually traverse.

**The target must not be a development install.** `AddOnActionTrait::importAddOnData()` asks
`isAddOnOutputAvailable()` *before* it looks at the release's data, and when the answer is yes it
runs `xf-dev:import` against the working copy instead. The run takes a different code path from
the one a user gets, completes cleanly, and reports nothing — so a green result says nothing about
the upgrade having been tested. Any development install whose `src/addons/<Vendor>/<AddOn>`
**is** the git working copy is that target, which is the normal arrangement wherever the add-on is
developed — so the install you have been testing in all along is the one that cannot do this.

**A throwaway XenForo in Docker avoids the problem entirely** — `xenforo-addon-sandbox` mode 3.
The add-on arrives only as zips, so the install has no `_output/` and takes the real path
regardless of how development mode is configured. Install the last published release from
the archive of earlier release zips, then upgrade from the zip just built. Under six
minutes end to end.

```bash
# <published>: the version on the resource page; <new>: the zip just built
xf-cli xf:addon-install /releases/Hampel-SparkPostMail/Hampel-SparkPostMail-<published>.zip
xf-cli xf:addon-upgrade /var/www/html/_testzips/Hampel-SparkPostMail-<new>.zip
```

What to check, and in this order:

- **`Importing add-on data` in the output.** That single line is the whole difference between the
  user's path and the `xf-dev:import` shortcut. An `xf-dev:import` invocation means the run proved
  nothing.
- **The database synchronised.** It does, correctly — phrases, options, class extensions,
  listeners, cron entries and template modifications all match the working copy afterwards.
  `SELECT ... FROM xf_template_modification_log` is the cheapest check that the two modifications
  still match their core templates, and it is stronger than grepping the template source.
- **The filesystem did not, because an upgrade removes nothing.** XenForo's extractor writes the
  new zip's entries and never deletes, so every file the new version dropped is still there while
  a fresh install is clean. Verified on 4.0.1 → 5.0.0: `Api/SparkPostApi.php`, the four
  `Exception/*` classes and `vendor/hampel/symfonymailer-sparkpost` all survived. Inert that time
  — `xf-dev:class-lint` exited 0 — but inert is a property of that upgrade, not of upgrades. Lint
  the *upgraded install* rather than trusting the zip, since the zip is correct and the disk is
  not.
- **The error log and the pages.** `xf_error_log` empty, front page and `admin.php` both 200.

If no sandbox is available, say so rather than reporting the path as untested-but-fine, and fall
back to reading `Setup.php` for `upgrade*()` steps gated between the last published version and
this one. `Setup::upgrade()` gates its only step on `version_id < 2000000`, so nothing fires on any
path a current user takes.

## Needs a human

- **The email transport options page, as a person sees it.** Whether the SparkPost choice and its
  form read correctly. That both modifications apply, that choosing SparkPost reaches the form and
  that saving writes the option are all in `Automated` now; what is left is how it looks.
- **A real send through the ACP test page** (Checks & Tests → Test SparkPost Mail), against a live
  SparkPost account. Nothing offline proves the API key, the sending domain, or that a message
  actually leaves. Check both transactional and non-transactional, since they take different
  paths.
- **A What's New Digest sent with SparkPost selected**, on a forum running that add-on. The suite
  proves the default, mass email and welcome email are marked correctly
  (`TransactionalMarkingTest`), but it loads this add-on alone and cannot reach the
  `SendDigest` opt-out. Check that the digest reaches SparkPost with `transactional` false.
- **A failing send**, to confirm the error surfaces readably. SparkPost's own message and error
  code should appear in the dedicated fields, not just as raw JSON inside the generic error.
- **Bounce processing end to end.** Send to a SparkPost sink address that generates a bounce,
  then run the fetch and process commands and confirm the user's email state changed and the row
  landed in the email bounce log. Test mode rewrites recipients to a sink domain, which is the
  cheap way to generate events without hurting a real address.
- **The server error log** after exercising any of the above. A deprecation notice a user would
  see is a defect.
- **A live board that runs Hampel/Monolog with log-by-email enabled.** That combination is what
  5.0.0 broke, and no local install has it: this is the configuration with the least real-world
  evidence behind it, exactly as an install without Monolog was before 4.0.1 was published.
- **A generation failure arriving through a real fetch.** The suite drives the event shape from a
  captured payload; nothing local has seen one come back from the API and land in the bounce log
  as `ignore` with its warning logged. With 5.1.1 escaping in place, provoking one means sending
  unescaped content from outside the add-on.
