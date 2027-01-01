# WHMCS: how it drives a provisioning module

One third of the spec of the simulator. The other two: [lifecycle.md](lifecycle.md) and [environment.md](environment.md).
Checked on 2027-01-01, from public sources only. Versions 8.13 and 9.0, which are the same unless a line says so.
9.1 is named where it breaks us.

- **DOCUMENTED**: an official WHMCS page says it.
- **SEEN**: a public dump, log, official template, open source module or staff answer shows it. The weaker kinds say so.
- **ASSUMED**: nobody says it. **Else** is the alternative, **Breaks** what it would change in our module.

Links are at the end. "Our module" is `modules/servers/deplo`.

## 1. Which function is called, and when

**M1. Lookup.** WHMCS calls `<module>_<Function>($params)`. Every function is optional; the official sample says only `_ConfigOptions` is required. DOCUMENTED [supported], [sample]

**M2. Call path.** `WHMCS\Module\Server->call()` > `WHMCS\Module\AbstractModule->call()` > `call_user_func()`. SEEN in stack traces [pve122], [pve206]

**M3. Who calls what.** DOCUMENTED [core], [supported], [services-tab], [usage], unless marked.

| Function | Called by |
| --- | --- |
| `MetaData` | no moment documented. ASSUMED: whenever WHMCS loads the module, both areas. Else: admin only. Breaks: the label we translate by session stays English |
| `ConfigOptions` | opening Module Settings of a product, also to decide between simple and advanced mode (SEEN [hivelocity22]) |
| Loader function | when its field is drawn, simple mode only (M36) |
| `TestConnection` | the button on the server form |
| `CreateAccount` | checkout, first payment, accepting an order, the Create button, `ModuleCreate`, `AcceptOrder` |
| `SuspendAccount` | cron, button, `ModuleSuspend` |
| `UnsuspendAccount` | payment of the overdue invoice, button, `ModuleUnsuspend` |
| `TerminateAccount` | cron, button, `ModuleTerminate`, Cancel or Fraud on an order with active services |
| `ChangePackage` | paid upgrade of a product **or** of configurable options, button, `ModuleChangePackage` |
| `ChangePassword` | client or staff, `ModuleChangePw` |
| `Renew` | each paid renewal invoice |
| `AdminCustomButtonArray`, `AdminServicesTabFields` | opening the service in the admin area |
| `ClientArea`, `ClientAreaCustomButtonArray` | opening the product page in the client area (SEEN [pve206], [gogetssl263]) |
| `ServiceSingleSignOn` | the login button in both areas |
| `UsageUpdate` | daily cron, once per server |
| `ListAccounts` | the Server Sync tool, since 7.8 [sync] |

**M4. Accept order.** `acceptOrder()` > `WHMCS\Service\Service->legacyProvision()` > `ModuleCallFunction()` > M2. SEEN 8.13.0 [pve122]. `legacyProvision()` returns `'success'` or the error text. DOCUMENTED [class-service]

**M5. Functions we do not have.**

| Missing | Effect | Mark |
| --- | --- | --- |
| `ChangePassword` | the client gets no password tab | DOCUMENTED [supported] |
| same, admin button | no button: "the available commands vary by module" | DOCUMENTED, in general terms [services-tab] |
| `Renew` | nothing is called, no error | ASSUMED. Else: a queue entry at each renewal. Breaks: noise only |
| `ListAccounts` | no account sync for the server | DOCUMENTED [sync] |
| `AdminLink`, `LoginLink` | no link on the servers page or the service | DOCUMENTED [supported] |
| `AdminSingleSignOn` | no login button on the server | DOCUMENTED [sso] |
| `ClientAreaCustomButtonArray` | no extra client buttons | DOCUMENTED [custom] |
| `AdminServicesTabFieldsSave` | our fields are read only | DOCUMENTED [tab] |

**M6. Admin commands.** Create, Suspend (with a reason), Unsuspend, Terminate, Change Package, Change Password, then our custom buttons. DOCUMENTED [services-tab]

**M7. No module call** for: Transfer Ownership; deleting a service; changing its product or its configurable options and saving. After such a save staff must click Change Package. DOCUMENTED [services-tab]

**M8. API errors:** `Service ID is required`, `Service ID not found`, `Service not assigned to a module`, or the module's text. DOCUMENTED [modulecreate]. A product with no module gives `Required Product Module '' Missing`. DOCUMENTED [missing-module]

## 2. `$params`

