# WHMCS: the environment of the module, and the pages people see

One third of the specification of the simulator. The other two cover how WHMCS calls a module, and the
life of a service.

Written on 2027-01-01 from public sources only. No licensed, decoded or "nulled" copy of WHMCS was opened.

**Marks**

- **DOCUMENTED**: an official page says it.
- **SEEN**: an official repository, a staff answer, a public log or a user's report shows it. The weaker kinds say so.
- **ASSUMED**: nobody says it. The line gives the most likely behaviour, the alternative, and what breaks in our module if the alternative is true.

**Short names for sources**

- `D/` = `https://docs.whmcs.com/`
- `V/` = `https://developers.whmcs.com/`
- `C/` = `https://whmcs.community/topic/`
- `G/` = `https://github.com/WHMCS/`
- "Module" = a file of this repository, under `modules/servers/deplo/`.

## 1. Versions

**E1. DOCUMENTED. Supported versions.** 9.0 reached end of life on 2026-12-31. 8.13 ends on 2027-01-31. 9.1 is the
current stable line. The simulator should have a 9.1 profile, or within a month it tests only dead versions.
Source: `D/9-1/installation-guide/system-requirements/`, `D/releases/9-1/9-1-release-notes/`

**E2. DOCUMENTED. PHP and ionCube Loader.** PHP 8.0 is never supported.

| WHMCS | PHP | Recommended | Minimum ionCube Loader |
|---|---|---|---|
| 8.13 | 7.2, 7.3, 7.4, 8.1, 8.2, 8.3 | 8.2 | 10.2.0, 10.3.1, 10.4.3, 12.0.1, 13.0.2, 14.4.0 (same order) |
| 9.0 | 8.2, 8.3 | 8.3 | 13.0.2, 14.4.0 |
| 9.1 | 8.2, 8.3, 8.4 | not noted | 15.0.0 |

Sources: `D/8-13/installation-guide/system-requirements/`, `D/9-0/installation-guide/system-requirements/`,
`D/releases/8-13/8-13-release-notes/`, `D/releases/9-0/9-0-release-notes/`, `D/releases/9-1/9-1-release-notes/`

**E3. DOCUMENTED. Other requirements.** MySQL 8.x recommended; MariaDB "may also work for some installations". PDO
MySQL with mysqlnd, cURL, GD2, IMAP, JSON, Reflection, XML. Memory limit 64 MB at least, 128 MB
recommended. Apache 2.x on Linux; only limited help for NGINX. Source: same pages as E2.

**E4. SEEN (staff table, 2025-11-11, published before 9.0 came out). Libraries.**

| Library | 8.13 | 9.0 |
|---|---|---|
| illuminate/database | 7.12.0 | ^9.0 |
| smarty/smarty | 3.1.48 | 4.5.3 |
| guzzlehttp/guzzle | 7.0.1 | ^7.4.5 |
| guzzlehttp/promises | 1.4.0 | ^1.5 |
| guzzlehttp/psr7 | 1.6.1 | ^2.5 |
| monolog/monolog | 2.0.2 | ^2.9 |
| knplabs/knp-menu | 3.1.1 | 3.8.0 |

A provisional lock file posted in the same thread has, for 9.0: illuminate/database 9.48.0, guzzle 7.9.3,
nesbot/carbon 2.73.0, smarty 4.5.3. The shipped 9.0 may differ. 8.x also uses Carbon 2
(`V/advanced/upgrade-to-whmcs-8/`). Source: `C/353314-whmcs-90-%E2%80%93-upcoming-changes-to-module-requirements/`

**E5. SEEN. 9.1 libraries.** The release notes list promises 1.5 to 2.0 and no change of Laravel or Smarty.
Source: `D/releases/9-1/9-1-release-notes/`. That 9.1 therefore keeps the 9.0 versions is ASSUMED. The module
uses only basic calls, so a small version change should not matter.

**E6. SEEN (Packagist). The exact 8.13 versions do not install on PHP 8 as they are.** `illuminate/database` 7.12.0 asks for
PHP `^7.2.5`, `smarty/smarty` 3.1.48 for `^5.2 || ^7.0`. Composer needs `--ignore-platform-req=php`. How
WHMCS makes them run on PHP 8.1 to 8.3 is not public. 7.30.x accepts PHP 8, so it is a fair second choice.
Source: `https://packagist.org/packages/illuminate/database`, `https://packagist.org/packages/smarty/smarty`

