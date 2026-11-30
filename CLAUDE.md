# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

Read the install root's `AGENTS.md` first for the install-wide conventions (the `_output`/`_data`
boundary, `cmd.php` signatures, per-add-on git and Composer layout). This file covers only what is
specific to **Hampel/SparkPostMail**.

## Commands

Run these from the add-on directory; `cmd.php` resolves the install from its own path, not from
the working directory, so `php <install>/cmd.php` works unchanged from here.

```bash
php cmd.php sparkpost:fetch-message-events      # queue + run FetchMessageEventsJob
php cmd.php sparkpost:process-message-events    # queue + run ProcessMessageEventsJob
php cmd.php sparkpost:prune-message-events -d 7 # delete processed events older than N days (default 28)
php cmd.php sparkpost:reset-message-events      # clear the simpleCache watermark (see below)

php cmd.php sparkpost:config                    # settings and their sources; prints no credential
php cmd.php sparkpost:validate                  # prove the forum can do what config says
php cmd.php sparkpost:validate --unattended     # skip the one live API call
php cmd.php sparkpost:validate --strict         # exit 2 on warnings rather than 0

php cmd.php xf-dev:import --addon=Hampel/SparkPostMail   # _output/ -> database, after editing _output
php cmd.php xf-addon:export Hampel/SparkPostMail         # database -> _output/
php cmd.php xf-addon:build-release Hampel/SparkPostMail  # runs build.json, writes _releases/ (see below)
```

**A build overwrites `_releases/<addon>-<version>.zip` with no warning.** The filename comes from
`addon.json`'s version string and `ReleaseBuilderService::finalizeRelease()` renames over the
destination without checking, so a test build on a branch still carrying the last released version
string destroys that release's artifact. Bump to an alpha at the start of a development cycle — see
the `xenforo-addon-release` skill — or move `_releases/` aside before building.

Add `-v` / `-vv` / `-vvv` to the `sparkpost:*` commands — `Traits/OutputTrait` maps PSR-3 levels onto
Symfony verbosity, so `info` output only appears at `-v` and `debug` at `-vvv`.

```bash
composer install          # first time; vendor/ is gitignored
vendor/bin/phpunit        # whole suite
vendor/bin/phpunit --filter MessageEventWindowTest
composer analyse          # PHPStan at max, through hampel/xenforo-phpstan
```

**PHPStan runs at `max` with no baseline, and every ignore in `phpstan.neon` is scoped and says
why.** Reached on 2026-11-30. `composer analyse` runs `xenforo-phpstan generate --check` first, so
it fails loudly when the forum's shared stubs are stale; regenerating them is the forum's business,
not this add-on's. The configuration reads `_output/option_hint.php`, which XenForo writes only in
development mode, so it runs on a development install and nowhere else.

**Types in the add-on's own classes are docblocks, not native declarations, and that is
deliberate.** The service, the repository, the jobs and the class extensions are meant to be
extended - `stopAllNonTransactional()` says so - and a native return or property type added here is
a fatal declaration error in any subclass that does not repeat it. `log()` stays untyped for the
psr/log reason under *The mail transport must never resolve the logger*. Tests, which nothing
extends, use native types freely. Values that arrive untyped - container entries, core's options,
decoded SparkPost payloads - are narrowed where they enter: `EmailBounce\Payload` reads every
payload field, and the container lookups carry the inline `@var` XenForo itself uses.

**The 3.x suite is gone.** It was written against the `sparkpost/sparkpost` implementation and
every one of its tests referenced classes the 4.0 rewrite deleted, so it was removed rather than
repaired. What replaced it covers the seams with a history of defects — the API date/URI helpers
(the 2.1.1 paging-prefix fix), the fetch window (the 2.1.4 minimum-width fix), the cron
enable-guards, the Monolog-absent logger fallback, bounce classification and fetch paging.

`MessageEventService` is covered end to end — message-type dispatch, bounce classification, the
campaign-prefix unsubscribe routing and both of its fallbacks, and the batch loop — and
`ProcessMessageEventsJob`'s sizing is covered around it.