**M9. The full list for a service call, in this order.** 54 keys. SEEN on 8.13.1 [multiportal1]; the same in full Create dumps of 8.13.0 [pve122], 8.12.0 [pve147] and 8.6 [ninja]. `AdminCustomButtonArray` gets the same list.

The dumps are `print_r`, so they do not tell `1` from `"1"` or `true`. Types marked * are ASSUMED. Else: the other scalar type. Breaks: nothing, the module casts or uses `empty()`.

| Key | Type | Example | When empty, notes |
| --- | --- | --- | --- |
| `whmcsVersion` | string | `8.13.0-release.1` | |
| `accountid` | int* | `12` | same as `serviceid` |
| `serviceid` | int* | `12` | for an addon: the parent service |
| `addonId` | int* | `0` | `0` for a product |
| `userid` | int* | `3` | client id |
| `domain` | string | `testdomain.com` | `""`. See M13 |
| `username` | string | `testdoma` | `""`. See M14 |
| `password` | string | `0Y1sdqP53j` | clear text. See M15 |
| `packageid`, `pid` | int* | `5` | product id, twice |
| `serverid` | int* | `1` | `0`* without a server |
| `status` | string | `Pending` | status before the call |
| `qty` | int* | `1` | see M20 |
| `type`, `producttype` | string | `hostingaccount` | also `reselleraccount`, `server`, `other` |
| `moduletype` | string | `deplo` | |
| `configoption1` to `24` | string | `starter` | `""` when unused |
| `customfields` | array | `["Name" => "value"]` | `[]` |
| `configoptions` | array | `["deplo_memory_mb" => 1024]` | `[]` |
| `model` | object | `WHMCS\Service\Service` | see M21 |
| `server` | bool | `true` | |
| `serverip` | string | `192.0.2.10` | `""` |
| `serverhostname` | string | `panel.example.com` | `""` |
| `serverusername` | string | `root` | `""` |
| `serverpassword` | string | clear text | `""` |
| `serveraccesshash` | string | clear text | `""`. See M18 |
| `serversecure` | bool | `true` | see M17 |
| `serverhttpprefix` | string | `https` | `http` when not secure |
| `serverport` | string, or null | `"443"` | see M16 |
| `clientsdetails` | array | M22 | |
| `action` | string | `create` | M10 |

Source for meaning: DOCUMENTED [params]. `addonId`, `status`, `qty`, `model`, `serverhttpprefix` and others are missing from that page and are only SEEN.

**M10. `action`.** `create` in Create dumps (SEEN [pve122]), `ConfigOptions` in M11. Others ASSUMED: `suspend`, `unsuspend`, `terminate`, `upgrade`, and the function name for the rest. Else: other words. Breaks: nothing, we never read it.

**M11. `ConfigOptions`** gets only `{"whmcsVersion":"8.5.2-release.1","producttype":"other","isAddon":false,"action":"ConfigOptions"}`. No server. SEEN [sample20]

**M12. Calls about a server** (`TestConnection`, `UsageUpdate`, loaders) get the `server*` keys and no service keys. DOCUMENTED [usage], [loader]. The official usage sample shows `"server" => true, "serverid" => 1, "serversecure" => true, "serverhttpprefix" => "https", "serverport" => "77777"`. DOCUMENTED [metrics]

**M13. `domain`** is the domain of the order, `""` if the product asks for none. For a product of type **Server/VPS** it is the **hostname typed by the client**: free text such as `test` (SEEN [pve122], [pve147]); spaces and symbols were reported (SEEN, user [topic-283633]).

**M14. `username`.** Made when Create runs: the first 8 characters of the domain, with a number if taken, or 8 random characters with "Enable Random Usernames". DOCUMENTED [ordering]. `testdomain.com` gives `testdoma` (SEEN [pve122]). **With no domain it stays empty**; the official fix is to require a domain. DOCUMENTED [missing-username], staff SEEN [topic-233173]. The same for every product type.

**M15. `password`.** 10 letters and digits, made before the first Create, also when the username stays empty. DOCUMENTED [params], SEEN [topic-170973]. For type Server/VPS the client types the root password in the cart. DOCUMENTED [products], SEEN [cart]

**M16. `serverport`.** The custom port; else the default of `MetaData` for secure or not; else empty. SEEN: `1112` from a module with that default, empty or `NULL` from one without [ninja], [pve206]. The form shows the port with a box "Override with Custom Port". DOCUMENTED [servers]. For us: `"443"` or `"80"`, never empty.

