# WHMCS: the life of a service, and the local API

Spec for the simulator, versions 8.13 and 9.0. Checked on 2027-01-01. Where nothing is said, both versions are the same.

- **DOCUMENTED**: an official WHMCS page says it.
- **SEEN**: a public log, dump, module or WHMCS staff answer shows it.
- **ASSUMED**: nobody says it. It comes with the alternative ("Else") and what it would change for our module ("Breaks").

"Module" is `modules/servers/deplo`. Out of scope here: `$params` and return values, pages, themes, languages, database settings.

## 1. From order to active service

**L1. What an order creates.** A client record (if new), one service per product, an order and an invoice. The service and the order start as `Pending`. DOCUMENTED [docs: billing-logic](https://docs.whmcs.com/8-13/billing-and-invoicing/billing-logic/) [docs: order-statuses](https://docs.whmcs.com/8-13/orders/order-statuses/)

**L2. The four setup choices of a product** (`tblproducts.autosetup`). DOCUMENTED [docs: products](https://docs.whmcs.com/8-13/products/products/) [class: Product](https://classdocs.whmcs.com/8.13/WHMCS/Product/Product.html)

| Value | Text in WHMCS | Create runs |
| --- | --- | --- |
| `order` | as soon as an order is placed | at checkout, before any payment |
| `payment` | as soon as the first payment is received | when the first invoice becomes paid |
| `on` | when you manually accept a pending order | when staff accept the order |
| empty | do not automatically setup | only when staff click Create |

**L3. Payment.** Order of events: transaction saved, `AddTransaction` hook, balance updated, invoice `Paid`, `InvoicePaidPreEmail` hook, email, next due date moved forward by one cycle, `InvoicePaid` hook. DOCUMENTED [docs: billing-logic](https://docs.whmcs.com/8-13/billing-and-invoicing/billing-logic/)

**L4.** Changing an invoice to Paid by editing its status runs no automation. 9.0: an invoice that is not a draft cannot be edited, and corrections are credit or debit notes. DOCUMENTED [docs: billing-logic](https://docs.whmcs.com/8-13/billing-and-invoicing/billing-logic/) [docs 9.0: billing-logic](https://docs.whmcs.com/9-0/billing-and-invoicing/billing-logic/)

**L5. Where Create sits inside L3.** ASSUMED: after the due date is moved, before or around `InvoicePaid`. Else: before. Breaks: nothing, the module reads no dates.

**L6. The order stays `Pending` after payment and after a good Create**, until staff accept it. DOCUMENTED [docs: order-management](https://docs.whmcs.com/8-13/orders/order-management/); staff say the same SEEN [community: 239677](https://whmcs.community/topic/239677-accepting-unpaid-pending-orders/)

**L7. Accept Order** makes the order `Active` and runs Create for its services if "Run Module Create" is ticked. DOCUMENTED [docs: order-management](https://docs.whmcs.com/8-13/orders/order-management/). Staff can untick it to accept an unpaid order without Create. SEEN [community: 239677](https://whmcs.community/topic/239677-accepting-unpaid-pending-orders/)

**L8. `AcceptOrder` (API)** takes `orderid`, `serverid`, `serviceusername`, `servicepassword`, `registrar`, `sendregistrar`, `autosetup`, `sendemail`. `autosetup` overrides the product. Errors: `Order ID not found or Status not Pending`, or the message of the server or registrar. DOCUMENTED [dev: acceptorder](https://developers.whmcs.com/api-reference/acceptorder/)

**L9. `AddOrder` (API)** does not honour the "as soon as an order is placed" choice: `AcceptOrder` must follow. DOCUMENTED [dev: addorder](https://developers.whmcs.com/api-reference/addorder/)

**L10. Accepting an order whose service is already Active.** ASSUMED: Create is not run again. Else: it runs again. Breaks: nothing if Deplo answers a repeated `POST /services` with the existing service; the module then saves the IP again.

**L11. Create succeeds** (the module returns `success`): service `Active`, welcome email if the product has one, `AfterModuleCreate` hook. DOCUMENTED [dev: core-module-functions](https://developers.whmcs.com/provisioning-modules/core-module-functions/) [dev: module](https://developers.whmcs.com/hooks-reference/module/)

**L12. Create fails** (any other text): service stays `Pending`, staff get the "automatic provisioning has failed" email, the text goes into the Module Queue, `AfterModuleCreateFailed` fires. SEEN, staff reply [community: 298304](https://whmcs.community/topic/298304-clients-hosting-order-received-payment-but-automatic-provisioning-has-failed/); DOCUMENTED [blog: feature-spotlight-the-module-queue](https://blog.whmcs.com/133584/feature-spotlight-the-module-queue) [dev: module](https://developers.whmcs.com/hooks-reference/module/)

**L13. Accept Order when Create fails.** ASSUMED: the error is shown and the order stays `Pending`. Else: the order becomes `Active` with a `Pending` service. Breaks: nothing in code, but staff would see a different screen for every slow Create (see B5).

**L14. Cancel Order, Cancel & Refund, Set as Fraud.** Order becomes `Cancelled` or `Fraud`, the unpaid invoice is cancelled, and Terminate runs **only for the active services of the order**. The same page says the terminated product gets the status `Cancelled`. DOCUMENTED [docs: order-management](https://docs.whmcs.com/8-13/orders/order-management/)

**L15. A `Pending` service in such an order.** ASSUMED: its status becomes `Cancelled` or `Fraud` with no module call. Else: it stays `Pending`. Breaks: see B1; with the alternative, `service.ready` would also make it `Active`.

**L136. A `Suspended` service in such an order.** The page speaks only of active services. ASSUMED: its status changes with no module call, like L15. Else: it stays `Suspended`. Breaks: the service stays suspended in Deplo for ever, and nobody knows.

**L137. Hooks of a closed order.** `CancelOrder` and `FraudOrder` run with `orderid`, "prior to the change of status actually occurring". DOCUMENTED [dev: shopping cart](https://developers.whmcs.com/hooks-reference/shopping-cart/)

**L139. Two other ways to close an order.** The status menu in the page of the order runs no module command. SEEN, staff [community: 249749](https://whmcs.community/topic/249749-how-to-cancel-order-without-deleting-service/). Cancelling many orders at once changed only the order. SEEN [community: 301315](https://whmcs.community/topic/301315-bulk-orders-cancellation-is-not-effective/). An active service stays active in both systems.

**L16. Set Back to Pending** sets the order and all its services to `Pending`. No module call is mentioned. DOCUMENTED [docs: order-management](https://docs.whmcs.com/8-13/orders/order-management/)

**L17. Delete Order** deletes the order, its services and its invoice. By API only a `Cancelled` or `Fraud` order can be deleted. DOCUMENTED [docs: order-management](https://docs.whmcs.com/8-13/orders/order-management/) [dev: deleteorder](https://developers.whmcs.com/api-reference/deleteorder/)

**L18. Fraud check.** Over the limit, the order becomes `Fraud` by itself. Staff undo it with Set Back to Pending, which also makes the invoice unpaid again. DOCUMENTED [docs: fraud-protection](https://docs.whmcs.com/8-13/orders/fraud-protection/) [docs: order-management](https://docs.whmcs.com/8-13/orders/order-management/). Create not running on an order caught at checkout is ASSUMED. Else: with `order` setup it runs first. Breaks: nothing, L14 then terminates it.

**L19. Dates.** The first invoice is due on the order date, plus Order Grace Days if set. DOCUMENTED [docs: billing-logic](https://docs.whmcs.com/8-13/billing-and-invoicing/billing-logic/). ASSUMED: `regdate` and the first `nextduedate` are the order date, and payment moves only `nextduedate`. Else: accepting the order resets `regdate`. Breaks: nothing, the module reads neither.

**L20. Service statuses:** `Pending`, `Active`, `Completed`, `Suspended`, `Terminated`, `Cancelled`, `Fraud`. `Completed` is a one-time service, or one that reached its Recurring Cycles Limit. DOCUMENTED [docs: products-services-tab](https://docs.whmcs.com/8-13/clients/client-profile/products-services-tab/)

**L21. Invoices are made** for `Pending` and `Active` services, and for `Suspended` ones only with Continuous Invoice Generation. Never for `Completed`, `Cancelled`, `Terminated`. DOCUMENTED [docs: billing-logic](https://docs.whmcs.com/8-13/billing-and-invoicing/billing-logic/)

**L22. Quantity.** With "Multiple Services", 3 pieces make 3 services. With "Scaling Service", one service with `qty` = 3. Neither works together with configurable options. DOCUMENTED [docs: products](https://docs.whmcs.com/8-13/products/products/)

## 2. What runs by itself

### The cron

**L23.** `crons/cron.php` should run every 5 minutes. Daily tasks run once, at the first call inside the "Time of Day" hour (default 9:00). DOCUMENTED [docs: system-cron](https://docs.whmcs.com/8-13/system/automation/system-cron/) [docs: automation-settings](https://docs.whmcs.com/8-13/system/automation/automation-settings/)

**L24. Task order**, as listed by WHMCS, only the ones that touch a service. All are daily. DOCUMENTED as a list; that they run in this order is ASSUMED [docs: system-cron](https://docs.whmcs.com/8-13/system/automation/system-cron/)

1. `CreateInvoices`
2. `AddLateFees`
3. `ProcessCreditCardPayments`
4. `InvoiceReminders`
5. `CancellationRequests`
6. `AutoSuspensions`
7. `AutoTerminations`
8. `FixedTermTerminations`
9. `InvoiceAutoCancellation`
10. `UpdateServerUsage`

Else: another order. Breaks: nothing, each call to Deplo stands alone.

**L25.** One task can be run alone: `php cron.php do --AutoSuspensions`; also `all`, `skip`, `list`, and `-F` to force it. DOCUMENTED [docs: system-cron](https://docs.whmcs.com/8-13/system/automation/system-cron/)

**L26. Difference.** 9.0, and late 8.13 updates, refuse `cron.php` over HTTP (403) unless the address is allowed. The command line is not affected. DOCUMENTED [docs 9.0: system-cron](https://docs.whmcs.com/9-0/system/automation/system-cron/)

**L27. Hooks:** `PreCronJob`, `PreAutomationTask`, `PostAutomationTask`, `DailyCronJobPreEmail`, `DailyCronJob`, `AfterCronJob` (every call, not only the daily one). DOCUMENTED [dev: cron](https://developers.whmcs.com/hooks-reference/cron/)

### Suspension

**L28.** If Enable Suspension is on, the cron takes **`Active` and `Pending`** services whose next due date is Suspend Days old, calls `SuspendAccount`, and saves the reason `Overdue on Payment`. Hooks: `PreModuleSuspend`, then `AfterModuleSuspend` or `AfterModuleSuspendFailed`. Success gives status `Suspended`. DOCUMENTED [docs: billing-logic](https://docs.whmcs.com/8-13/billing-and-invoicing/billing-logic/)

**L29. Exact day.** The page wording is loose. ASSUMED: `nextduedate <= today - Suspend Days`. Else: one day later. Breaks: nothing.

**L30. Override Auto-Suspend** holds the suspension until the chosen date; `00/00/0000` means for ever. It also holds the automatic termination for non-payment. DOCUMENTED [docs: products-services-tab](https://docs.whmcs.com/8-13/clients/client-profile/products-services-tab/)

**L31.** If staff unsuspend by hand and the service is still overdue, the next daily cron suspends it again. SEEN, user answer [community: 161457](https://whmcs.community/topic/161457-behavior-after-unsuspend-a-customer/)

**L32. Log lines:** `Automated Task: Starting Overdue Suspensions`, `Cron Job: Suspending Service - Service ID: 1`. DOCUMENTED [docs: unexpected-service-suspensions](https://docs.whmcs.com/8-13/troubleshooting/troubleshoot-products-and-services/unexpected-service-suspensions/). Also `Module Suspend Successful - Service ID: 1`. SEEN [community: 345499](https://whmcs.community/topic/345499-intermittent-pending-status-in-whmcs-with-directadmin-integration/)

### Unsuspension

**L33. It happens at payment, not in the cron**, if Enable Unsuspension is on. DOCUMENTED [docs: billing-logic](https://docs.whmcs.com/8-13/billing-and-invoicing/billing-logic/). Staff (2009): only the invoices of that service count, and one paid invoice is enough. SEEN [community: 73325](https://whmcs.community/topic/73325-automatic-unsuspension-on-payment/)

**L34. The reason decides.** `Overdue on Payment` is unsuspended. **An empty reason is unsuspended too**: the page tells staff to leave it blank to have the service unsuspended after payment. Any other reason blocks it. DOCUMENTED [docs: products-services-tab](https://docs.whmcs.com/8-13/clients/client-profile/products-services-tab/) [docs: automation-settings](https://docs.whmcs.com/8-13/system/automation/automation-settings/)

**L35.** With Continuous Invoice Generation, paying a newer invoice does not unsuspend unless the next due date leaves the suspension range. DOCUMENTED [docs: billing-logic](https://docs.whmcs.com/8-13/billing-and-invoicing/billing-logic/)

**L36. The reason after Unsuspend.** ASSUMED: emptied. Else: kept, and hidden while Active. Breaks: see B3, an old `Overdue on Payment` would stay on a service we later suspend ourselves.

### Termination and cancellation

**L37.** If Enable Termination is on, the cron takes **`Active`, `Suspended` and `Pending`** services that are Termination Days overdue and calls `TerminateAccount`. Success gives `Terminated`. Log: `Cron Job: Terminating Service - Service ID: 1`. DOCUMENTED [docs: billing-logic](https://docs.whmcs.com/8-13/billing-and-invoicing/billing-logic/) [docs: unexpected-service-terminations](https://docs.whmcs.com/8-13/troubleshooting/troubleshoot-products-and-services/unexpected-service-terminations/)

**L38. Fixed term:** Terminate runs N days after `regdate` if the product says so. DOCUMENTED [docs: products](https://docs.whmcs.com/8-13/products/products/)

**L39. Cancellation request.** Made by the client, by staff (Auto-Terminate End of Cycle) or by `AddCancelRequest`. An immediate one is handled at the next daily cron, the other when the billing cycle ends (type names: L126). Hook `CancellationRequest`: `userid`, `relid`, `reason`, `type`. API errors: `Service ID Not Found`, `Existing Cancellation Request Exists`. DOCUMENTED [docs: cancellations](https://docs.whmcs.com/8-13/products/cancellations/) [dev: addcancelrequest](https://developers.whmcs.com/api-reference/addcancelrequest/) [dev: service](https://developers.whmcs.com/hooks-reference/service/)

**L40. What the cron does with it.** If the automation setting Cancellation Requests is on: `TerminateAccount`, then status **`Cancelled`**, not `Terminated`. If off: nothing, staff click Terminate and get `Terminated`. DOCUMENTED [docs: cancellations](https://docs.whmcs.com/8-13/products/cancellations/)

**L41. If that Terminate fails.** ASSUMED: the status does not change and the request is tried again the next day. Else: it becomes `Cancelled` anyway. Breaks: the service would live on in Deplo while WHMCS no longer bills it.

**L42. Unpaid invoice of a cancelled service.** 8.13 removes the line or cancels the invoice. 9.0 writes a credit note for the line. DOCUMENTED [docs: cancellations](https://docs.whmcs.com/8-13/products/cancellations/) [docs 9.0: cancellations](https://docs.whmcs.com/9-0/products/cancellations/)

**L43. Payment reversal** (chargeback) puts the next due date back. An automatic one suspends the service at once, a manual one at the next cron. DOCUMENTED [docs: payment-reversals](https://docs.whmcs.com/8-13/payments/payment-reversals/)

### Usage and failures

**L44. `UsageUpdate`** runs once a day **per server**, not per service, if Update Usage Statistics is on. Disabled servers are skipped. The module writes `tblhosting` itself. DOCUMENTED [dev: usage-update](https://developers.whmcs.com/provisioning-modules/usage-update/) [docs: servers](https://docs.whmcs.com/8-13/servers/servers/). Whether a server without services is called is ASSUMED yes. Else: skipped. Breaks: nothing.

**L45. Module Queue.** A failed action is listed there and **never retried from there by itself**; staff click Retry, Retry All or Mark Resolved. The same action run with success from the service page resolves the entry. DOCUMENTED [docs: module-queue](https://docs.whmcs.com/8-13/troubleshooting/module-queue/)

**L46. But suspensions and terminations are tried again every day**, because the cron finds the service again. DOCUMENTED [docs: automation-status](https://docs.whmcs.com/8-13/system/automation/automation-status/). That page also says "or other system actions", against L45. ASSUMED: a failed Create or ChangePackage is not retried. Else: Create is retried daily. Breaks: nothing if Deplo accepts the same order twice; the service would then become Active and the queue entry close by itself.

**L47.** An entry has service type `service`, the module name, the action with its function name (`CreateAccount`), the last error, a retry count and a completed flag. DOCUMENTED [dev: getmodulequeue](https://developers.whmcs.com/api-reference/getmodulequeue/) [class: Queue](https://classdocs.whmcs.com/8.13/WHMCS/Module/Queue.html). The error cannot be null: a module that returned null broke the insert. SEEN [community: 276405](https://whmcs.community/topic/276405-auto-suspendunsuspend-is-not-work/)

**L48. Setting `Active` with `UpdateClientProduct` does not close the entry.** ASSUMED. Else: it does. Breaks: nothing in code; staff would have less to clean (B5).

## 3. Upgrades and downgrades

**L49. Flow.** An upgrade is an order with a pro rata invoice. The change is made, and `ChangePackage` called, **when that order is paid**, whether the client or staff made it. The next due date does not move (free to paid: one cycle from that day). DOCUMENTED [docs: upgrades-and-downgrades](https://docs.whmcs.com/8-13/products/upgrades-and-downgrades/) [dev: supported-functions](https://developers.whmcs.com/provisioning-modules/supported-functions/)

**L50. One call for each changed configurable option.** WHMCS staff, 2022: `ChangePackage` is "invoked for each line item of upgrade"; before each call the service is updated with that one item and read again. Two changed options give two calls: first with one new value, then with both. SEEN [community: 319409](https://whmcs.community/topic/319409-why-does-_changepackage-run-twice/)

**L51. A change of product** is one call, with the new product settings already in the data. The two kinds are separate orders (`type` is `product` or `configoptions`). DOCUMENTED [dev: upgradeproduct](https://developers.whmcs.com/api-reference/upgradeproduct/); "already saved" follows from L50.

**L52. A failed `ChangePackage` after payment.** ASSUMED: WHMCS keeps the new product or option, and the error goes to the Module Queue. Else: the old values come back. Breaks: with the first, WHMCS shows and bills the new plan while Deplo runs the old one until staff retry.

**L53. Who can ask.** Clients: only the paths set on the product. Staff: any product. DOCUMENTED [docs: upgrade-or-downgrade-a-service](https://docs.whmcs.com/8-13/products/service-tutorials/upgrade-or-downgrade-a-service/). With an unpaid invoice on the service, staff can and clients cannot. SEEN, WHMCS support quoted [community: 315115](https://whmcs.community/topic/315115-admin-handling-upgrades-of-configurable-options-with-an-unpaid-invoice/)

**L54. Unpaid upgrade.** If the renewal invoice is made first, the upgrade order is cancelled. DOCUMENTED [docs: upgrades-and-downgrades](https://docs.whmcs.com/8-13/products/upgrades-and-downgrades/)

**L55. Downgrade that costs nothing.** ASSUMED: done at once, no payment step. Else: it waits for staff. Breaks: nothing.

**L56. By hand.** Staff change the product or an option on the service page and save: **the module is not called**. They must click Change Package, which is one call with everything. DOCUMENTED [docs: upgrade-or-downgrade-a-service](https://docs.whmcs.com/8-13/products/service-tutorials/upgrade-or-downgrade-a-service/); one call SEEN [community: 319409](https://whmcs.community/topic/319409-why-does-_changepackage-run-twice/)

**L57. Hooks:** `AfterProductUpgrade` and `AfterConfigOptionsUpgrade` (`upgradeid`), `PreUpgradeCheckout`, `PreModuleChangePackage`, `AfterModuleChangePackage`, `AfterModuleChangePackageFailed`. DOCUMENTED [dev: everything-else](https://developers.whmcs.com/hooks-reference/everything-else/) [dev: module](https://developers.whmcs.com/hooks-reference/module/)

**L58. Difference.** 9.0 checks resources before a change to prevent overages (WHMCS-21795). DOCUMENTED [changes: 9-0-change-log](https://docs.whmcs.com/releases/9-0/9-0-change-log/). ASSUMED that it concerns only modules that report usage metrics. Else: a downgrade may be refused before the module is asked. Breaks: nothing.

## 4. What staff can do by hand

| # | Action | Reaches the module? | Mark and source |
| --- | --- | --- | --- |
| **L59** | Create, Suspend, Unsuspend, Terminate, Change Package, custom buttons | Yes. Status changes only if the answer is `success`. Custom buttons: ASSUMED no change of status. Else: none known. Breaks: nothing, ours sets it itself | DOCUMENTED [dev: core-module-functions](https://developers.whmcs.com/provisioning-modules/core-module-functions/) [dev: custom-functions](https://developers.whmcs.com/provisioning-modules/custom-functions/) |
| **L60** | Change the status in the form and save | No. Hooks `PreServiceEdit`, `ServiceEdit`, `PreAdminServiceEdit`, `AdminServiceEdit` fire | SEEN, a user tested it in 2012 [community: 177865](https://whmcs.community/topic/177865-cancelled-accounts-not-removed-from-server/); hooks DOCUMENTED [dev: service](https://developers.whmcs.com/hooks-reference/service/) |
| **L61** | Move the service to another client | No. `userid` changes, old invoices stay with the old client | DOCUMENTED [docs: transfer-a-service-to-another-client](https://docs.whmcs.com/8-13/products/service-tutorials/transfer-a-service-to-another-client/) |
| **L62** | Change the server of a service | ASSUMED no, as L60. Else: nothing known. Breaks: callbacks of the old Deplo are then ignored, and the new one does not know the service | none found |
| **L63** | Delete the service | No, "will not perform any action on the server". Hook `ServiceDelete` fires | DOCUMENTED [docs: products-services-tab](https://docs.whmcs.com/8-13/clients/client-profile/products-services-tab/) [dev: service](https://developers.whmcs.com/hooks-reference/service/) |
| **L64** | Close or delete the client | ASSUMED no: statuses change or rows go. Hooks `ClientClose`, `PreDeleteClient` fire (DOCUMENTED). Else: Terminate for each service. Breaks: see B8 | [dev: client](https://developers.whmcs.com/hooks-reference/client/) [class: Client](https://classdocs.whmcs.com/8.13/WHMCS/User/Client.html) |
| **L65** | Delete a server that has services | Refused: `You cannot delete a server while hosting accounts are still assigned to it` | DOCUMENTED [docs: server-deletion-errors](https://docs.whmcs.com/8-13/troubleshooting/troubleshoot-servers/server-deletion-errors/) |

**L66. Same actions by API:** `ModuleCreate`, `ModuleSuspend` (with `suspendreason`), `ModuleUnsuspend`, `ModuleTerminate`, `ModuleChangePackage`, `ModuleCustom` (`func_name`). Errors: `Service ID is required`, `Service ID not found`, `Service not assigned to a module`, or the text of the module. DOCUMENTED [dev: modulecreate](https://developers.whmcs.com/api-reference/modulecreate/) [dev: modulesuspend](https://developers.whmcs.com/api-reference/modulesuspend/)

## 5. Local API

**L67. Call.** `localAPI($command, $values, $admin)`. The admin name is optional since 7.2. Answer: an array with `result` = `success`, or `error` and `message`. DOCUMENTED [dev: internal-api](https://developers.whmcs.com/api/internal-api/)

**L68. Without an admin name.** From a hook it works: a public `ClientEdit` hook does it. SEEN [github: sitearrow/whmcshooks](https://github.com/sitearrow/whmcshooks). The admin name is optional since 7.2, also in a file that only includes `init.php`. DOCUMENTED [dev: internal-api](https://developers.whmcs.com/api/internal-api/), staff [requests](https://requests.whmcs.com/idea/remove-the-required-admin-parameter-from-localapi). If it failed for lack of an admin: Breaks: every event of Deplo would answer 500 and nothing would become Active.

**L69. Unknown parameters are ignored without an error.** `GetClientsProducts` with a `status` filter returned everything. SEEN [community: 295318](https://whmcs.community/topic/295318-passing-parameter-to-internal-api/). For the other commands ASSUMED. Else: an error. Breaks: nothing, we send only documented ones.

### GetConfigurationValue

**L70.** Takes `setting`; returns `result`, `setting`, `value`. The `SystemURL` example **ends with a slash**. Errors: `Parameter setting is required`, `Invalid name for parameter setting`. DOCUMENTED [dev: getconfigurationvalue](https://developers.whmcs.com/api-reference/getconfigurationvalue/)

### GetClientsProducts

**L71. Takes** `limitstart` (0), `limitnum` (25), `clientid`, `serviceid`, `pid`, `domain`, `username2`. **Returns** `result`, the filters repeated (`clientid`, `serviceid`, `pid`, `domain`), `totalresults`, `startnumber`, `numreturned`, and `products.product[]`. DOCUMENTED [dev: getclientsproducts](https://developers.whmcs.com/api-reference/getclientsproducts/)

**L72. Fields of a product**, strings in the example: `id`, `qty` (since 8.12), `clientid`, `orderid`, `ordernumber`, `pid`, `regdate`, `name`, `translated_name`, `groupname`, `translated_groupname`, `domain`, `dedicatedip`, `serverid`, `servername`, `serverip`, `serverhostname`, `suspensionreason`, `firstpaymentamount`, `recurringamount`, `paymentmethod`, `paymentmethodname`, `billingcycle`, `nextduedate`, `status`, `username`, `password`, `subscriptionid`, `promoid`, `overideautosuspend`, `overidesuspenduntil`, `ns1`, `ns2`, `assignedips`, `notes`, `diskusage`, `disklimit`, `bwusage`, `bwlimit`, `lastupdate`, `customfields.customfield[]`, `configoptions.configoption[]` (`id`, `option`, `type`, `value`). Names differ from the table: `clientid` is `userid`, `serverid` is `server`, `suspensionreason` is `suspendreason`. DOCUMENTED [dev: getclientsproducts](https://developers.whmcs.com/api-reference/getclientsproducts/) [changes: 8-12-change-log](https://docs.whmcs.com/releases/8-12/8-12-change-log/)

**L73. Numbers in a local call** may be int or string. ASSUMED string, as in the example. Else: int. Breaks: nothing, we cast.

**L74. Unknown `serviceid`.** ASSUMED: `success`, `totalresults` 0, empty `products`. Else: `products` is an empty string, or the whole list comes back. Breaks: nothing, the module checks the id of what it gets.

### UpdateClientProduct

**L75. Takes** `serviceid` and any of `pid`, `serverid`, `regdate`, `nextduedate`, `terminationdate`, `domain`, `firstpaymentamount`, `recurringamount`, `paymentmethod`, `billingcycle`, `subscriptionid`, `status`, `notes`, `serviceusername`, `servicepassword`, `overideautosuspend` (`on`/`off`), `overidesuspenduntil`, `ns1`, `ns2`, `dedicatedip`, `assignedips`, `diskusage`, `disklimit`, `bwusage`, `bwlimit`, **`suspendreason`**, `promoid`, `unset`, `autorecalc`, `customfields`, `configoptions`. **Returns** `result`, `serviceid`. Error: `Service ID Not Found`. DOCUMENTED [dev: updateclientproduct](https://developers.whmcs.com/api-reference/updateclientproduct/)

**L76. `unset`** is a list of fields to empty: `domain`, `serviceusername`, `servicepassword`, `subscriptionid`, `ns1`, `ns2`, **`dedicatedip`**, `assignedips`, `notes`, `suspendreason`. DOCUMENTED [dev: updateclientproduct](https://developers.whmcs.com/api-reference/updateclientproduct/)

**L77. It writes the record and does not call the module**, also with `status`. ASSUMED, because the `Module…` commands exist for that. Else: `status` = `Terminated` would call Terminate. Breaks: our callback would call Deplo back while Deplo waits for the answer.

**L78. Nothing to change** (same values, or only `serviceid`). ASSUMED `success`. Else: an error. Breaks: `Service::save` would fail on every second Create, Change Package and address event.

**L79. `status` changes nothing else**: no reason, no termination date, no email. ASSUMED. Else: `Terminated` also fills `termination_date`. Breaks: nothing.

**L80. Hooks of `UpdateClientProduct`.** ASSUMED: none of ours matters, whether `ServiceEdit` fires or not. Else: same. Breaks: nothing, we hook only `ClientEdit`.

**L81. A status that does not exist.** ASSUMED: refused by the database or saved empty. Else: an API error. Breaks: nothing, we send only real ones.

### SendEmail

**L82. Takes** `messagename`, or `customtype` + `customsubject` + `custommessage`, with `id` and `customvars`. `customtype`: `general`, `product`, `domain`, `invoice`, `support`, `affiliate`. For `product`, `id` is the **service** id. DOCUMENTED [dev: sendemail](https://developers.whmcs.com/api-reference/sendemail/)

**L83. Errors:** `You must provide either an existing email template name or a custom message type`, `Invalid message type provided`, `A subject is required for a custom message`, `A message body is required for a custom message`, `The custom variables you provided are invalid.`, `A related ID is required`, `Email Template not found`, `Email Template is disabled`, `Sending Failed. Please see documentation.` The last covers a wrong id, a body that is empty after Smarty, a hook that stopped the email, and a mail server error. DOCUMENTED [dev: sendemail](https://developers.whmcs.com/api-reference/sendemail/)

**L84.** `messagename` together with `customtype` did not send on 8.13.1. We send only the second. SEEN [community: 351173](https://whmcs.community/topic/351173-having-trouble-with-sendemail-localapi-request/)

**L85. `customvars`** is called an array, but every example passes `base64_encode(serialize($array))`. That form works. DOCUMENTED [dev: sendemail](https://developers.whmcs.com/api-reference/sendemail/)

**L86. Body.** Custom text goes through Smarty with the service variables plus ours, and gets the global header, footer and style. DOCUMENTED [class: Message](https://classdocs.whmcs.com/8.13/WHMCS/Mail/Message.html); SEEN [community: 302017](https://whmcs.community/topic/302017-sendmail-function-not-working-with-hook/)

**L87. Language.** WHMCS picks a translation only for templates. A custom text is sent as given, so the module must choose the language. Follows from [docs: email-templates](https://docs.whmcs.com/8-13/system/email/email-templates/); ASSUMED for custom text. Else: none likely. Breaks: nothing.

**L88. Smarty policy in emails.** Allowed modifiers: `escape`, `count`, `urlencode`, `ucfirst`, `date_format`. Allowed functions: `isset`, `empty`, `count`, `sizeof`, `in_array`, `is_array`, `time`, `nl2br`. Not allowed: `{block}`, `{function}`, `{include}`, static classes, streams, super globals. A break gives `Smarty Error: Not allowed by security policy` in the log and no email. DOCUMENTED [docs: smarty-security-policy](https://docs.whmcs.com/8-13/system/php/smarty-security-policy/) [docs: smarty-policy-errors](https://docs.whmcs.com/8-13/troubleshooting/troubleshoot-email/smarty-policy-errors/). Difference, for all templates: 8.13 still has `{php}` and `{include_php}` but calls them deprecated; the 9.0 policy forbids them and `{fetch}`. DOCUMENTED [docs 9.0: smarty-security-policy](https://docs.whmcs.com/9-0/system/php/smarty-security-policy/)

**L89. Disabled template** concerns only `messagename`: `Email Template is disabled`. DOCUMENTED [dev: sendemail](https://developers.whmcs.com/api-reference/sendemail/)

**L90. Email preferences.** A client can turn off the types general, invoice, support, product, domain, affiliate. Only Email Verification and Password Reset are always sent. DOCUMENTED [docs: general-settings-other](https://docs.whmcs.com/8-13/system/general-settings/general-settings-other/) [docs: profile-tab](https://docs.whmcs.com/8-13/clients/client-profile/profile-tab/)

**L91. Our email to a client who turned off `product`.** The activity log says "No recipients provided for message". DOCUMENTED [docs: no-recipients-errors](https://docs.whmcs.com/9-0/troubleshooting/troubleshoot-email/no-recipients-errors/). `localAPI` answered `success` to a user who had that line. SEEN [community: 299860](https://whmcs.community/topic/299860-problem-with-custom-email-template/); ASSUMED the same for our kind of email. Else: `Sending Failed…`. The module reads `email_preferences` first and tells the staff.

**L138. Contacts.** Contacts with the category Product get a copy of these emails, the activation link too. DOCUMENTED [docs: contacts-tab](https://docs.whmcs.com/9-1/clients/client-profile/contacts-tab/)

**L92. Sent emails are stored** in `tblemails` with their text and shown to staff on the client's Emails tab; only password reset and email verification are left out. DOCUMENTED [docs: emails-tab](https://docs.whmcs.com/8-13/clients/client-profile/emails-tab/). That the client sees ours in their email history is ASSUMED. Else: staff only. Breaks: nothing, but the activation link can be read there until used.

**L93. Hooks:** `EmailPreSend` (`messagename`, `relid`, `mergefields`; returning `abortsend` stops it, log `Email Send Aborted By Hook`), `EmailPreLog`. DOCUMENTED [dev: everything-else](https://developers.whmcs.com/hooks-reference/everything-else/) [docs: sending-aborted-by-hook](https://docs.whmcs.com/8-13/troubleshooting/troubleshoot-email/sending-aborted-by-hook/)

### DecryptPassword

**L94.** Takes `password2`; returns `result`, `password`. DOCUMENTED [dev: decryptpassword](https://developers.whmcs.com/api-reference/decryptpassword/). Meant for service and server passwords, not for logins. SEEN, staff [community: 290793](https://whmcs.community/topic/290793-decryptpassword-api-broken/)

**L95. Text that is not encrypted** gives `success` and garbage bytes. SEEN [community: 271649](https://whmcs.community/topic/271649-decrypt-password-api-not-working/)

**L96. HTML in the result.** ASSUMED: none for a key made of letters, digits, `_` and `-`. Else: `&` comes back as `&amp;`. Breaks: nothing, unless the key has such characters.

### GetClientsDetails

**L97. Takes** `clientid` or `email`, and `stats`. **Returns** the fields twice: at the top level (deprecated) and in `client`. Errors: `Either clientid Or email Is Required`, `Client Not Found`. DOCUMENTED [dev: getclientsdetails](https://developers.whmcs.com/api-reference/getclientsdetails/)

**L98. `client`** has: `client_id`, `id`, `userid`, `owner_user_id`, `uuid`, `firstname`, `lastname`, `fullname`, `companyname`, `email`, address fields, `countrycode`, `phonenumber`, `tax_id`, `email_preferences`, `currency`, `groupid`, `status`, `credit`, `language`, `lastlogin`, `customfields[]`, `users.user[]`. **`language` is an empty string** if the client never chose one. DOCUMENTED [dev: getclientsdetails](https://developers.whmcs.com/api-reference/getclientsdetails/)

## 6. Hooks

**L99. Loading.** `hooks.php` of a server module is found when a product that uses it is saved ("Save Changes" on Module Settings). A hook file added to a module already in use needs that save. DOCUMENTED [dev: module-hooks](https://developers.whmcs.com/hooks/module-hooks/) [docs: troubleshooting-hooks](https://docs.whmcs.com/8-13/troubleshooting/troubleshoot-customizations/troubleshooting-hooks/)

**L100. Order.** `add_hook($point, $priority, $function)`: the priority sets the order. DOCUMENTED [dev: priority](https://developers.whmcs.com/hooks/priority/). Lower numbers first: ASSUMED. Else: higher first. Breaks: nothing, we have one hook.

**L101. Module hooks.** `PreModule…` gets `params` and can stop the action by returning `abortcmd` => true. `AfterModule…` gets `params`. `AfterModule…Failed` gets `params` and `failureResponseMessage`. DOCUMENTED [dev: module](https://developers.whmcs.com/hooks-reference/module/)

### ClientEdit

**L102. When:** a client is changed in the client area, the admin area or by API. DOCUMENTED [dev: client](https://developers.whmcs.com/hooks-reference/client/). One user reports it did not fire in the client area; WHMCS sent them to support. SEEN [github: WHMCS/developer-docs/issues/110](https://github.com/WHMCS/developer-docs/issues/110)

**L103. Variables:** `userid`, `uuid`, `firstname`, `lastname`, `companyname`, `email`, `address1`, `address2`, `city`, `state`, `postcode`, `country`, `phonenumber`, `currency`, `notes`, `status`, `taxexempt`, `latefeeoveride`, `overideduenotices`, `separateinvoices`, `disableautocc`, `emailoptout`, `marketing_emails_opt_in`, `overrideautoclose`, `language`, `billingcid`, `groupid`, `allow_sso`, `authmodule`, `authdata`, `email_verified`, `isOptedInToMarketingEmails`, `email_preferences`, `olddata`. DOCUMENTED [dev: client](https://developers.whmcs.com/hooks-reference/client/). Custom fields are only inside `olddata`. SEEN [community: 273205](https://whmcs.community/topic/273205-clientadd-and-clientedit-hook-access-to-custom-field/)

**L104. `olddata`** is an array; its keys are not documented. Public modules read `client_id`, `email`, `firstname`, `lastname`, `country` from it, so it looks like `client` of L98. SEEN [github: wohahobg/PteroSync](https://github.com/wohahobg/PteroSync) [community: 292894](https://whmcs.community/topic/292894-auto-recalculate-product-prices-when-client-changes-country/)

**L105. Values are HTML encoded** (`&` arrives as `&amp;`), and the table holds the same. SEEN in 2012, by one developer; another user, not WHMCS, called it expected [community: 194061](https://whmcs.community/topic/194061-html-entities-in-data-passed-to-hook/). Still true in 8.13 and 9.0, for quotes (`&#039;`) and in `olddata`: ASSUMED. Else: plain text. Breaks: almost nothing, decoding plain text changes only names that contain something like `&amp;`.

**L106. Part of the fields changed by API.** ASSUMED: the hook still gets all fields. Else: only those sent. Breaks: without `firstname` and `lastname` the module sends Deplo an empty name and PHP warns.

**L107. Client is not user.** Since 8.0 a person logs in as a *user*; the client has its own name and email. Changing one does not change the other. DOCUMENTED [docs: match-user-and-client-details](https://docs.whmcs.com/8-13/clients/client-management-tutorials/match-user-and-client-details/). The user has its own hook, `UserEdit`. DOCUMENTED [dev: user](https://developers.whmcs.com/hooks-reference/user/). So a new login email does not fire `ClientEdit`.

## 7. Tables

**How sure.** Columns and types below are SEEN in one automatic dump of a real 8.x database (2022): [github: fleio/whmcs2fleio](https://github.com/fleio/whmcs2fleio), file `whmcs_models.py`. The properties in the official class pages ([class: Service](https://classdocs.whmcs.com/8.13/WHMCS/Service/Service.html) and others) agree where they overlap. What is **not** sure:

- **L108.** Columns added after 2022 are missing. ASSUMED that none matters to us. Else: a new required column. Breaks: only inserts made by the simulator itself.
- **L109.** The dump shows an enum as a length and every whole number as int. Defaults are not shown. ASSUMED: text columns have no default, empty dates are `0000-00-00`. Else: null. Breaks: nothing in the module.
- **L110.** `created_at` and `updated_at` exist on most tables (DOCUMENTED [docs 6.0: Version_6.0_Database_Changes](https://web.archive.org/web/2020/https://docs.whmcs.com/Version_6.0_Database_Changes)) and are left out below.

Every table has `id` unless noted. "n" means it can be null. `money` is decimal(16,2).

| # | Table | Columns |
| --- | --- | --- |
| **L111** | `tblhosting` | int: `userid`, `orderid`, `packageid`, `server`, `qty` (unsigned), `promoid`, `promocount` n, `overideautosuspend`, `diskusage`, `disklimit`, `bwusage`, `bwlimit`. date: `regdate`, `nextduedate` n, `nextinvoicedate`, `termination_date`, `completed_date`, `overidesuspenduntil`. datetime: `lastupdate`. money: `firstpaymentamount`, `amount`. text: `domain`, `paymentmethod`, `billingcycle`, `username`, `password`, `notes`, `subscriptionid`, `suspendreason`, `dedicatedip`, `assignedips`, `ns1`, `ns2`. enum: `domainstatus` (values of L20) |
| **L112** | `tblclients` | text: `firstname`, `lastname`, `companyname`, `email`, `address1`, `address2`, `city`, `state`, `postcode`, `country`, `phonenumber`, `password`, `authmodule`, `authdata`, `defaultgateway`, `notes`, `securityqans`, `ip`, `host`, `language`, `pwresetkey`, `email_preferences` n, old card and bank fields. varchar: `uuid` 255, `tax_id` 128. money: `credit`. int: `currency`, `taxexempt`, `latefeeoveride`, `overideduenotices`, `separateinvoices`, `disableautocc`, `billingcid`, `securityqid`, `groupid`, `emailoptout`, `marketing_emails_opt_in`, `overrideautoclose`, `allow_sso`, `email_verified`. `datecreated` date, `lastlogin` datetime n, `pwresetexpiry` datetime. enum: `status` (`Active`, `Inactive`, `Closed`) |
| **L113** | `tblservers` | text: `name`, `ipaddress`, `assignedips`, `hostname`, `noc`, `statusaddress`, `nameserver1` to `5`, `nameserver1ip` to `5ip`, `type`, `username`, `password` (encrypted), `accesshash`, `secure` (`on` or empty). money: `monthlycost`. int: `maxaccounts`, `port` n, `active`, `disabled` |
| **L114** | `tblservergroups` | `name` text, `filltype` int |
| **L115** | `tblservergroupsrel` | `groupid` int, `serverid` int |
| **L116** | `tblproducts` | text: `type` (`hostingaccount`, `reselleraccount`, `server`, `other`), `name`, `description`, `paytype` (`free`, `onetime`, `recurring`), `subdomain`, `autosetup` (L2), `servertype` (module name), `configoption1` to `24`, `freedomain`, `freedomainpaymentterms`, `freedomaintlds`, `billingcycleupgrade`, `affiliatepaytype`. varchar: `slug` 128, `overagesenabled` 10. int: `gid`, `hidden`, `showdomainoptions`, `welcomeemail`, `stockcontrol`, `qty`, `proratabilling`, `proratadate`, `proratachargenextmonth`, `allowqty`, `servergroup`, `recurringcycles`, `autoterminatedays`, `autoterminateemail`, `configoptionsupgrade`, `upgradeemail`, `overagesdisklimit`, `overagesbwlimit`, `tax`, `affiliateonetime`, `order`, `retired`, `is_featured`. decimal(6,4): `overagesdiskprice`, `overagesbwprice`. money: `affiliatepayamount`. Newer versions also have a short description, tagline and colour |
| **L117** | `tblproductconfiggroups` | `name` text, `description` text |
| **L118** | `tblproductconfiglinks` | `gid` int, `pid` int |
| **L119** | `tblproductconfigoptions` | `gid` int, `optionname` text, `optiontype` text, `qtyminimum` int, `qtymaximum` int, `order` int, `hidden` int. ASSUMED `optiontype`: 1 dropdown, 2 radio, 3 yes/no, 4 quantity. Else: other numbers. Breaks: nothing |
| **L120** | `tblproductconfigoptionssub` | `configid` int, `optionname` text, `sortorder` int, `hidden` int |
| **L121** | `tblhostingconfigoptions` | `relid` (service), `configid`, `optionid`, `qty`, all int |
| **L122** | `tblorders` | `ordernum` bigint; int: `userid`, `contactid`, `requestor_id`, `admin_requestor_id`, `invoiceid`; `date` datetime; `amount` money; text: `nameservers`, `transfersecret`, `renewals`, `promocode`, `promotype`, `promovalue`, `orderdata`, `paymentmethod`, `status`, `ipaddress`, `fraudmodule`, `fraudoutput`, `notes` |
| **L123** | `tblinvoices` | int: `userid`, `paymethodid` n; text: `invoicenum`, `status`, `paymentmethod`, `notes`; `date` and `duedate` date n; datetime: `datepaid`, `last_capture_attempt`, `date_refunded`, `date_cancelled`; money: `subtotal`, `credit`, `tax`, `tax2`, `total`; decimal(10,3): `taxrate`, `taxrate2`. 9.0 adds `tblbillingnotes` and `tblbillingnoteitems`, SEEN in an invented demo database that a public tool reads [github: cPFence/clientfence](https://github.com/cPFence/clientfence) |
| **L124** | `tblinvoiceitems` | int: `invoiceid`, `userid`, `relid`, `taxed`; `type` varchar(30) (`Hosting` for a service, ASSUMED); `amount` money; `duedate` date n; text: `description`, `paymentmethod`, `notes` |
| **L125** | `tblupgrades` | int: `userid`, `orderid`, `relid`, `days_remaining`, `total_days_in_cycle`; enum: `type` (longest value 13 letters: `configoptions`; the other is `package`, ASSUMED), `status` (longest 9: `Pending`, `Completed`), `paid` (`Y`/`N`); `date` date; text: `originalvalue`, `newvalue`; `new_cycle` varchar(30); money: `amount`, `credit_amount`, `new_recurring_amount`, `recurringchange` |
| **L126** | `tblcancelrequests` | `date` datetime, `relid` int, `reason` text, `type` text. The API says `Immediate` and `End of Billing Period` [dev: addcancelrequest](https://developers.whmcs.com/api-reference/addcancelrequest/); the class page says `Immediately` and `End of Billing Cycle` [class: CancellationRequest](https://classdocs.whmcs.com/8.13/WHMCS/Service/CancellationRequest.html). The sources disagree; ASSUMED the API is right. Else: the class page. Breaks: nothing |
| **L127** | `tblconfiguration` | `setting` varchar(64) unique, `value` text. `id` not sure |
| **L128** | `tblmodulelog` | `date` datetime; text: `module`, `action`, `request`, `response`, `arrdata` |
| **L129** | `tblactivitylog` | `date` datetime; text: `description`, `user`, `ipaddr`; int: `userid` (the client), `user_id`, `admin_id` |
| **L130** | `tblemails` | int: `userid`, `pending`, `failed`, `retry_count`, `campaign_id`; text: `subject`, `message`, `to` n, `cc` n, `bcc` n, `attachments` n, `message_data` n; `date` datetime n; `failure_reason` varchar(250) |
| **L131** | `tblemailtemplates` | text: `type`, `name`, `subject`, `message`, `attachments`, `fromname`, `fromemail`, `language`, `copyto`, `blind_copy_to`; int: `disabled`, `custom`, `plaintext` |
| **L132** | `tblmodulequeue` | varchar: `service_type` 20, `module_name` 64, `module_action` 64; `service_id` int; `last_attempt` datetime; `last_attempt_error` text, never null; `num_retries` smallint; `completed` int. Public modules insert the same columns [github: openprovider/Openprovider-WHMCS-domains](https://github.com/openprovider/Openprovider-WHMCS-domains) |
| **L133** | `tbladdonmodules` | `module`, `setting`, `value`, all text. Not used by us |
| **L134** | `tblhostingaddons` | A product addon that was sold. int: `orderid`, `hostingid`, `addonid`, `userid`, `server`, `qty` (unsigned). text: `name`, `billingcycle`, `tax`, `paymentmethod`, `notes`. varchar: `subscriptionid` 128. money: `firstpaymentamount`, `setupfee`, `recurring`. date: `regdate`, `nextduedate` n, `nextinvoicedate`, `termination_date`, `proratadate`. enum: `status` (values of L20) |
| **L135** | `tblbannedips` | `ip` text, `reason` text, `expires` datetime |

## ASSUMED facts that matter most to our module

Check these first on the day a real WHMCS is at hand.

1. **L91**: what `SendEmail` answers when the client turned off product emails.
2. **L68**: local API from `callback.php` without an admin name.
3. **L78**: `UpdateClientProduct` with nothing to change answers `success`.
4. **L77**: `UpdateClientProduct` with a status does not call the module.
5. **L15**: what happens to a `Pending` service when its order is cancelled or marked as fraud.
6. **L52**: whether WHMCS keeps the new plan when `ChangePackage` fails.
7. **L106**: whether `ClientEdit` always has the first and last name.
8. **L41**: whether a failed Terminate keeps the cancellation request open.
9. **L64**: whether closing a client reaches the module.

## In the simulator

`schema.sql` has the tables, `Shop.php` orders, payments, upgrades and edits (sections 1, 3, 4, 6), `Cron.php` the cron (2), `Api.php` the local API (5).

- **Both ways**, one at a time, in every test that meets them: L10, L13, L15, L36, L41, L52, L74, L77, L78, L91, L106, L136.
- **L68 is not one of them:** if a callback could not use the API, nothing could work. One test checks that Deplo then hears an error.
- **Not simulated:** real payment gateways, credit, taxes, pro rata amounts, late fees, the emails of WHMCS itself, the fraud check, credit notes of 9.0, payment reversals (L43), the date of Override Auto-Suspend, domains.

## Bugs and risks already seen in the module

Found on 2027-01-01 by reading the module against the facts above. **Since then:** B1, B2, B4 and B10 are fixed, and B5 no longer
leaves a queue entry. B3: Deplo itself refuses to start what its staff suspended. B6 works, one call after the other. B7 and B8 are in the
README. B9 is as described: the error comes back every day until the service is ready or the order is closed.

- **B1. Order cancelled while Deplo is still preparing.** Terminate runs only for active services (L14), ours is `Pending`, so Deplo is never told. Later `service.ready` still emails the activation link, and the server runs without being billed. `lib/Callback.php`, case `service.ready`.
- **B2. An email that cannot be sent undoes the activation.** `service.ready` saves the IP, sets `Active` and sends the email in one database transaction. If `SendEmail` answers an error (mail server down, a hook that stops it, perhaps L91), all is rolled back, Deplo gets a 500, and the service stays `Pending`. For a client who turned off product emails this could last for ever. `lib/Callback.php`, `once` and `apply`.
- **B3. Suspension without a reason.** When Deplo itself suspends, and with "Cancel the closure", the module sets `Suspended` with no `suspendreason`. WHMCS lifts such a suspension at the next payment (L34). Someone suspended for abuse could pay and be back. Send `suspendreason` with a text of ours.
- **B4. `Cancelled` overwritten by `Terminated`.** The cron and Cancel Order leave `Cancelled` (L14, L40). When Deplo later sends `service.deleted`, the module writes `Terminated`. `state_changed` does not look at the present status either, so it can turn a `Cancelled` or `Fraud` service `Active`. Leave closed services alone.
- **B5. "Deplo is preparing this service" is a failure for WHMCS** (L12). Each Create over 10 seconds makes a staff email "provisioning has failed" and a Module Queue entry that probably stays open (L48). If staff press Retry it is harmless only if Deplo accepts the same order twice. The WHMCS welcome email is never sent, because Create never answered `success`.
- **B6. Several `change-plan` calls for one upgrade** (L50). With two options changed, Deplo first gets a mix of old and new values. If that mix is not allowed, the first call fails although the final plan is fine.
- **B7. Moved to another client** (L61). Deplo is not told. "Resend activation link" and `ClientEdit` then use the number of the new owner, which Deplo may not know; `ClientEdit` hides that error.
- **B8. Deleted service, closed or deleted client** (L63, L64). Deplo is not told and the service keeps running. The hooks `ServiceDelete`, `ClientClose` and `PreDeleteClient` exist and we do not use them.
- **B9. Suspend and Terminate can come for a `Pending` service** (L28, L37): one that Deplo is still preparing, or never received. An error there comes back every day (L46).
- **B10. "Scaling Service" quantity is ignored** (L22). A client who buys 3 pays for 3 and gets one normal service.

Checked and right: `unset` with `dedicatedip` (L76), `customvars` in base64 (L85), the slash removed from `SystemURL` (L70), the id check after `GetClientsProducts` (L74), HTML decoding in `ClientEdit` (L105), an empty language (L98).