**Test the add-on's side of a core call, not the core call.** `calculateOptimalBatch()` is
`XF\Job\AbstractJob`'s, so `ProcessBatchSizingTest` asserts the arguments and what is done with
the answer — the default batch of 100, the 1000 ceiling passed at the call site, the counters,
completing rather than resuming on an empty batch — and never the formula. Pinning core's
arithmetic would break this suite on an XF upgrade for something that is not the add-on's
behaviour.

**`phpunit/phpunit` is pinned `^12.0` here, and the pin reaches other add-ons.** This add-on
declares `composer_autoload` and vendors PHPUnit as a dev dependency, so booting the app registers
its PHPUnit onto XenForo's class loader for *every* add-on's test run — leaving the version to the
test framework's range lets a `composer update` move a sibling's suite into a collision. **Use
`#[DataProvider]`, never the `@dataProvider` annotation**: PHPUnit 12 removed metadata in doc
comments entirely.

`tests/Feature/ExampleTest.php` is not decoration, and a `.gitkeep` is not a substitute for it.
`phpunit.xml` declares a Feature suite and git does not track empty directories, so with nothing
committed there a clean clone aborts with `Test directory not found` (exit 2) and runs nothing. A
`.gitkeep` fixes the abort and leaves the suite collecting nothing — green, and testing nothing —
so a placeholder test is what the directory needs.

**Read a PHPUnit exit code unpiped.** `phpunit | tail; echo $?` reports *tail's* status, which is
0 whatever PHPUnit did — that mismeasurement turned an abort into an apparent silent pass in this
add-on's own trial report. `phpunit >/dev/null; echo $?` is the check.

Four things that cost time here, worth knowing before adding tests:

- **`mockRepository()` needs the XF short name, not the class name.** `getRepository()` normalises
  its argument (`classToString`, then strip the trailing `Repository`), so `MessageEventRepository::class`
  is stored under a key the lookup never asks for and the mock silently does not apply. Use
  `'Hampel\SparkPostMail:MessageEvent'`, or avoid the problem — `MessageEventWindowTest` seeds
  `fakesSimpleCache()` instead, which exercises the real repository as a bonus.
- **`mockDatabase()` rebuilds the entity manager and discards repository mocks.** Anything
  registered by `mockRepository()` before it is silently dropped and the real repository runs, so
  mock the database first. **The `fetchAll`-must-return-an-array half no longer applies.** It was
  there because rebuilding the entity manager re-ran the `$addonsToLoad` listener query through the
  mock; test framework 5.0 resolves the extension while booting instead. Measured on 5.25.0 —
  `ProcessEventsLoopTest` passes with its `fetchAll` returning null.
- **`mockService()` replaces the container's whole `service` factory**, so every later
  `app()->service()` call returns a mock — resolve the service under test before calling it. Give
  it the full class name after the colon (`Hampel\SparkPostMail:MessageEventService`): the short
  form resolves to `Service\MessageEvent`, which does not exist, and Mockery mocks a missing class
  without complaining, so the double is simply untyped.
- **`Entity::save()` is `final`**, so an entity double cannot intercept it. Tests that need a save
  to happen use real entities with the database mocked out, and set the primary key with
  `setTrusted()` — assigning it normally sends the entity to the finder for a uniqueness check.
- **Mutation-check anything you add.** Every assertion here was confirmed to fail when the
  behaviour it names is removed.
- **The suite's default logger accepts anything, and Monolog does not.** With no Monolog the
  binding falls back to `NullLogger`, so a `log()` call with its arguments in the wrong order
  passes every test and throws on every forum that runs `Hampel/Monolog`. That is how the fetch
  job's rate-limit backoff was dead up to 5.1.1. Where a log call sits on the path under test, swap
  `sparkpostmail.log` for `Tests\Fixture\StrictLogger`, which refuses an undefined level or a
  non-string message as Monolog does — `FetchRateLimitTest` is the shape.

### The self-check pair, and why the prefix is `sparkpost:`

`xenforo-addon-validate` is the authority; what is specific here is the decision and one
deviation.

**The add-on earns the pair on all three of that skill's questions.** The API key is opaque and
is a member of somebody else's option, so no screen shows whether SparkPost is configured without
opening the transport form. The whole message-event pipeline runs unattended under three cron
entries. And `config` reports state from four places that are never on one screen together: the
options page, `config.php`, the simpleCache watermark and the container.