**M17. `serversecure`** is true or false. DOCUMENTED [params]. 7.6 sent `"on"` or `""`; staff opened CORE-12982 (SEEN [devdocs96]). The column `tblservers.secure` is still `on` or empty. Use `!empty()`, never `=== true`.

**M18. `serveraccesshash`: clear in `$params`, not always in the table.**
- `$params['serveraccesshash']` is always usable text. SEEN [solus68], [insave2], [panelalpha]
- `tblservers.accesshash` is **plain up to 9.0**. SEEN in many open modules that read it raw, for example [gameap].
- **From 9.1 it is stored encrypted**, like `password`. Reading it raw breaks calls while Test Connection still works. SEEN in four modules: vendor docs "WHMCS 9.1 and later stores the server API token encrypted" [panelalpha]; 9.1.2, tested [solus68]; version not given [gogetssl-hash], [insave2]. No official page or changelog mentions it.
- To read it: `decrypt($value)` [solus68], or `WHMCS\Product\Server::getDecryptedAccessHash($id)` where that method exists [panelalpha]. After an update old rows may still be plain, so accept both [gogetssl-hash].
- 9.0 is ASSUMED plain. Else: encrypted too. Breaks: B1 also hits 9.0.
- Trimming: ASSUMED stored as typed, with line breaks. Else: trimmed. Breaks: nothing, we trim.

**M19. `configoptions`.** The key is the option name. With `required value|display value` WHMCS sends the **part before the bar**, for names and for values. DOCUMENTED [config-options-docs]; SEEN for a dropdown [pve147].

The numbers are those of the official cart [cart].

| Type (`optiontype`) | Value | Mark |
| --- | --- | --- |
| Dropdown (1) | string, `"1024"` | SEEN [pterosync34] |
| Radio (2) | string, like dropdown | ASSUMED. Else: int. Breaks: nothing |
| Yes/No (3) | `1` or `0` | ASSUMED, from the cart, which posts `1`. Else: the name of the sub-option, or `""`. Breaks: our `ctype_digit` refuses the order. We tell people not to use this type |
| Quantity (4) | **int**, `6` | SEEN [pterosync34] |

A quantity of 0 is sent as `0`: ASSUMED. Else: the key is missing. Breaks: nothing, we skip zeros. Options that are not on the service are not sent (SEEN, old [topic-170973]).

**`customfields`** has the field name as key and the text as value, `""` when not filled. With a bar the first part is sent. DOCUMENTED [custom-fields]

**M20. `qty`.** "Scaling Service" gives **one** service with `qty` N and N times the price. "Multiple Services" gives N services with `qty` 1. DOCUMENTED [products]. The key is SEEN in `$params` (M9).

**M21. `model`** is the Eloquent model of the service, or of the addon. DOCUMENTED for `serviceProperties->get()` and `save()` [properties]. It shows every column of `tblhosting`; **its `password` is encrypted**, unlike `$params['password']`; empty dates are `0000-00-00`. SEEN [pve122]

**M22. `clientsdetails` on 8.13.0, in order.** SEEN [pve122]

`userid`, `client_id`, `id`, `owner_user_id`, `uuid`, `firstname`, `lastname`, `fullname`, `companyname`, `email`, `address1`, `address2`, `city`, `fullstate`, `state`, `postcode`, `countrycode`, `country`, `phonenumber`, `tax_id`, `email_preferences` (array: `general`, `invoice`, `support`, `product`, `domain`, `affiliate`, each 1 or 0), `statecode`, `countryname`, `phonecc`, `phonenumberformatted` (`+49.5555555`), `telephoneNumber`, `billingcid`, `notes`, `currency`, `defaultgateway`, `cctype`, `cclastfour`, `gatewayid`, `groupid`, `status`, `credit` (`0.00`), `taxexempt`, `latefeeoveride`, `overideduenotices`, `separateinvoices`, `disableautocc`, `emailoptout`, `marketing_emails_opt_in`, `overrideautoclose`, `allowSingleSignOn`, `email_verified`, `language`, `isOptedInToMarketingEmails`, `tax_state`, `tax_countrycode`, `lastlogin`.

- **`language` is `""`** until the client picks one. SEEN [pve122]; `english` in [pve147].
- `lastlogin` is HTML: `Date: ..<br>IP Address: ..<br>Host: ..`, or `No Login Logged`. SEEN [pve122]
- With client custom fields: also `customfields1..n` and `customfields => [[id, value], ..]`. SEEN on 7.0.1 [cwispy19]. That 8.13 does the same is ASSUMED. Else: absent. Breaks: nothing.

