CHANGELOG
=========

5.1.2 (2026-12-01)
------------------

* bugfix: on a forum running `Hampel/Monolog`, the message event fetch job failed when SparkPost 
rate-limited it, instead of waiting as long as SparkPost asked, so the next cron run tried again 
at once. A rate limit is now logged as a warning only, and no longer writes a server error log 
entry. A failed fetch still writes one, now prefixed `SparkPostMail: ` like the add-on's others
* logging: each message event fetched or processed is now logged at `debug` rather than `info`, 
while the jobs' counts and every bounce, unsubscribe or spam complaint acted on stay at `info`. 
The per-event line no longer includes the email's subject, which is usually a thread or 
conversation title, or SparkPost's raw recipient metadata, and the member is identified by 
`user_id` alone, without the username
* bugfix: the fetch job's count of stored events included events it skipped for having no 
recipient
* bugfix: the jobs did not pass their attempt count on to XenForo, so its retry back-off treated 
every failed run as the first
* several conditions that were fatal errors now fail safely: the SparkPost mail settings applied 
to a message that is not a SparkPost one, a `monolog` service that is not the Monolog add-on, 
and a malformed timestamp in a message event. Building the API client with no API key now says 
so, rather than raising a `TypeError`
* a forum running the Admin API can now run the `sparkpost:validate` checks over it, except the 
one that calls SparkPost

5.1.1 (2026-11-03)
------------------

* bugfix: SparkPost runs its template language over every message, so braces in member content 
were read as template syntax. `{{name}}` in a post was silently removed from the email that quoted 
it, and `{{name.field}}` made SparkPost refuse to generate the message after accepting it, so it 
was never sent. Braces are now escaped so they render literally - in the subject, both bodies, the 
From, Cc and Reply-To display names and custom headers, which covers the name a visitor types into 
the contact form. A `SparkPostEmail` carrying substitution data is left alone
* SparkPost's generation failures are now fetched with the other message events and logged as a 
warning with the user, the email type and SparkPost's reason. No action is taken against the 
recipient, since the fault is in the content rather than their address
* bugfix: a spam complaint did nothing - it was logged as an unknown bounce, while SparkPost 
stopped sending to that address. It now stops the member's non-transactional mail, such as 
newsletters and digests, and leaves transactional mail like password resets alone
* bugfix: a display name containing a comma, full stop or other special character, such as 
`Smith, John`, is now sent quoted, where receivers used to read it as two addresses
* requires `hampel/sparkpost` 1.2.1 and `hampel/sparkpost-transport` 1.1.0, both included
* `SparkPost::getBounceMessageEventTypes()` is deprecated in favour of `getMessageEventTypes()`, 
since the list is no longer only bounces

5.1.0 (2026-10-14)
------------------

* **new: `sparkpost:config`** reports what this forum is set up to do and where each value came 
from - the selected transport, whether an API key is set and which host it points at, test mode, 
click and open tracking, the message event page size and the fetch watermark. It never prints the 
key itself, so its output is safe to paste into a support thread
* **new: `sparkpost:validate`** proves the forum can actually do it: the container wiring, the 
message event table, the cron entries and the fetch watermark, then one authenticated read from 
SparkPost to confirm the API key is accepted. It sends no mail. `--unattended` skips that call for 
an unattended check, and `--strict` exits 2 on warnings rather than 0
* bugfix: with the log level set to `debug`, every outgoing email was written to the log in full - 
subject, HTML body and text body - which on a busy forum meant every notification and every 
password-reset link. Only a description of the send is logged now. This needs `hampel/sparkpost` 
1.1.1, which is included
* bugfix: a bounce classification introduced by a later release of `hampel/sparkpost` no longer 
stops the message event processing job with an `UnhandledMatchError`. An unrecognised 
classification takes no action against the recipient and is logged as a warning instead
* XenForo 2.4 readiness: every `log()` this add-on implements now declares a `void` return type. 
Without it, the add-on would fail fatally on the first email sent once XenForo ships psr/log 3
* the log channel is now requested through `Hampel/Monolog` 5.x's `channel()`, falling back to 
`newChannel()` on 4.x. The channel name is unchanged, so a per-channel log level set in 
`config.php` keeps working
* the add-on now declares which of its settings are secrets, so a forum running the Admin API can 
report the rest of them
* bugfix: a spelling mistake in the message shown when the incompatible `Hampel/WndSparkPost` 
adapter is installed

5.0.1 (2026-09-07)
------------------

* bugfix: boards running the Hampel/Monolog add-on with its log-by-email option enabled hit 
`Maximum call stack size reached` on every page that sent mail - building the SparkPost transport 
asked for the logger, and Monolog's email handler builds a mailer to construct its channel, so the 
two called each other until the stack was exhausted. The logger is now resolved on first use