**E7. DOCUMENTED. What Capsule is.** `WHMCS\Database\Capsule` gives access to Laravel's database manager. Static `table()`,
`schema()`, `connection()`; `connection()->transaction()` and `connection()->getPdo()`. Rows are `stdClass`,
`get()` and `pluck()` return Collections, every method throws on failure.
Source: `V/advanced/db-interaction/`

**E8. SEEN (library source). The methods we use exist in both versions.** `insertOrIgnore` and `updateOrInsert` are in
7.12.0 and in 9.48.0. `upsert` is only in 9.48.0: do not use it.
Source: `https://github.com/illuminate/database/blob/v7.12.0/Query/Builder.php` and the same path at `v9.48.0`

**E9. ASSUMED. Exact class of Capsule.** Likely: a subclass of, or a thin wrapper around,
`Illuminate\Database\Capsule\Manager`. Alternative: its own class that forwards only some methods. The class
documentation has no page for it. If the alternative were true: nothing, because the module uses only the three
documented entry points.

## 2. The database connection

**E10. DOCUMENTED. Strict mode is not supported.** `STRICT_TRANS_TABLES` and `ERROR_FOR_DIVISION_BY_ZERO` must be off; the
documented fix is an empty `sql_mode` on the server.
Source: `D/8-13/system/database-and-storage/database-and-storage-tutorials/disable-mysql-strict-mode/`

**E11. ASSUMED. Does WHMCS set `sql_mode` on its connection?** Likely: no, it takes the server's, which is why the page
asks to change the server. Alternative: it sets a mode for itself. If a shop still runs strict, a value that is
too long fails instead of being cut. Run the tests in both modes. For reference, Laravel's `'strict' => false`
sets `NO_ENGINE_SUBSTITUTION`, and leaving `strict` out keeps the server's mode.

**E12. DOCUMENTED (MySQL manual). What non-strict changes.** Text that is too long is cut, an invalid number becomes 0, and an
invalid date becomes zeros, each with a warning only. `INSERT IGNORE` (our `insertOrIgnore`) cuts **even in strict mode**.
Source: `https://dev.mysql.com/doc/refman/8.0/en/sql-mode.html`

**E13. DOCUMENTED. Collation.** `utf8_unicode_ci` is the recommended one. System Charset is UTF-8 by default.
Source: `D/8-13/installation-guide/system-requirements/`, `D/8-13/system/general-settings/general-settings-localisation/`

**E14. SEEN (staff). Still three-byte UTF-8.** Moving the tables from `utf8mb3_unicode_ci` to `utf8mb4_unicode_ci`: "Not in
9.0, no." Source: same thread as E4.

**E15. SEEN. `$mysql_charset` in `configuration.php`.** The usual value is `utf8` (a user's file in
`C/282981-incorrect-time-displayed-whmcs-uses-utc/`). The 8.7 change log adds it to the file when it is
missing (CORE-18465). Some shops set `utf8mb4` themselves.

**E16. DOCUMENTED. Emoji.** Accents are fine. Emoji need a utf8mb4 connection and utf8mb4 tables; otherwise they cause problems.
The setting "Remove Extended UTF-8 Characters" strips them from tickets. Source:
`D/8-13/system/general-settings/general-settings-localisation/`. With `utf8` and no strict mode MySQL cuts the
text at the emoji; in strict mode it refuses the row.

**E17. ASSUMED. Engine of our table.** Likely: the server's default, InnoDB. Alternative: an old server with MyISAM as
default. If so, the transaction in `lib/Callback.php` undoes nothing: an event whose work failed stays marked as received,
and Deplo's retry gets "Already received". `$table->engine = 'InnoDB'` would close this.

**E18. SEEN. Table names.** WHMCS tables start with `tbl`. No prefix setting appears in the documented variables of
`configuration.php`, so the names are fixed. `mod_` is the usual start for module tables.
Source: `D/8-13/installation-guide/initial-configuration/the-configuration-php-file/`, `V/advanced/db-interaction/`