**M23. HTML entities.** Names may come as `D&#039;Angelo` or `A &amp; B`: WHMCS stored client text encoded in 2012 and passed it so to hooks (SEEN, users, old [topic-194061]). That `$params` of 8.13 does it is ASSUMED. Else: plain text. Breaks: nothing in both cases, since we decode; only a name that really contains `&amp;` would change. **The simulator should send the encoded form.** Server fields look decoded: the official Plesk module encodes them itself before printing (SEEN, indirect [plesk]).

**M24. `suspendreason`** in `SuspendAccount`: open modules read `$params['suspendreason']` (SEEN, weak, [rackflow]); not in the official list. Breaks: nothing, we do not read it.

**M25. Hooks can change `$params`.** `PreModuleCreate` and the like can return keys that replace ours, or `abortcmd => true` to stop the call. DOCUMENTED [module-hooks-ref]

## 3. What WHMCS does with the answer

**M26. Only the exact string `success` is success.** Any other text is an error shown to staff. DOCUMENTED [core]

| Function | After `success` |
| --- | --- |
| Create | status `Active`, product welcome email if one is set |
| Suspend | status `Suspended` |
| Unsuspend | status `Active` |
| Terminate | status `Terminated` (`Cancelled` from Cancel Order, see lifecycle.md) |
| ChangePassword | the new password is saved |
| ChangePackage, Renew, custom buttons | no status change is documented |

DOCUMENTED [core], [welcome]

**M27. Failure.** The status does not change and no customer email leaves. The action goes to the Module Queue, from cron, clients and staff alike. DOCUMENTED [queue]. An order that was being accepted stays `Pending`, with the title "Order Accept Encountered Problems". SEEN [topic-298106]

**M28. Module Queue.** Never repeated by itself. Staff use Retry, Retry All, Mark Resolved; the same action run with success elsewhere resolves the item. DOCUMENTED [queue]. A module can close its own item with `WHMCS\Module\Queue::resolve($serviceType, $serviceId, $module, $moduleAction)`. DOCUMENTED that the method exists, the same in 8.13 and 9.0 [class-queue]. The values for us, ASSUMED: `'service', 12, 'deplo', 'CreateAccount'`. Else: `create` or `hosting`. Breaks: the call would match nothing.

**M29. Activity log.** `Module Suspend Successful - Service ID: 12`, `Module Terminate Successful - Service ID: 12`, `Cron Job: Suspending Service - Service ID: 12`, `Cron Job: Terminating Service - Service ID: 12` (DOCUMENTED [suspensions], [terminations]). `Running Module Create on Accept Pending Order`, `Module Create Failed - Service ID: 106 - Error: <text>` (SEEN [topic-298106]). `Module Create Successful` and the `Failed` forms of the others follow the pattern: ASSUMED. Breaks: nothing.

**M30. Hooks after the call.** `AfterModuleCreate` with `params`, or `AfterModuleCreateFailed` with `params` and `failureResponseMessage`; the same for Suspend, Unsuspend, Terminate, Renew, ChangePackage, Custom. DOCUMENTED [module-hooks-ref]

**M31. Anything that is not text.** For an answer it cannot read, WHMCS shows `An unknown error occurred`. DOCUMENTED [unknown-error]. That `null`, `true`, `""` and arrays all end there is ASSUMED. Else: an empty error. Breaks: nothing, we always return text.

**M32. Exceptions.** From `ClientArea`: an error page, HTTP 500 (SEEN [pve206], [pve123]). From `TestConnection`: a raw PHP error (SEEN [pve130]). From `CreateAccount` and the other commands: ASSUMED, the message becomes the error text. Else: a fatal page that leaves the order half accepted. Breaks: nothing, we catch everything.

## 4. Settings of the module

**M33. `MetaData` keys.** DOCUMENTED [meta]

| Key | Effect |
| --- | --- |
| `DisplayName` | name in the menus |
| `APIVersion` | `1.1`, the default |
| `RequiresServer` | `false`: no server can be made for the module |
| `DefaultNonSSLPort`, `DefaultSSLPort` | port of the server form, and M16 |
| `ServiceSingleSignOnLabel` | text of the login button of a service, both areas |
| `AdminSingleSignOnLabel` | text of the login button of a server |
| `ListAccounts...` | field names for the account sync |

**M34. `ConfigOptions`.** Up to 24. Types `text`, `password`, `yesno`, `dropdown`, `radio`, `textarea`. Stored **by position**: the first is `configoption1`, whatever its key. DOCUMENTED [config]. A `yesno` arrives as `on` or `""`. SEEN [cwispy19]