5.0.0 (2026-09-07)
------------------

* **PHP 8.3.0 or later is now required** - PHP 8.1 and 8.2 are no longer supported
* replace the bundled `hampel/symfonymailer-sparkpost` transport and this add-on's hand-written 
SparkPost API client with the `hampel/sparkpost` and `hampel/sparkpost-transport` packages, which are 
maintained and tested independently of the add-on
* SparkPost API calls now go through XenForo's own outbound HTTP stack, so the board's proxy 
configuration and its checks on untrusted requests apply to them
* auto-replies and opt-in confirmations are no longer treated as delivery failures - an out-of-office 
reply previously recorded a soft bounce against a recipient whose address works perfectly well
* message event fetching now pages through SparkPost's own cursor, and honours the `Retry-After` 
period SparkPost sends when rate limiting instead of always waiting two minutes
* test mode now rewrites the SMTP envelope rather than the `To:` header, so a test message is 
delivered to the sink while still reading as addressed to the real recipient - previously the 
`.sink.sparkpostmail.com` suffix was visible to whoever received one
* the outbound email test page now reports how many recipients SparkPost rejected when it accepts a 
transmission but refuses its recipients
* remove the 47 unused `sparkpostmail_bounce_classification_*` phrases - nothing displayed them
* drop the `nesbot/carbon` dependency and its chain
* latest composer dependencies

4.0.1 (2026-09-03)
------------------

* bugfix: message event processing failed when the Monolog addon was not installed
* bugfix: SparkPost error details render correctly again on the outbound email test page - the 
message, description and error code fields were empty and the code shown was the HTTP status 
rather than SparkPost's own
* remove a template modification which no longer matched any XenForo 2.3 template
* align the bundled Symfony packages with the versions XenForo itself ships, so that the versions 
Composer resolves are the versions which actually run
* latest composer dependencies, including hampel/symfonymailer-sparkpost 1.1.4

4.0.0 (2025-09-03)
------------------

* drop the usage of sparkpost/sparkpost package because it hasn't been updated in many years - write our own SparkPost 
API wrapper instead
* convert to using XF 2.3 classnames instead of short names
* add CLI commands to fetch message events, process message events and prune message events
* add monolog logging support for most functions
* convert email bounce processor into the MessageEventService
* move to latest version of hampel/symfonymailer-sparkpost to fix bug with ReplyTo headers
* latest composer dependencies

3.1.1 (2024-12-30)
------------------

* change execution order of XF\Admin\Controller\Tools class extension 

3.1.0 (2024-12-30)
------------------

* handle WhatsNewDigest emails in this addon rather than via adapter
* check for WndSparkPost adapter during setup and fail until it is removed - it is incompatible with this version

3.0.4 (2024-10-16)
------------------

* latest composer dependencies
* assert admin permission on tools

3.0.3 (2024-10-04)
------------------

* install latest composer dependencies to fix a bug in exception handling for AbstractHttpTransport

3.0.2 (2024-09-09)
------------------

* bugfix: from header wasn't being set correctly in underlying SparkPost library - new version released

3.0.1 (2024-08-14)
------------------

* bugfix: need to install php-http/message and php-http/message-factory for the SparkPost API to work

3.0.0 (2024-08-09)
------------------

* implement Symfony Mailer to work with XenForo 2.3

2.1.4 (2022-09-27)
------------------

* simplify message event API sanity checking - we need to ensure from time is at least 60 seconds earlier than to time

2.1.3 (2022-02-15)
------------------

* add composer dependency of `"symfony/translation": "^5.0"` (used by `nesbot/carbon`) to avoid 
  installing v6.0 which breaks compatibility with older versions installed by other addons 

2.1.2 (2022-02-15)
------------------

* some additional sanity checking on API call parameters to try and avoid errors returning from SparkPost

2.1.1 (2021-10-03)
------------------

* bugfix: strip uri prefix returned in uri from paged responses

2.1.0 (2021-06-11)
------------------

* required parameter specified after optional parameter in SubContainer/SparkPost::logJobProgress - reorder function 
  parameters to make this more usable
* required parameter specified after optional parameter in Test/AbstractTest::message - just make them both required
* explicitly list "egulias/email-validator": "^2.0" as a requirement so that we don't run into problems with the version
  shipped with XenForo

2.0.0 (2020-09-04)
------------------

* complete rewrite for XF 2.2 and Swiftmailer v6

1.0.2 (2020-08-29)
------------------

* split out transport construction so we can reuse it
* unit tests weren't working when there was no apikey configured
* stop this version from being installed on XF 2.2

1.0.1 (2020-05-16)
------------------

* removed unused variable which was causing E_NOTICEs

1.0.0 (2019-12-18)
------------------

* first working version
