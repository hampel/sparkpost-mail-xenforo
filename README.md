# SparkPost Symfony Mailer Transport for XenForo 2.3

This XenForo 2.3 addon provides a Symfony Mailer Transport implementation for SparkPost.

More information here: [SparkPost Mail Transport for XF 2.3](https://xenforo.com/community/resources/sparkpost-mail-transport-for-xf-2-3.9538/)

By [Simon Hampel](https://xenforo.com/community/members/sim.4264/).

## Features

- **Sends through the SparkPost API.** SparkPost becomes one of the choices for the email
  transport in XenForo's options, with fields for the API key, click tracking, open tracking and
  test mode.
- **Brings bounces, unsubscribes and spam complaints back into XenForo.** Cron entries fetch
  SparkPost's message events every half hour and process them a few minutes later, through
  XenForo's own bounce handling and email bounce log, so its bounce thresholds decide what a
  bounce does to the member. A spam complaint stops the member's non-transactional mail.
- **Decides what an unsubscribe stops.** Every email is marked transactional except mass email, the
  welcome email and What's New Digest digests, and SparkPost reports which kind was unsubscribed
  from. Unsubscribing from a watched thread, forum, conversation, album, media or resource alert
  stops that kind of alert; from any other transactional email it stops all mail, since SparkPost
  will already have stopped sending to that address. Unsubscribing from a non-transactional email
  stops that list, or all non-transactional mail if the email type is not recognised, and leaves
  password resets and alerts alone. Other add-ons can add their own email types through the
  `sparkpostmail_non_transactional_stop_map` code event.
- **Reports emails SparkPost could not generate.** These are logged as warnings, and no action is
  taken against the recipient, since the fault is in the content rather than their address.
- **Escapes SparkPost's template syntax** in the subject, the bodies, display names and headers,
  so braces in member content are sent as they were written.
- **Test mode** delivers every message to SparkPost's sink, which accepts and discards it, while
  it still reads as addressed to the real recipient.
- **An admin test page** under Tools sends a test message and shows what SparkPost returned.
- **CLI commands** fetch, process, prune and reset the message events by hand, and two more
  report the configuration and check it works.

## Requirements

- PHP 8.3 or later, and XenForo 2.3.0 or later.
- A [SparkPost](https://sparkpost.com/) account and an API key.
- Optional, for logging:
  [Monolog Logging Service](https://xenforo.com/community/resources/monolog-logging-service.6080/).
  Without it the add-on works the same and logs nothing.
- **The older What's New Digest adapter for SparkPost (`Hampel/WndSparkPost`) must be uninstalled
  first.** Its job is now done by this add-on, and installation is refused while it is present.

## Self-checks

```bash
php cmd.php sparkpost:config      # what this forum is set up to do, and where each value came from
php cmd.php sparkpost:validate    # prove it can actually do it
```

`sparkpost:config` prints every setting with its source — the options page or `config.php` — and
never prints the API key, only that it is set and which host it points at.

`sparkpost:validate` checks the wiring, the staging table, the cron entries and the fetch
watermark, then makes one authenticated read from SparkPost to confirm the key is accepted. It
sends no mail. `--unattended` skips that call, for a gate nobody is watching.

| | all fine | warnings only | any failure |
|---|---|---|---|
| `sparkpost:validate` | 0 | 0 | 1 |
| `sparkpost:validate --strict` | 0 | 2 | 1 |

A warning exits 0 without `--strict`, so `sparkpost:validate && next-step` gates on failure
alone. **This is not the monitoring-plugin numbering**, where 1 means warning and 2 means
critical: here 1 always means something failed, with the flag and without it.