**M35. Simple mode.** If at least one option has `SimpleMode => true`, WHMCS shows only those, and the rest after a switch to Advanced Mode. DOCUMENTED [simple]. In Advanced Mode a Loader field is its plain `Type` (text for us): ASSUMED, the loader page only says that the list is used in simple mode [loader]. Else: a menu there too. Breaks: nothing

**M36. Loader.** Runs when the field is drawn in simple mode. Gets server params: `serverhostname`, `serverport`, `serverusername`, `serverpassword`. Returns `value => label`; the value is what lands in `configoption1`. If it throws, the message of the exception is shown in its place. DOCUMENTED [loader]
- **With no server for the module it is not called.** WHMCS shows "No server found so unable to fetch values". SEEN [sample20]
- Which server it uses: ASSUMED the one of the selected group, or the default. Else: the first one. Breaks: with two Deplo servers the menu could show products of the wrong one.
- A saved value that is no longer in the list: ASSUMED not selected, and lost at the next Save. Else: kept. Breaks: if Deplo hides a product, saving the WHMCS product could move it to another one without a warning.

## 5. Test Connection

**M37.** The button exists when the function exists. Return `['success' => bool, 'error' => string]`. DOCUMENTED [sample]. On success WHMCS shows its own fixed "SUCCESS!"; our text appears only on failure. SEEN [sample8]. The wizard lets staff continue after a failure. DOCUMENTED [create-server]

**M38.** It tests what is in the form, before saving. ASSUMED: same `server*` keys as M12, `serverid` missing or 0 for a new server. Else: the saved row. Breaks: nothing, we do not use `serverid` there.

## 6. Buttons, tabs, login, client area, usage, log

**M39. Custom buttons.** `AdminCustomButtonArray` returns `label => function name without prefix`. The function returns `success` or text, and gets the full `$params`. DOCUMENTED [custom]. Client buttons need an Active service: `Action Failed Product must be active to perform this action`. SEEN [topic-282965]. For admin buttons: ASSUMED no such rule. Else: refused. Breaks: "Cancel the closure" works on a `Terminated` service and would be useless.

**M40. `AdminServicesTabFields`** returns `label => HTML`. Values are printed **as they are**; the module must escape. DOCUMENTED [tab], [sample]. Posted back as `modulefields[n]`. DOCUMENTED [tab]

**M41. `ServiceSingleSignOn`.** `['success' => true, 'redirectTo' => url]` sends the browser there; `['success' => false, 'errorMsg' => text]` shows the text to whoever clicked, client or staff. The client link is `clientarea.php?action=productdetails&id=12&dosinglesignon=1`. DOCUMENTED [sso]
- A client error reads `Action Failed <text>`. DOCUMENTED, same form as M39.
- **A service with no server never reaches the module:** `Server ID not found.`, even with `RequiresServer` false. SEEN, CORE-16422 [topic-301508]
- A client user needs the permission "Perform Single Sign-On" (`productsso`). DOCUMENTED [sso-admin]
- `Pending` or `Suspended` service: ASSUMED the call is made. Else: refused like client buttons. Breaks: our template offers the link to suspended services; it would only show an error.

**M42. `ClientArea` answer.** `['templatefile' => 'clientarea', 'vars' => [...]]`, without `.tpl`. Also `tabOverviewModuleOutputTemplate` or `tabOverviewReplacementTemplate` with `templateVariables`. DOCUMENTED [client-output], [sample]. An HTML string works too. SEEN [plesk]

**M43. Where the file is looked for.** The module folder, or its `templates` subfolder. A theme can replace it with `/templates/<theme>/modules/servers/deplo/clientarea.tpl`. DOCUMENTED [custom-modules]. Both folders with the same file: ASSUMED the theme wins, then the path given. Breaks: nothing.

**M44. Variables.** The template also gets all of `$params` (`$serviceid`, `$domain`, `$username`, ...). DOCUMENTED [client-output]. That includes `$serverpassword` and `$serveraccesshash`: never print or dump them. Same name as ours: ASSUMED ours wins. Else: theirs. Breaks: nothing, ours start with `deplo_`.

**M45. Where it shows.** In `{$moduleclientarea}`, inside `<div class="text-center module-client-area">`: in the first tab when the service has a domain, else in its own "Manage" tab. The templates have **no condition on the status**. SEEN [theme]

**M46. For which statuses `ClientArea` runs.** ASSUMED all, also `Pending`, `Cancelled`, `Terminated`. Else: only `Active` (and `Suspended`). Breaks: customers would not see "being prepared" or "closed" from us, only the WHMCS status. Nothing fails.