**The prefix is `sparkpost:`, not the add-on's title in kebab case.** That skill derives the
prefix from the title, which here would give `spark-post-mail-transport:`. The four message-event
commands have been `sparkpost:*` since 4.0.0, and one add-on answering to two prefixes is worse
than one prefix that is not derived from the title. `php cmd.php list | grep validate` still finds
it, which is what the naming rule exists for.

**`Cli/RendersReport.php` is a copy of `Hampel/Monolog`'s with the namespace changed and nothing
else** — verified by diffing below the namespace line. Do not improve it here: fix Monolog's and
take it again. The trait needs PHP 7.4 for a typed property; this add-on declares 8.3, so the
floor is already clear of it.

`errorLogPrefix()` returns `SparkPostMail: `, and every `\XF::logError()` or `logException()`
added later must start with it — `Hampel/EventLogging` mirrors the error log into a log channel
and skips rows by that prefix, so an unprefixed row about a logging failure is alerted on through
the handler that just failed.

**The checks live in `Check\HealthCheck`, and the command only renders them**, because the Admin
API runs the same checks over HTTP: `Listener::adminApiValidate()` declares them on
`hampel_admin_api_validate`, and the endpoint returns outcomes only, never a row's text. Every
check is marked `api` except `credentials()`, the one call that leaves the machine, which the
command skips under `--unattended` and the endpoint lists as skipped. A check added to the class
must be declared and rendered too; `ValidateDeclarationTest` fails until it is.

## Architecture

### Two things bolted onto XenForo's mail stack

**1. The transport.** `Listener::mailerTransportSetup` answers the `mailer_transport_setup` code event
and swaps in `SparkPostTransport` (from `hampel/sparkpost-transport`) whenever
`Option\EmailTransport::isSparkPostEnabled()`. Every extension in `XF/` guards on that same static —
the add-on must be inert when another transport is selected.

**2. The message-event pipeline**, which is how bounces and unsubscribes get back into XenForo.
SparkPost has no inbound bounce mailbox here; events are pulled from the API:

```
Cron/CLI -> FetchMessageEventsJob -> hampel/sparkpost (GET events/message, cursor-paged)
                                  -> MessageEventRepository::storeMessageEvent
                                  -> xf_sparkpost_mail_message_event (processed = 0)

Cron/CLI -> ProcessMessageEventsJob -> MessageEventService::processEvents
                                    -> XF\EmailBounce\Processor::takeBounceAction  (bounces)
                                    -> XF\Service\User\EmailStopService            (unsubscribes)
                                    -> xf_email_bounce_log
                                    -> marks processed = 1

Cron (monthly) / CLI -> MessageEventRepository::pruneMessageEvents
```

Fetch and process are deliberately separate jobs over a staging table: the API is rate-limited and
paged, the processing is per-user and slow, and either half can be re-run without the other.