**E19. DOCUMENTED. Database rights.** After installation a shop may remove `ALTER`, `CREATE`, `DROP` and `INDEX`. They are needed
only to install, update, and activate modules. Source: `D/8-13/installation-guide/system-requirements/`

**E20. DOCUMENTED. Time zone.** PHP's `date.timezone` and the server clock decide. The web server's PHP and the cron's PHP can
have different zones; System Health warns about it. Many shops put `date_default_timezone_set()` in
`configuration.php` (user's report, `C/282981-incorrect-time-displayed-whmcs-uses-utc/`).
Source: `D/8-13/troubleshooting/troubleshoot-cron-issues/system-timezone-issues/`

**E21. ASSUMED. MySQL's time zone.** Likely: WHMCS does not set it, so `now()` in SQL is the clock of the MySQL server.
Alternative: it sets `time_zone` on the connection. In the likely case "Last Updated" on the usage tab can be hours off.
It is only a label, and the official sample also writes `Capsule::raw('now()')` (`V/provisioning-modules/usage-update/`).

## 3. `init.php` and a file called directly

**E22. SEEN (official sample). The pattern is right.** The sample gateway's callback starts with
`require_once __DIR__ . '/../../../init.php';` from `modules/gateways/callback/`, the same depth as ours.
Source: `G/sample-gateway-module/blob/master/modules/gateways/callback/gatewaymodule.php`, `V/payment-gateways/callbacks/`

**E23. SEEN (users). Same for server modules.** Developers on the forum confirm a file inside the module folder that includes
`init.php` (`C/314833-module-function-that-returns-json-only/`), and a separate file reading `php://input` for a JSON body (`C/309302-how-to-handle-only-a-json-data-in-a-module/`). No official page
shows one for a server module.

**E24. DOCUMENTED. No CSRF token needed.** Outside systems post to these files with no token.
Source: `V/payment-gateways/callbacks/`

**E25. ASSUMED. The raw body and our header arrive unchanged.** Likely: yes. `php://input` can be read again and
`X-Deplo-Signature` becomes `$_SERVER['HTTP_X_DEPLO_SIGNATURE']`. Alternative: WHMCS or the host filters them. Then
every callback gets 401, which the "connection.test" event shows at setup.

**E26. ASSUMED. `$_GET` and `$_POST` may be HTML-encoded by `init.php`.** No official page found. The module reads
neither in the callback, so nothing breaks.

**E27. SEEN (users, 2012). Client values are stored HTML-encoded** (`O&#039;Brien`). `lib/Customer.php` decodes them.
Source: `C/194061-html-entities-in-data-passed-to-hook/`. Whether all fields in 9.x still are is ASSUMED; decoding a plain value is harmless, except a name that
really contains text such as `&amp;`.

**E28. DOCUMENTED. Errors.** WHMCS hides non-critical warnings and carries on. Critical errors give a styled "Oops!" page.
`$display_errors` and `$error_reporting_level` in `configuration.php`; the Display Errors setting wins over the first.
Recommended level: no warnings, notices or deprecations.
Source: `D/9-0/troubleshooting/errors-in-whmcs/`, `D/8-13/troubleshooting/enable-error-reporting/`

**E29. SEEN (trace in a public thread). Error handler.** Whoops, through `WHMCS\Utility\Error\Run`, installed by `init.php`.
Source: `C/306499-how-to-custumize-override-languages-names/`. ASSUMED: an uncaught error in a directly called file answers HTTP 500 with that page. Alternative: 200.
The module catches errors after `init.php`, except one thrown while checking the signature (the query on `tblservers`).

**E30. ASSUMED. Output buffering and headers.** Likely: after `init.php` a file can still set its status and `Content-Type`.
Alternative: something was already printed (a byte-order mark in a hook file is enough). Then our status would stay 200.

**E31. DOCUMENTED. Maintenance Mode.** Customers are kept out of the order form and client area, with a message or a redirect.
"The API, hook system, and Admin Area will continue to function normally."
Source: `D/8-13/clients/the-client-area/maintenance-mode/`

**E32. ASSUMED. Callbacks during Maintenance Mode.** Likely: they work, because only client pages are named. Alternative:
`init.php` prints the message and stops. With HTTP 200, **Deplo counts the event as delivered and it is lost**; with a
redirect or an error Deplo tries again for 24 hours.

**E33. DOCUMENTED. During an update.** Every page shows "Down for Maintenance (Err2) An upgrade is currently in progress", exception
`WHMCS\Exception\Application\InstallationVersionMisMatch`. 9.1 also shows it in the API and cron.
Source: `D/8-13/troubleshooting/general-troubleshooting/down-for-maintenance-errors/`

**E34. ASSUMED. HTTP status of the update page.** Likely: 503 or 500. Alternative: 200, with the same loss as E32.
Deplo accepts "any `2xx` within 8 seconds" and does not follow redirects (`api/openapi.yaml`, deplo-hosting `b6fcc8e`).

**E35. DOCUMENTED. Banned IPs.** A ban covers the "entire WHMCS system", table `tblbannedips`. Three failed admin logins ban an
address for 15 minutes by default. Source: `D/8-13/system/banned-ip-addresses/`. ASSUMED: this also stops a
callback from Deplo's address, probably with a redirect or a page. Status unknown, same risk as E32.

**E36. ASSUMED. Forced HTTPS.** Likely: `init.php` does not redirect a module file; a redirect comes from the host's own rules.
Alternative: it does when System URL is https. Either way, a callback address with `http://` is never delivered, because
Deplo does not follow redirects. Give `https://`.

**E37. DOCUMENTED. `.htaccess`.** The root file only sends paths that are **not** existing files or folders to `index.php`, so our
`callback.php` is reached directly. `vendor/` is closed by its own file. Nothing closes `modules/`.
Source: `D/9-1/troubleshooting/general-troubleshooting/sensitive-directory-check-errors/`, the `.htaccess` text is in the General Settings pages,
`https://docs.whmcs.com/8-13/system/general-settings/general-settings-general/`

**E38. DOCUMENTED. Firewall of the host.** mod_security can answer 406 before PHP runs. Nothing in WHMCS controls it.
Source: `D/8-13/troubleshooting/troubleshoot-servers/406-not-acceptable-errors/`

**E39. SEEN (PHP behaviour). Linked folders.** `__DIR__` follows symbolic links. If `modules/servers/deplo` is a link to a clone elsewhere,
`../../../init.php` points outside WHMCS and every callback dies with 500. Copy the folder, never link it.
Source: `https://www.php.net/manual/en/language.constants.magic.php`

**E40. DOCUMENTED. Sessions.** `session.auto_start` must be off; `$session_handling = 'database'` is possible. Source: as E18.
ASSUMED: `init.php` opens a session and sends a cookie even to a callback. The module ignores it.

## 4. Where the code runs

**E41. DOCUMENTED. Time limit.** WHMCS sets `max_execution_time` to 300 seconds, unless `$overidephptimelimit` is set (spelled this way).
Source: `D/8-13/installation-guide/initial-configuration/the-configuration-php-file/`

**E42. DOCUMENTED. Cron.** `*/5 * * * * php -q /path/crons/cron.php`. The `crons` folder can live outside the web root.
Source: `D/8-13/system/automation/system-cron/`

**E43. DOCUMENTED. Cron over HTTP.** Allowed in 8.13. From 9.0 it answers 403 unless the address is on the "Cron HTTP Access
Restriction" list. Source: `D/9-0/troubleshooting/troubleshoot-cron-issues/cron-http-access-denied-errors/`

**E44. ASSUMED. `PHP_SAPI` in cron.** Likely: `cli`. Alternative: `cgi-fcgi`, on hosts where plain `php` is the CGI program, or over
HTTP. `lib/Client.php` would then wait at most 10 seconds instead of 60 on a busy Deplo: the job fails sooner, nothing else.

**E45. DOCUMENTED. What is there in every context.** Constant `WHMCS`; functions `localAPI`, `logActivity`, `logModuleCall`, `add_hook`.
`localAPI` needs no admin name since 7.2. Source: `V/api/internal-api/`, `V/advanced/logging/`, `V/hooks/`

**E46. SEEN (sample). Extra constants.** `CLIENTAREA` is defined by custom client pages before `init.php` (`V/advanced/creating-pages/`).
`ADMINAREA` in the admin area is ASSUMED. `decrypt()` exists in old code, but the documented way is `DecryptPassword`, which we use.

**E47. DOCUMENTED. Hooks.** `hooks.php` of a module is loaded on every page, once WHMCS has noticed it: when the module is activated or
its Module Settings are saved. Source: `V/hooks/module-hooks/`. `$disable_hook_loading` in `configuration.php` turns all hooks off.

## 5. The client area

**E48. SEEN (official themes). Themes and assets.** The same in the release tags of 8.13.9, 9.0.11 and 9.1.3:

| Theme | Bootstrap | In |
|---|---|---|
| six | 3.4.1 | 8.13, 9.0, 9.1 |
| twenty-one | 4.5.3 | 8.13, 9.0, 9.1 |
| nexus | 4.5.3 | 9.0, 9.1 |

All have jQuery 1.12.4 and Font Awesome 5.10.1. Source: `theme.yaml` in `G/templates-six`, `G/templates-twenty-one`,
`G/templates-nexus`. Six will be removed in a future version (`V/themes/`).

**E49. SEEN. The service page** is `clientareaproductdetails.tpl`. It is the same file, byte for byte, in twenty-one and nexus, and in
9.0.11 and 9.1.3. 8.13.9 lacks only the `$dynamicUpgradeUrl` button. Two themes times two versions cover everything.

**E50. SEEN. Where our output goes.** In this order: result of a custom button, `$tplOverviewTabOutput` **or** the standard status card,
hook output, then tabs. `{$moduleclientarea}` is printed inside `<div class="text-center module-client-area">`:

- the service **has a domain**: at the bottom of the "Domain" tab, `#domain`, under domain, username and server;
- **no domain**: alone in its own first tab "Manage", `#manage`, `{lang key='manage'}`.

Other tabs: `#configoptions`, `#metrics`, `#additionalinfo`, `#resourceusage`. Source: same file as E49.

**E51. SEEN. Our classes exist in Bootstrap 3 and 4** (`alert alert-info`, `row`, `col-sm-5`, `col-sm-7`, `btn btn-primary`). The official rows also have
`text-right` and `text-left`; ours do not, and the wrapper centres them, so label and value do not line up like the rows above.

**E52. SEEN. The Resource Usage tab** appears as soon as `$lastupdate` has a value. It prints `{$diskusage}MB / {$disklimit}MB` and
`{$bwusage}MB / {$bwlimit}MB`, with a dial for each. Source: same file as E49.

**E53. ASSUMED. A limit of 0.** Likely: WHMCS passes the word "Unlimited". Alternative: the page says "0MB". The module writes `bwlimit` 0,
so the customer could read "1200MB / 0MB".

**E54. DOCUMENTED. What `ClientArea` may return.** An array with `templatefile` (no extension) and `vars`, or an HTML string; or no
function and only a `clientarea.tpl`. Source: `V/provisioning-modules/client-area-output/`

**E55. SEEN (official sample, staff). Taking over the overview.** `tabOverviewReplacementTemplate` replaces the status card
(`$tplOverviewTabOutput`); `tabOverviewModuleOutputTemplate` fills the module area; both read `templateVariables`.
`overrideDisplayTitle` changes the title. Source: `G/sample-provisioning-module`, `C/276801-client-area-buttons-and-custom-template/`. We use none.

**E56. DOCUMENTED. Variables in our template.** Ours, plus all the module parameters. Source: as E54. Careful: that list includes the server
password and Access Hash, so never dump all variables in a test report.

**E57. SEEN. Variables in the page itself**: `product`, `groupname`, `status` (translated), `rawstatus`, `domain`, `username`, `serverdata`,
`suspendreason`, `regdate`, `nextduedate`, `billingcycle`, `configurableoptions`, `customfields`, `diskusage`, `disklimit`, `diskpercent`,
`bwusage`, `bwlimit`, `bwpercent`, `lastupdate`, `pendingcancellation`, `showcancelbutton`, `token`, `LANG`, `modulecustombuttonresult`.
Source: as E49. Global ones: `V/themes/variables/`

**E58. DOCUMENTED. A shop can replace our template** with `templates/<theme>/modules/servers/deplo/clientarea.tpl`.
Source: `D/8-13/customization/custom-modules/`. Renaming a `deplo_*` variable can therefore break a shop.

**E59. DOCUMENTED. The login link.** `clientarea.php?action=productdetails&id=SERVICE_ID&dosinglesignon=1`. The function returns
`success` and `redirectTo`, or `success` false and `errorMsg`. Source: `V/provisioning-modules/single-sign-on/`

**E60. DOCUMENTED. The label in the sidebar** is `ServiceSingleSignOnLabel` of MetaData: one fixed text. Nothing says it can be translated.
Source: `V/provisioning-modules/meta-data-params/`

**E61. SEEN (users). The sidebar panel** is named `Service Details Actions` in the primary sidebar. It holds the login, custom buttons and the cancellation link.
A module with a label gets its own item. Source: `C/250769-actions-menu-how-to-edit-the-links/`, `C/305805-renaming-items-in-a-sidebar/`, `C/301508-provisioning-modules-single-sign-on/`. A failed login shows "Module Command Error" and the message.

**E62. DOCUMENTED. Rights of a user.** A user who is not the owner needs "View Products & Services" for the page and "Perform Single
Sign-On" for the login. Source: `D/8-13/system/authentication/single-sign-on/`. ASSUMED: without it the sidebar item is hidden or refused;
our own button is still drawn.

**E63. SEEN (user's report, 2018). Custom client functions need an active service**: "Action Failed Product must be active to perform this
action". Source: `C/282965-client-area-custom-functions-when-service-is-suspended/`

**E64. ASSUMED, the most important one. `ClientArea` output by status.**

| Status | Most likely | Alternative |
|---|---|---|
| Active | called, shown | |
| Pending, Suspended | called, shown: public modules check the status inside `_ClientArea` ([Hostinger](https://github.com/hostinger/api-whmcs-plugin), [UpCloud](https://github.com/UpCloudLtd/upcloud-whmcs-module)) | not called, as for custom functions (E63) |
| Terminated, Cancelled, Fraud | not called | called; Deplo says closed or not found |

If it is not called unless Active: nobody ever sees "We are preparing your service", "Your service is suspended. Your data is safe." or
"We could not prepare your service". The customer sees only the standard status card. The simulator needs a switch for this, and tests must pass
both ways. The page itself opens in every status: the theme has colours for each and prints `$suspendreason`.

**E65. ASSUMED. Login on a service that is not active.** Likely: refused like E63, and no sidebar item. Alternative: our function runs.
The module offers the login to a **suspended** customer on purpose. In the likely case that button fails, and the customer needs the panel's own address.

**E66. SEEN. Licence of the themes.** `templates-six`, `templates-twenty-one`, `templates-nexus` and the order forms have no licence file, so there is no permission to copy
them here. Tests should download a fixed tag when they run. `G/sample-provisioning-module` is MIT. The gateway sample's file names the WHMCS EULA.

## 6. Languages

**E67. DOCUMENTED. Names.** A language is the name of its file in `lang/`, lowercase, without `.php`. Overrides go in
`lang/overrides/`, and a shop can add its own. Source: `D/8-13/system/localization/localization/`

**E68. SEEN (user's list of files, 2016).** `arabic azerbaijani catalan chinese croatian czech danish dutch english estonian farsi french german hebrew hungarian
italian macedonian norwegian portuguese-br portuguese-pt romanian russian spanish swedish turkish ukranian` (the last one misspelled).
Source: `C/264853-auto-switch-language-based-on-browser-language/`. The docs list the same languages without Romanian.

**E69. ASSUMED. Names in 9.0.** Its notes say files were changed "to correct the spelling" of Portuguese, Portuguese-br and Ukrainian. Likely: `portuguese-br` stays.
Alternative: a new name. Then Brazilian customers get English, in the page and in the email. Source of the sentence: `D/releases/9-0/9-0-release-notes/`

**E70. SEEN. Client with no choice.** The official answer of `GetClientsDetails` has `"language": ""`. `lib/Texts.php` handles it.
Source: `V/api-reference/getclientsdetails/`

**E71. SEEN (user). The default** is the setting `Language`, as the module reads it. Source: `C/272925-multilang-addon/`; the screen is
`D/8-13/system/general-settings/general-settings-localisation/`. Its letter case is ASSUMED lowercase; the module lowers it anyway.

**E72. DOCUMENTED. The language of the page** is `{$language}`. A visitor can change it in the footer or with `?language=` in the address, even when the menu is off.
Source: `V/themes/variables/`, settings page of E71. It is kept in `$_SESSION['Language']`, empty when never changed (SEEN, `C/107377-getting-current-language-in-templates/`, `C/298432-how-to-get-active-language/`).

**E73. What the module should follow (advice from E70 to E72).** On a page: `$_SESSION['Language']`, then the profile, then the default. In emails and callbacks, where
there is no visitor: the profile, then the default.

## 7. Smarty

**E74. DOCUMENTED. Version.** 3.1 in 8.13, 4 from 9.0 (change log WHMCS-22591; exact numbers in E4). 9.0 removed `{php}`, `{include_php}`, `{fetch}`
and `{smarty_template.object}`. We use none.

**E75. SEEN (inferred from official themes). No automatic escaping.** They print HTML variables such as `{$moduleclientarea}` with no `nofilter`.
So `|escape:'html'` in our template is needed, and does not escape twice.

**E76. DOCUMENTED. Policy for pages.** Limits `fetch`, `php`, `include_php`; does not touch `escape`.
Source: `D/9-1/system/php/smarty-security-policy/`

**E77. DOCUMENTED. Policy for emails.** Much tighter.

- Modifiers: `escape`, `count`, `urlencode`, `ucfirst`, `date_format`.
- Functions: `isset`, `empty`, `count`, `sizeof`, `in_array`, `is_array`, `time`, `nl2br`.
- No static classes, streams or superglobals. The tags `block`, `function` and `include` are not allowed.

Anything else fails with "not allowed by security policy". A Smarty error leaves the body empty, and `SendEmail` answers
"Sending Failed" (`V/api-reference/sendemail/`). Our email uses one plain variable, which is allowed.

## 8. Admin pages

**E78. DOCUMENTED. Server form.** Name, Hostname, IP Address, Assigned IP Addresses, Monthly Cost, Datacenter, Maximum No. of Accounts, Server Status Address,
Enable/Disable, nameservers, Type, Username, Password, Access Hash, Secure, Port. Source: `D/8-13/servers/servers/`

**E79. DOCUMENTED. Two steps.** A new server opens in a short form with **Test Connection**. "Go to Advanced Mode" opens the full one. A failed test can be skipped with
"Continue". Source: `D/8-13/servers/server-tutorials/create-a-server/`. So a server can be saved with no working key.

**E80. ASSUMED. Access Hash in the short form.** Likely: shown for modules other than cPanel (a user's report, `C/326689-using-an-api-token-instead-of-an-access-hash/`, cPanel has API Token instead).
Alternative: only in Advanced Mode. Then our error 'paste the callback secret in "Access Hash"' names a field staff cannot see.

**E81. DOCUMENTED. Port.** Shown because the module sets `DefaultSSLPort` and `DefaultNonSSLPort`. "Override with Custom Port" makes it editable; clearing it restores the default.
Source: as E78. `serverport` is passed only to modules that support it (`V/provisioning-modules/module-parameters/`).

**E82. ASSUMED. Secure tick on a new server.** Likely: ticked when the module has an SSL port. Alternative: empty. The module refuses an insecure connection with a clear
message, so staff lose one attempt, no more.

**E83. DOCUMENTED. Disabled servers** are left out of the daily usage update. Source: as E78.

**E84. DOCUMENTED. Module Settings tab of a product.** Choose the module and the server group; then its options appear, 24 at most. With `SimpleMode`, only marked fields show
until staff press the Advanced Mode link. Source: `V/provisioning-modules/config-options/`, `V/provisioning-modules/simple-mode/`,
`D/8-13/servers/server-groups/`. ASSUMED: with no server group yet, a `Loader` has no server to ask and the field shows an error or stays plain text.

**E85. DOCUMENTED. Service page.** Commands Create, Suspend, Unsuspend, Terminate, Change Package, Change Password, plus custom buttons. Statuses: Pending, Active, Completed,
Suspended, Terminated, Cancelled, Fraud. Source: `D/8-13/clients/client-profile/products-services-tab/`. An answer WHMCS cannot read gives "An unknown error occurred".

**E86. DOCUMENTED. Module Log.** Configuration > System Logs > Module Log. **Off until staff turn on Module Logging**; needs the right "View Module Debug Log"; old rows are pruned since 8.1.
Source: `D/8-13/troubleshooting/logs-in-whmcs/`

**E87. DOCUMENTED. Module Queue.** Utilities > Module Queue lists failed commands with the error, and offers Retry, Retry All, Mark Resolved. It does not retry by itself. Running
the command from the service page clears the line. Source: `D/8-13/troubleshooting/module-queue/`

**E88. DOCUMENTED. Automation Status.** Suspensions and terminations that failed are tried again every day. Warnings when the cron is more than 120 minutes late, or the daily
tasks more than 24 hours. Source: `D/8-13/system/automation/automation-status/`

## ASSUMED facts that matter most

Check these first, in this order, on the first shop with a real licence.

1. **E64, E65**: does a Pending or Suspended customer see our box, and can they log in? Two minutes: suspend a test service and open its page.
2. **E32, E34, E35**: which HTTP status does `callback.php` give in Maintenance Mode, during an update, and from a banned address? A 200 loses events for good.
   `curl -i -X POST https://<whmcs>/modules/servers/deplo/callback.php` must print 401 and "Wrong signature"; repeat it with Maintenance Mode on.
3. **E69**: is the file still `lang/portuguese-br.php` in 9.x? Look in the folder.
4. **E53**: what does the usage tab show for a limit of 0?
5. **E11, E17**: `SELECT @@sql_mode, @@default_storage_engine` through Capsule.
6. **E80, E82**: is Access Hash in the short server form, and is Secure ticked?

## Problems already visible

**In the module**

1. **Lost events (depends on E32, E34, E35).** Deplo trusts any 2xx, and WHMCS can answer before our code runs. A safe fix needs both sides: our callback adds a header or a fixed word, and
   Deplo asks for it.
2. **Wrong language on the page (certain, E72).** The box follows the profile, the page follows the visitor's choice. Someone who switches to Italian gets an Italian page with an English box.
3. **Messages that may never appear (E64)**: in preparation, suspended, failed. And a login button that may fail for suspended customers (E65).
4. **Sidebar login always in English (certain, E60)**, next to our translated button that does the same thing.
5. **Table created on the first callback (certain, E19).** A shop that removed `CREATE`, as the docs allow, answers 500 to every event. The README says so; Test Connection does not check it.
6. **Usage tab (E53)** may say "/ 0MB" for traffic.
7. **Engine not fixed (E17)**: on MyISAM a failed event is never applied.
8. **Alignment (certain, E51)**: our rows are centred, the official ones are not.

**Since then:** 1, 2, 4, 5, 7 and 8 are fixed. 1 needed only our side: `callback.php` answers 503 whenever WHMCS stops before our code. 3 and 6 wait
for a real WHMCS.

## In the simulator

`init.php` is the database connection, the log, the hooks and the pages WHMCS shows instead of ours (sections 2 to 4); `Pages.php` the client area in the
official themes (5); `Template.php` Smarty with its policies (7).

- **Both ways**, one at a time, in every test that meets them: E11, E29, E30, E32, E34, E35, E53, E64, E65.
- **Profiles:** 8.13 (PHP 8.1, 8.3), 9.0 (8.2, 8.3) and 9.1 (8.2, 8.4), with the libraries of E4 and the themes of E48. PHP and MySQL are in different time zones (E20, E21).
- **Not simulated:** sidebar, header and footer of the themes, the texts of WHMCS (the page prints their keys), jQuery, a real web server with its own rules (E37, E38),
  ionCube. The cipher of `encrypt()` is not the real one.
- **MariaDB, not MySQL.** E3 recommends MySQL 8. MariaDB is stricter when two events change one service together ("Record has changed since last read").
- **Stricter on purpose:** every PHP notice of the module fails the test, and WHMCS hides them (E28).