**M47. `UsageUpdate`.** Daily, **once per server**, with server params only; the module writes `tblhosting` itself. DOCUMENTED [usage]. Only with "Update Usage Statistics" on, and not for disabled servers. DOCUMENTED [servers], [automation]. The return value: ASSUMED ignored, or logged if it is text. Breaks: nothing, we return nothing.

**M48. What the customer sees of it.** Once `lastupdate` is set, a "Resource Usage" tab with `{$diskusage}MB / {$disklimit}MB` and `{$bwusage}MB / {$bwlimit}MB`. SEEN [theme]. With `bwlimit` 0: ASSUMED `Unlimited`. Else: `500MB / 0MB`, looking like an exceeded limit. Breaks: see B5.

**M49. `logModuleCall($module, $action, $requestString, $responseData, $processedData, $replaceVars)`.** Arrays are printed as text. DOCUMENTED [log]
- **Off by default, and nothing is saved when off.** DOCUMENTED [log]
- Each string in `$replaceVars` is replaced everywhere by stars **of the same length**. SEEN, staff [devdocs251]
- An empty string in `$replaceVars`: ASSUMED ignored. Breaks: nothing.
- Does WHMCS log calls by itself? SEEN entries like `deplo_createaccount` with all params and a trace after an exception [ninja], [hivelocity22], maybe written by those modules. If it does, the key could be in the log; we throw only from the loader.

## 7. hooks.php

**M50.** `modules/servers/deplo/hooks.php` is loaded on every page, **but only if it was there when the module was activated**. If it comes later: open a product using the module, Module Settings, **Save Changes**. DOCUMENTED [module-hooks]; a user hit it. SEEN [topic-268209]
- The list is ASSUMED to be a setting in the database with the module names (a user names `ModuleHooks`). Else: files read each time. Breaks: nothing.
- A module counts as active when a product with it is saved. ASSUMED from the fix above. Else: when a server is added. Breaks: nothing.
- **New hooks inside a file already known need nothing**: the file is read on every page. Follows from the above.

## 8. Addons, groups, servers

**M51. Product addons** can use a server module since 7.2, with the module chosen on the addon. DOCUMENTED [addons]. They call the same functions with the **parent's** `serviceid` (DOCUMENTED [params]) and `addonId` > 0 (the key is SEEN, the value for an addon ASSUMED. Else: 0. Breaks: badly, closing the addon would close the parent service). "Add-On Feature" addons are a separate kind, for cPanel and Plesk. DOCUMENTED [addons]

**M52. Server groups.** The group on the product decides: "least full" server, or fill the default one until its maximum. DOCUMENTED [server-groups]. The server is picked when the service is made, and staff can pick another one on accept. DOCUMENTED [orders]

**M53. Service with no server.** ASSUMED: functions are still called, with `serverid` 0 and empty `server*` keys. Else: refused before the module. Breaks: nothing, our client answers with an error for an empty address. Login is refused (M41).

**M54. Another server on an existing service** is only a field: no call, and the next command goes to the new server. No call is documented: ASSUMED none. Else: a command runs. Breaks: nothing, but see B4.

**M55.** A server with services on it, even terminated ones, cannot be deleted. DOCUMENTED [servers]

## The ASSUMED facts that matter most to us

To check on a real WHMCS, in this order.

1. **M18**: is `tblservers.accesshash` already encrypted on 9.0, and do old rows stay plain after an update to 9.1?
2. **M28**: the exact values that `Queue::resolve` wants.
3. **M48**: what a bandwidth limit of 0 looks like.
4. **M36**: which server the loader uses, and what Save does to a product that is no longer listed.
5. **M39**: admin buttons on a `Terminated` service.
6. **M41, M46**: login and `ClientArea` for services that are not Active.
7. **M51**: `addonId` really above 0 for an addon. Our guard depends on it.
8. **M19**: the value of a Yes/No option.

## Bugs visible in the module

Read on 2027-01-01 in the working copy, which others were changing (HEAD d6be87b plus changes). Not run on a WHMCS.