Three cron entries drive it (`_output/cron_entries/`): fetch at :21/:51, process at :26/:56, prune
daily at 18:12 (`-1` in XF's `run_rules` means "any", not "last"). The CLI commands enqueue **the same job classes under the same unique keys**
(`SparkPostMailFetchMessageEvents`, `SparkPostMailProcessMessageEvents`) via `JobRunnerTrait`, so a
manual run and a cron run cannot collide — but a manual run will also pick up whatever cron left
in-flight.

### The `last_run` watermark is in the simpleCache, not the database

`SubContainer\SparkPost::getMessageEvents()` computes the API `from` time from
`MessageEventRepository::getLastRun()`, which reads XF's simpleCache set `Hampel/SparkPostMail`, key
`message-event`. `FetchMessageEventsJob::complete()` writes it back. Consequences worth knowing before
debugging "no events found":

- With no cached value the first run reaches back **11 days** and pulls everything.
- The watermark is `query_start` captured at the *start* of the job, not the end.
- Clearing it is `sparkpost:reset-message-events`; a cache flush does the same thing accidentally.
- There is a floor of 60 seconds between `from` and `to` — SparkPost rejects a zero-width window.

### Options are stored inside XenForo's own `emailTransport` option

There is no `sparkpostmailApiKey` option row. The API key, click/open tracking and test mode all live
as extra keys inside the core `emailTransport` option value. That is why:

- `XF/Admin/Controller/Option.php` intercepts `actionEmailTransportSetup` for `new_type == 'sparkpost'`
  and adds `actionEmailTransportSparkpost` to write those keys;
- two template modifications inject the SparkPost radio option and its sub-form —
  `option_email_transport_setup` and `option_template_advancedEmailTransport`;
- **all reads go through the static helpers in `Option/EmailTransport.php`** — never touch
  `\XF::options()->emailTransport` directly, the shape is only guaranteed there.
- `Setup::upgrade()` migrated the pre-2.0 standalone options into this structure; leave it alone.

`sparkpostmailMessageEventsBatchSize` is the one real option (API page size, default 1000).

### Transactional vs non-transactional is the whole unsubscribe design

`XF/Mail/Mailer::applyMailDefaults` marks **every** email transactional, then individual extensions
opt specific mail out: `XF/Job/UserEmail`, `XF/Service/User/Welcome`,
`XF/Admin/Controller/Tools::getMail`, `WhatsNewDigest/Job/SendDigest`. `XF/Mail/Mail::setTemplate`
sets the SparkPost `campaign_id` to the **template name**, and `setToUser` attaches `username`/`user_id`
as metadata.

`MessageEventService::processUnsubscribe` then reads that campaign back and prefix-matches it against a
stop map to decide *what* to unsubscribe the user from. A new mail type therefore needs its template
name adding to the right map, or the user gets unsubscribed from everything as the fallback. The
non-transactional map is extensible from other add-ons via the
`sparkpostmail_non_transactional_stop_map` code event, and `stopAllNonTransactional()` is designed to be
overridden.

Bounce handling maps the package's `BounceClass` to a `BounceClassification` and matches over that
in `processBounce()`. `Informational` (auto-reply, subscribe) means the message was delivered and
must take no action against the user; admin failures are treated as hard bounces.

**The match's `default` arm is load-bearing, not defensive padding.** The package adds enum cases
in a **minor** version, so a classification this add-on has never seen arrives through an ordinary
`composer update` — and while the match was exhaustive that was an `UnhandledMatchError` in the
middle of `ProcessMessageEventsJob`, which is exactly what `Informational` was in 0.4.0. The arm
routes to `unmappedClassification()`, which takes no action and logs a warning: an unrecognised
classification is not evidence that an address is bad, and stopping someone's mail on a guess is
the one outcome that cannot be undone from here.

**So the loud signal moved to CI, and that is where it belongs.**
`test_every_bounce_classification_is_explicitly_mapped` lists the classifications this add-on has
decided about and fails on the bump that adds one, naming the decision.
`test_every_bounce_class_the_package_knows_can_be_processed` still walks every code, but with the
default arm in place it no longer detects a new classification by itself.

### A spam complaint stops non-transactional mail, whatever was complained about

`spam_complaint` has its own handler, `processSpamComplaint()`, which calls
`stopAllNonTransactional()` and nothing else. The transactional flag is deliberately not consulted:
a complaint is a blunt instrument, usually "I don't want this newsletter", and stopping
transactional mail too would cut the member off from password resets and their own watched content
on one click. Decided by Simon on 2026-10-26.

**Up to 5.1.0 a complaint did nothing at all, and it read as though it was a bounce.** It was routed
through `processBounce()`, but a complaint carries no `bounce_class`: every captured payload in
`tests/mock/` has `fbtype: abuse` and no class, so it parsed as `0`, which is no `BounceClass` case,
and the event was logged as `unknown` with no action. SparkPost suppresses a complaining address on
its side, so the member stopped getting mail while the forum kept trying to send it and nothing
here recorded why. The test that covered it set `bounceClass = 10` first, a value no complaint has,
so it proved the routing and hid the behaviour. Its replacement,
`test_a_real_spam_complaint_stops_non_transactional_mail_only`, drives the real payload shape.

**This is a first answer, not a settled one — revisit it.** Open questions for a future cycle:

- whether a complaint about a *transactional* email should also stop that content type, using the
  same campaign-prefix map as `processUnsubscribe()`, so a complaint about watched-thread alerts
  stops watched-thread alerts;
- whether repeated complaints from one member, or a burst of them across the forum, should be
  surfaced to an administrator rather than only logged — a burst usually means a mail type is
  being sent to people who did not expect it, which is a sender-reputation problem;
- whether the bounce log should record the complaint as its own action rather than as
  `unsubscribe`, so complaints can be counted separately from voluntary unsubscribes;
- what SparkPost's `fbtype` values other than `abuse` (`fraud`, `virus`, `not-spam`, `other`) should
  do, since all of them currently take the same path.

### A generation failure is fetched and reported, and never treated as a bounce

`generation_failure` means SparkPost accepted a transmission and then could not render it, so the
email was never sent. `processGenerationFailure()` logs it at `warning` with `user_id`, `campaign`,
`transmission_id` and SparkPost's `reason`, writes a bounce-log row with action `ignore`, and does
nothing to the member: the fault is in the content, not in their address. It runs whether or not
the recipient is a member. The address is left out of the log line; the bounce-log row has it.

**Up to 5.1.0 the add-on could not see these at all.** The type had an `ignore` branch, but the
fetch list did not include it, so the branch was dead and a test pinned it. The list is now
`message_event_types` rather than `bounce.message_event_types`, since it is no longer only bounces;
`getBounceMessageEventTypes()` survives as a deprecated alias of `getMessageEventTypes()`.

**The usual cause is template syntax in member content.** SparkPost runs its template language over
inline `html`, `text` and `subject` whatever the transmission carries - there is no option to turn
it off, and sending no `substitution_data` does not prevent it - and XenForo's renderers pass `{{`
through from posts untouched, so a digest or notification quoting a post can fail to render. Since
5.1.1 the transport escapes that syntax before sending; see the next section.

### Every message is escaped for SparkPost's template language before it is sent

The transport is built with `hampel/sparkpost-transport`'s `EmailConverter(escapeTemplateSyntax:
true)`, in both modes, so every field SparkPost renders as a template is escaped: the subject, text
and html, the From, Cc and Reply-To display names, and custom header values. Measured through
SparkPost's content previewer on 2026-11-01, with no substitution data: `{{contact}}` and
`{{each contact}}` render as nothing, so member text was silently deleted from mail;
`{{contact.name}}` and `{{contact[0]}}` fail with `substitution value 'contact' did not exist or
was null`, which is the generation failure; and the macro
`{{ opening_double_curly() }}` renders a literal `{{`. So escaping is the fix, and the whole
message is escaped, because XenForo's templates never use SparkPost syntax.

**Escape whole brace runs, never pair by pair.** A literal brace left beside an inserted macro
joins it: `{{}` replaced pair-wise becomes `{{ opening_double_curly() }}}`, whose `}}}` closes a
triple. The escaper therefore replaces every run of braces containing a doubled one, covering
each brace in it, so the characters either side of a macro are never braces. `TemplateSyntaxTest`
asserts that property and the round trip, and was mutation-checked against both a `strtr()` of
the pairs and a sequential `str_replace()`.

**The display names are the reason the escaping moved into the transport.** The add-on's own
listener covered only the subject and bodies, and on 2026-11-03 the package session measured that
the From, Cc and Reply-To names and custom headers are templated too, quoted or not. XenForo's
contact form puts a name the visitor typed into the From and Reply-To, so `{{x.y}}` there killed
the send. The transport cannot be escaped twice: the add-on's listener and `Mail\TemplateSyntax`
are both gone, and escaping is not idempotent, so do not add a listener back alongside the flag.

**The To display name is not escaped, and must not be: SparkPost does not render `header_to` as a
template.** Measured by real sends through `hampel/sparkpost-transport`'s `templating` exercise on
2026-11-24: `{{x.y}}` as the To name was delivered with no generation failure, and an escaped name
arrived as `{{ opening_double_curly() }}x.y{{ closing_double_curly() }}`, the macros left as visible
text. So escaping it would put macros in the To line. It matters because in XenForo the To name is
the recipient's own username, **and a username can contain braces**: `XF\Validator\Username` refuses
only a comma outright, and the `usernameValidation` regex is empty by default, so a member named
`{{x.y}}` is possible on a stock forum (read in 2.3, 2026-11-24). As it stands that member's mail is
delivered intact. Bcc names never reach SparkPost: the transport sends to the envelope recipients,
which carry no names.

**The escaper was written here first, then ported upstream.** It went to `hampel/sparkpost` 1.2.0 as
`Transmission::escapeTemplateSyntax()`, and the transport's flag needs `hampel/sparkpost-transport`
1.1.0, which is why the constraints are `^1.2.1` and `^1.1`. `TemplateSyntaxTest` asserts the
escaped fields through the converter the sub-container builds, by reflection, and keeps its own
copy of the macro table, so it checks the output against SparkPost's documented macros rather than
against the package's. Building the converter with the flag off fails five tests.

**All three macro widths are measured.** The single and triple ones appear only for three or more
braces in a row, or a lone brace inside a run such as `{{}`. They were run through the previewer on
2026-11-02: `{{contact.name}}`, `{{{contact.name}}}`, `{{}`, `{}}` and `x}}}`, once escaped, each
rendered exactly as the input in both text and html.

**A message carrying substitution data is left alone.** That means someone is using SparkPost
templating deliberately through `SparkPostEmail::setSubstitutionData()`; this add-on never does,
but another add-on can, and escaping would turn its `{{first_name}}` into literal text.

### The mail transport must never resolve the logger while it is being built

`SubContainer\SparkPost` binds `log` to a `Log\LazyLogger` and passes **that** to
`SparkPostClient` and `SparkPostTransport`. Do not "simplify" it back to
`$this->parent['sparkpostmail.log']`.

The two are on the same cycle. Hampel/Monolog's email handler calls `XF\App::mailer()` while it
builds a channel; the mailer builds its transport by firing `mailer_transport_setup`; this add-on
answers that event by building the transport. `XF\Container::offsetGet()` caches only *after* the
closure returns, so the second pass rebuilds instead of reusing and the recursion runs until the
stack is exhausted — `Maximum call stack size ... Infinite recursion?` at `XF/Container.php:29`.

**5.0.0 shipped this and production hit it within the hour.** 4.0.1 could not: its transport took
an API key and an HTTP client, and only the `api` entry — used by the jobs — called `setLogger()`.
The package's transport and client both take a `LoggerInterface`, which is what moved the logger
onto the branch the mailer builds.

**Both halves are absent on a development install**, which is why the whole test suite, an audit
and a sandbox upgrade all missed it: `monologSendEmail` defaults to disabled, so no mail handler
is pushed, and a dev board rarely selects SparkPost. `TransportLoggerCycleTest` reproduces it
without Monolog by binding `sparkpostmail.log` to a closure that builds the mailer, and counts
re-entry rather than letting the stack overflow take the PHPUnit process with it.

**Every `log()` this add-on implements takes untyped parameters and returns `void`**, and that one
signature is what satisfies both psr/log versions it will meet. XF's autoloader registers first, so
core's copy wins whatever this add-on's lock resolves: XF 2.3 ships psr/log 1.1.4, where `log()` is
untyped with no return type, and **XF 2.4 will ship psr/log 2 or 3**, declaring
`log($level, string|\Stringable $message, array $context = []): void`.

Widening a parameter is allowed and narrowing is not, so untyped parameters satisfy both; adding a
return type where psr/log 1 declares none is also allowed. An implementation missing `: void` is a
**fatal declaration error on XF 2.4 the moment the class loads** — for this add-on, on the first
email. It applies to `Traits/LogTrait`, `Traits/LogConsoleTrait`, `Log/LazyLogger` and any test
double extending `AbstractLogger`. Verified against 1.1.4 and 3.0.2.

### Logging is a soft dependency on Hampel/Monolog

`Listener::appSetup` binds `sparkpostmail.log` **only if** the container has `monolog` — the
Hampel/Monolog add-on is not in `addon.json` `require`, so `sparkpostmail.log` can legitimately be
`null`. Everything logs through `Traits/LogTrait` (or `LogConsoleTrait` in CLI), whose `log()` no-ops
when no logger was set. Never assume the logger exists.

`Traits/ContextAwareTrait` merges per-class context (`job`, `command`, `service`) into every record;
`AbstractLoggingJob` and `AbstractLoggingCommand` wire logger + context + API subcontainer in their
constructor/`initialize()`, so new jobs and commands should extend those rather than XF's base classes.

### What the transmission log line carries, and what it used to

`hampel/sparkpost` **1.1.1** logs a description of the send rather than the payload:
`campaign_id`, `template_id`, `recipient_count`, `recipients` (addresses, capped at ten),
`transactional`, `sandbox`, `attachment_count`, `inline_image_count`, `has_substitution_data` and
`return_path`. A second `debug` line, `SparkPost transmission sent`, carries `transmission_id`,
`total_accepted_recipients` and `total_rejected_recipients`. The subject, both bodies,
`content.headers` and `substitution_data` are not logged at any level. The payload-describing
helper is `describe()`; it was called `redact()` before 1.1.1, which is worth knowing only because
older notes refer to it.

**Per-event lines are `debug`; the jobs' counts and actions against a member are `info`.** The
fetch job logs `Message events found` and `Job complete` at `info`, and each stored or skipped event
at `debug`. Processing logs `Message event` per event at `debug`, from `ParsedMessage::logContext()`
and never `toArray()`: the type, dates, recipient, `user_id`, bounce class, SparkPost's `reason`,
the transactional flag, the campaign and the transmission id. Up to 5.1.1 that line was at `info`
and carried the email's subject, usually a thread or conversation title, and the whole `rcpt_meta`.
What stays at `info` per event is a bounce, unsubscribe or complaint acted on, since each changes a
member's account, and those lines name the member by `user_id` alone, without the username.
A field added to `ParsedMessage` is not logged until it is added to `logContext()`.
`MessageEventLogTest` and `EventLogLevelsTest` hold both.

**Recipient addresses are still logged, so a `debug` trial still writes personal data.** That is
deliberate and within the house policy — for a transport, which recipient a transmission went to
is the point of tracing a delivery complaint — but it is the thing to tell whoever raises the
level.

**A trial can be scoped to one channel, which it could not when this add-on first met the
problem.** `Hampel/Monolog` 5.x takes a per-channel level in `config.php`, and this add-on's
channel is `sparkpost`:

```php
$config['monolog']['file']['channels'] = ['knownbots' => 'debug'];
```

That raises only the named channel and leaves every other at the section's level, so a trial aimed
at another add-on no longer turns this one up. It is config-only, deliberately — Monolog's README
says it belongs in a file someone has to edit to undo rather than on the options page.

**Before 1.1.1 this line carried the whole transmission**, subject and HTML and text verbatim.
Measured on 2026-10-01: an hour at `debug` logged each outgoing email with a 12,222-character HTML
body, so every notification body, password-reset link and email-confirmation link went into the
log store. On the `Hampel/Monolog` of the time the minimum level was **global to the forum**, so it
could not be scoped away — which is how it happened, during a trial aimed at a different add-on.
Reported on 2026-10-03 and fixed on 2026-10-04. Monolog 5.x has since added the per-channel level
above, so that half of the trap is gone.

Two things survive the fix. **Records written before it are still in the store** and ageing out on
their own. And the lesson, which is the reusable half: **a mocked logger asserts nothing about
whether it should have been handed what it was handed**, so no suite here could have caught it —
it was found by reading what had been shipped.

The `error` path was the same shape at a level production actually writes, and is fixed in the same
release: `Connection.php` logged the whole response body, and now logs `status`, `method`, `uri`,
the parsed `errors[]`, `body_length` and `content_type`.

### `$this->api` is the SubContainer, not the API client

`ApiAwareTrait::$api` holds `SubContainer\SparkPost` (the `sparkpostmail.api` container key). The raw
The package client is behind `->sparkpost()` on that. The fetch job asks the sub-container for
`buildEventQuery()` rather than assembling the query itself, because that is where the batch-size
option and the watermark are applied.

### Untrusted HTTP by default

`Http\ReaderClient` is a PSR-18 client over `XF\Http\Reader`, so the package shares XenForo's own
outbound stack. It uses `requestUntrusted()` so calls go through a configured
proxy. Setting `$config['sparkPostApi']` in `src/config.php` overrides the base URL **and** switches to
trusted mode for a local API stub — dev only. The url goes to the package's `Config`, the trust
decision to the adapter.

## Add-on-specific traps

- **Composer under-declares production dependencies on purpose.** The add-on's own code uses
  `GuzzleHttp\Utils`, the traits use `Psr\Log`, and the CLI commands use `Symfony\Component\Console` —
  all of which are `require-dev` here or absent. They resolve at runtime from XenForo's own
  `src/vendor`. Do not "fix" this by promoting them to `require`; that would ship a second copy of
  Guzzle inside the add-on's `vendor/` and conflict with XF's.
- **Five `require` entries exist to pin, not to import, and `composer validate` cannot tell the
  difference.** `symfony/deprecation-contracts`, `symfony/event-dispatcher-contracts`,
  `symfony/service-contracts` (all `^2.5`) and `egulias/email-validator` (`^3.2`) appear nowhere in
  this add-on's source, and `symfony/mime` (`^5.4`) only in `tests/`. They are declared because
  **XenForo supplies all five at runtime and its autoloader registers first**, so whatever the lock
  resolves is inert — but a lock that resolved the 3.x contracts, email-validator 4.x or mime 6.x
  would be describing a tree that never runs, and the suite would be verifying code against versions
  the forum does not have. The constraints hold the resolve down to the versions core ships.

  Do not drop them for being unused, and do not "modernise" them to the current major. An audit that
  greps for unused dependencies will flag all five every time; this paragraph is the answer.
- **On a dependency bump, read the package's `CHANGELOG.md` before working out what changed.**
  `hampel/sparkpost` and `hampel/sparkpost-transport` ship theirs inside the distribution, so once
  `composer update` has run they are sitting at `vendor/hampel/<package>/CHANGELOG.md`. Their
  breaking changes are the kind nothing static catches — 0.4.0 added a `BounceClassification` case,
  which turned the exhaustive `match` in `processBounce()` into an `UnhandledMatchError` at runtime,
  inside whatever job was processing events. Diffing the installed `src/` against the previous
  version, or relying on a summary from elsewhere, reconstructs a document you already have.

  **Being on 1.x does not rule that out, so read every minor's entry.** The package's own
  stability statement, added in 1.1.0, is that `BounceClass` and `EventType` **gain cases in a
  minor**, and that a `match` over either therefore needs a `default` arm. It does not say which
  way `BounceClassification` goes, which is the enum `processBounce()` matches over — so that
  match now has a `default` arm too, and a new classification is a red test rather than a fatal
  job. See *Transactional vs non-transactional* above for what the arm does and why it does
  nothing.
- **Under a tilde, the third digit changes the meaning; under a caret it does not.** Both packages
  are pinned with a caret — `hampel/sparkpost` at `^1.2.1` and `hampel/sparkpost-transport` at
  `^1.1` since 5.1.1, for the escaping — and `^1.0` is `>=1.0.0 <2.0.0`, identical to `^1.0.0`.
  `~1.0` is the same again, but `~1.0.0` is `>=1.0.0 <1.1.0`, which would pin the add-on to one
  minor line and put back the coordinated bump that 0.x forced. Verified against
  `Composer\Semver\Semver`, and got backwards once by each of the two package sessions, so check
  it rather than recalling it.
- **`tests/mock/*.json` are real SparkPost payloads and are load-bearing.** The paged pair
  (`message-events-initial` + `message-events-page2`) is what `FetchPagingTest` drives the job
  through; this board has no bounce events, so paging cannot be exercised against the live API.
- **Mock repositories by XF short name, not class name.** `getRepository()` normalises its
  argument, so `MessageEventRepository::class` registers a mock nothing looks up and the real
  repository runs — a zero-call count, not an error. Use `'Hampel\SparkPostMail:MessageEvent'`.
- **Incompatible with `Hampel/WndSparkPost`.** `Setup::checkRequirements` hard-fails if that adapter is
  installed — its What's New Digest handling moved in-house at 3.1.0 (`WhatsNewDigest/Job/SendDigest`).
- **`Hampel/SparkPost` is the Swiftmailer-era predecessor**, still on disk in `src/addons/`. It is a
  different add-on and read-only to this session; do not copy patterns from it, they are XF 2.2-era.
- **Test mode rewrites the SMTP envelope**, not the To: header — `SinkEnvelopeListener` is registered on
  the transport only when test mode is on, so a test message reads as addressed to the real recipient.
  If mail seems to vanish, check the transport option before anything else.
- **`Test/` and `tests/` are different things.** `Test/` is production code — the admin
  Tools > Test SparkPost Mail page, instantiated through the `sparkpostmail.test` container factory
  registered in `appAdminSetup`. `tests/` is the PHPUnit suite.
- **Root `*.md` does not ship.** `build.json` moves them into `_build/` and deletes `tests/`,
  `phpunit.xml` and `TESTING.md` from the release, so this file is safe where it is.