- **B1. On WHMCS 9.1 every callback is refused.** `Callback::signedBy` uses `tblservers.accesshash` as it is, but 9.1 stores it encrypted (M18). The signature never matches: orders in preparation never become active, no activation link, no status changes. Test Connection still passes, because it reads `$params`. Fix: try the stored value and `decrypt()` of it. Test both forms.
- **B2. A quantity above 1 is billed but not delivered.** With "Scaling Service" the customer pays N times and Deplo makes one service; `qty` is never read (M20). Smallest fix: refuse `qty` > 1 with a clear message, and say so in the README.
- **B3. The Create entry stays in the Module Queue.** "Deplo is preparing this service" is a failure for WHMCS (M27). The callback sets `Active` through the API, which is not a successful Create, so nothing closes the entry (M28). `AfterModuleCreate` never fires either. The README explains the message, not the queue.
- **B4. Changes that WHMCS never tells us.** Transfer Ownership leaves the service with the old customer in Deplo, and a new server sends the next commands to a Deplo that does not know the service (M7, M54). At least a README line.
- **B5. The usage tab may show `/ 0MB`** for bandwidth (M48).
- **B6. Type Server/VPS sends its hostname as `domain`** (M13), for example `test`. Deplo will refuse it or set a wrong address. The README should say to use the type Other.

Already right, and now backed by a source: `!empty()` on `secure`, the template in the module folder, the `deplo_` prefix, escaping in the admin tab, accepting int and string quantities, the site language when `language` is empty, decoding of entities, the "Save Changes" line in the README.

## What the simulator has to change

`tests/whmcs/init.php` and `tests/run.php` against the facts above.

| Today | Should be |
| --- | --- |
| `accesshash` plain in the table | plain for 8.13 and 9.0, encrypted in a 9.1 profile (M18) |
| about 20 keys in `$params` | the full list (M9) |
| 4 keys in `clientsdetails` | the full list, `language` empty by default (M22) |
| `username` `mariorossi` with an empty domain | empty username, or a domain with its first 8 letters (M14) |
| `serverport` empty when the address has none | `443` or `80` from `MetaData` (M16) |
| `logModuleCall` always on, ignores `$replaceVars` | a switch, off by default, and masking by value (M49) |
| names in plain text | entities, `D&#039;Angelo` (M23) |
| status set only after `success` | also a Module Queue row after a failure (M27, M28) |

[supported]: https://developers.whmcs.com/provisioning-modules/supported-functions/
[core]: https://developers.whmcs.com/provisioning-modules/core-module-functions/
[params]: https://developers.whmcs.com/provisioning-modules/module-parameters/
[meta]: https://developers.whmcs.com/provisioning-modules/meta-data-params/
[config]: https://developers.whmcs.com/provisioning-modules/config-options/
[simple]: https://developers.whmcs.com/provisioning-modules/simple-mode/
[loader]: https://developers.whmcs.com/provisioning-modules/loader-functions/
[usage]: https://developers.whmcs.com/provisioning-modules/usage-update/
[metrics]: https://developers.whmcs.com/provisioning-modules/usage-metrics/
[sync]: https://developers.whmcs.com/provisioning-modules/server-sync/
[sso]: https://developers.whmcs.com/provisioning-modules/single-sign-on/
[custom]: https://developers.whmcs.com/provisioning-modules/custom-functions/
[tab]: https://developers.whmcs.com/provisioning-modules/admin-services-tab/
[client-output]: https://developers.whmcs.com/provisioning-modules/client-area-output/
[properties]: https://developers.whmcs.com/provisioning-modules/service-properties/
[log]: https://developers.whmcs.com/provisioning-modules/module-logging/
[module-hooks]: https://developers.whmcs.com/hooks/module-hooks/
[module-hooks-ref]: https://developers.whmcs.com/hooks-reference/module/
[modulecreate]: https://developers.whmcs.com/api-reference/modulecreate/
[class-service]: https://classdocs.whmcs.com/8.13/WHMCS/Service/Service.html
[class-queue]: https://classdocs.whmcs.com/8.13/WHMCS/Module/Queue.html
[services-tab]: https://docs.whmcs.com/8-13/clients/client-profile/products-services-tab/
[servers]: https://docs.whmcs.com/8-13/servers/servers/
[create-server]: https://docs.whmcs.com/8-13/servers/server-tutorials/create-a-server/
[orders]: https://docs.whmcs.com/8-13/orders/order-management/
[products]: https://docs.whmcs.com/8-13/products/products/
[addons]: https://docs.whmcs.com/8-13/products/configuration-options/product-addons/
[config-options-docs]: https://docs.whmcs.com/8-13/products/configuration-options/configurable-options/
[server-groups]: https://docs.whmcs.com/8-13/servers/server-groups/
[cart]: https://github.com/WHMCS/orderforms-standard_cart/blob/HEAD/configureproduct.tpl
[custom-fields]: https://docs.whmcs.com/8-13/clients/the-client-area/custom-fields/
[custom-modules]: https://docs.whmcs.com/8-13/customization/custom-modules/
[ordering]: https://docs.whmcs.com/8-13/system/general-settings/general-settings-ordering/
[automation]: https://docs.whmcs.com/8-13/system/automation/
[sso-admin]: https://docs.whmcs.com/8-13/system/authentication/single-sign-on/
[queue]: https://docs.whmcs.com/8-13/troubleshooting/module-queue/
[welcome]: https://docs.whmcs.com/8-13/troubleshooting/troubleshoot-email/unsent-welcome-emails/
[unknown-error]: https://docs.whmcs.com/8-13/troubleshooting/general-troubleshooting/module-command-unknown-errors/
[missing-module]: https://docs.whmcs.com/8-13/troubleshooting/troubleshoot-servers/product-module-missing-errors/
[missing-username]: https://docs.whmcs.com/8-13/troubleshooting/troubleshoot-servers/cpanel-servers/missing-username-errors/
[suspensions]: https://docs.whmcs.com/8-13/troubleshooting/troubleshoot-products-and-services/unexpected-service-suspensions/
[terminations]: https://docs.whmcs.com/8-13/troubleshooting/troubleshoot-products-and-services/unexpected-service-terminations/
[sample]: https://github.com/WHMCS/sample-provisioning-module/blob/master/modules/servers/provisioningmodule/provisioningmodule.php
[sample8]: https://github.com/WHMCS/sample-provisioning-module/issues/8
[sample20]: https://github.com/WHMCS/sample-provisioning-module/issues/20
[theme]: https://github.com/WHMCS/templates-twenty-one/blob/v8.13.9-release.1/clientareaproductdetails.tpl
[plesk]: https://github.com/WHMCS/whmcs-plugin
[devdocs96]: https://github.com/WHMCS/developer-docs/issues/96
[devdocs251]: https://github.com/WHMCS/developer-docs/issues/251
[multiportal1]: https://github.com/multiportal-io/whmcs-multiportal/issues/1
[pve122]: https://github.com/The-Network-Crew/Proxmox-VE-for-WHMCS/issues/122
[pve123]: https://github.com/The-Network-Crew/Proxmox-VE-for-WHMCS/issues/123
[pve130]: https://github.com/The-Network-Crew/Proxmox-VE-for-WHMCS/issues/130
[pve147]: https://github.com/The-Network-Crew/Proxmox-VE-for-WHMCS/issues/147
[pve206]: https://github.com/The-Network-Crew/Proxmox-VE-for-WHMCS/issues/206
[ninja]: https://github.com/Ninja-21-dev/WHMCS-provisioning-module-interaction-laravel/blob/HEAD/ModuleLog.txt
[cwispy19]: https://github.com/cwispy/ispcfg3/issues/19
[pterosync34]: https://github.com/wohahobg/pterosync/issues/34
[hivelocity22]: https://github.com/hivelocity/bare-metal-provisioning-module-for-whmcs/issues/22
[gogetssl263]: https://github.com/gogetssl/whmcs-addon/issues/263
[gogetssl-hash]: https://github.com/gogetssl/whmcs-addon/commit/4d8a5925
[solus68]: https://github.com/solusio/SolusVM-WHMCS-Module/issues/68
[insave2]: https://github.com/insavehosting/enhance-whmcs/pull/2
[panelalpha]: https://github.com/panelalpha/panelalpha-for-whmcs/blob/HEAD/docs/04-troubleshooting/common-problems.md
[gameap]: https://github.com/gameap/whmcs/blob/HEAD/modules/servers/gameap/hooks.php
[rackflow]: https://github.com/Kenzim/dcim
[topic-170973]: https://whmcs.community/topic/170973-paramsconfigoptions-array-empty-on-module_createaccount/
[topic-194061]: https://whmcs.community/topic/194061-html-entities-in-data-passed-to-hook/
[topic-233173]: https://whmcs.community/topic/233173-automatic-username-generation/
[topic-268209]: https://whmcs.community/topic/268209-hook-in-server-module-are-not-added/
[topic-282965]: https://whmcs.community/topic/282965-client-area-custom-functions-when-service-is-suspended/
[topic-283633]: https://whmcs.community/topic/283633-space-or-special-characters-in-the-hostname-breaking-the-auto-provisioning/
[topic-298106]: https://whmcs.community/topic/298106-order-accept-encountered-problems/
[topic-301508]: https://whmcs.community/topic/301508-provisioning-modules-single-sign-on/
