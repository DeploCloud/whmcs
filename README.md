# Deplo Hosting for WHMCS

Sell the products of your Deplo from WHMCS: a paid order creates the service, an overdue invoice
suspends it, a paid one starts it again, a cancelled one closes it. The module only passes requests to
the provisioning API of Deplo; products, limits, servers and IPs stay in Deplo.

Needs PHP 8.1 or later with cURL, and a Deplo installed with `--hosting`.

## Install

1. In Deplo, open **Settings > Origin > Products** and make at least one product: WHMCS reads the list from there.
2. Download the [latest release](https://github.com/DeploCloud/whmcs/releases/latest) and copy `modules/servers/deplo` into the `modules/servers` folder of WHMCS.
   Copy it: with a symbolic link the callbacks cannot find WHMCS.
3. In Deplo, open **Settings > Origin > Integrations** and connect a **WHMCS** billing with the address of your
   WHMCS. Copy the key and the callback secret: Deplo shows them only once.
4. In WHMCS, add a server of type **Deplo Hosting**:

   | Field | Value |
   | --- | --- |
   | Hostname | The address of the Deplo panel, for example `panel.example.com` |
   | Password | The key |
   | Access Hash | The callback secret |
   | Secure | Ticked: the module refuses to send the key without SSL |

   Press **Test Connection**, then put the server in a server group.
5. Create a product of type **Other**, choose the module **Deplo Hosting** and the server group, then pick the
   **Deplo product** from the menu.
   For a **Resource package**, untick **Require Domain**: Deplo refuses an order with a domain.
6. Leave the welcome email of the product empty: Deplo writes to the customer when the service is
   ready. If in Deplo you chose "the billing sends it", the module sends the link through WHMCS, and the contacts
   of the client who receive product emails get it too.

After an update that adds `hooks.php`, open the Module Settings of one Deplo product and press **Save
Changes**: WHMCS looks for new hook files only then. To check that it did, edit a client who has a Deplo service
with the Module Log on: a `ClientEdit` line must appear.

**Test Connection** also adds the table `mod_deplo_events`: the database user of WHMCS needs the `CREATE`
permission that first time. Then test the connection from Deplo too: it proves that the callbacks arrive.
If it answers "Wrong signature", check the secret and the clocks: they can differ by 5 minutes at most.

For a trial order use an email that is not already a user of your Deplo, your own included: Deplo refuses it.

## Extras

Add **Configurable Options** named `deplo_<extra>`, with a name for the customer after the bar. Use the
Quantity type, or a dropdown whose values start with a whole number (`1024|1 GB more`):

| Name | Adds |
| --- | --- |
| `deplo_memory_mb\|More memory` | MB of memory |
| `deplo_cpu_millis\|More processor` | Thousandths of a processor: 1000 is one |
| `deplo_disk_gb\|More disk` | GB of disk |
| `deplo_backup_gb\|More backup space` | GB of backups |
| `deplo_dedicated_ips\|Dedicated IP` | IP addresses |

Also `deplo_processes`, `deplo_apps`, `deplo_databases` and `deplo_bandwidth_mbit`. The Deplo product
decides which ones it accepts. Do not sell Deplo as a WHMCS *product addon*: the module refuses it.

## Good to know

- **"Deplo is preparing this service"** after an order is normal: an app takes a few minutes. WHMCS
  shows it as an error, but the service becomes active by itself when Deplo calls back, and the entry
  leaves the **Module Queue**.
- **Every command can be repeated** without damage. **Create** on an order that failed starts it again.
- **Cancel the closure** is a button in the service page: until Deplo deletes a closed service, it
  brings it back, suspended. **Unsuspend** then starts it. First remove the cancellation request of the
  client, and move the due date if it is past: the daily cron of WHMCS would close the service again.
- **What staff do in Deplo shows in WHMCS**: a service suspended, started again or closed there changes
  its status here. WHMCS does not repeat the command to Deplo.
- **A client edited in WHMCS** gets the new name and language in Deplo too. A new email arrives only
  until the customer activates the account: after that, Deplo keeps the one it has.
- **An order cancelled while Deplo is preparing it** is closed in Deplo by the cron of WHMCS, as soon as it
  is ready. The same for a service cancelled while Deplo could not close it, and for a suspended one in an
  order you cancel.
- **Terminate a service before you delete it**, or its client, in WHMCS: deleting does not reach any module,
  and the service goes on in Deplo.
- **Transfer Ownership** moves a service only in WHMCS: in Deplo it stays with the customer who bought it, and
  the new client cannot enter. Make a new order for them instead.
- **One service for each order line.** To sell quantities choose "Multiple Services". With "Scaling Service"
  the module refuses an order above 1, so that nobody pays for services that do not exist.
- **Customers read** English, Italian, Spanish, German, French or Brazilian Portuguese, as
  chosen on the page or set in their profile, or the language of your WHMCS when they never chose one. Any
  other language gets English.
- **No password** goes from WHMCS to Deplo or back. The key, login links and activation links never
  reach the module log.
- **Resend activation link** is a button in the service page too.
- **To see what happened**, turn on the Module Log of WHMCS.

## Tests

They need only Docker. A simulator of WHMCS drives the module the way a shop does: orders, payments, the cron,
buttons and pages, on the real tables, libraries and themes of WHMCS. On the other side is a stand-in for Deplo, and
every exchange is checked against the API contract:

```sh
tests/run.sh                                    # everything on WHMCS 9.1, about a minute
WHMCS=8.13 tests/run.sh                         # or 9.0
tests/run.sh callback                           # only the tests with "callback" in the name
PHP=8.3 tests/run.sh                            # another PHP
```

WHMCS is closed source, so the simulator follows its public documentation: `tests/whmcs/spec` has every fact with its
source. Where nobody knows what WHMCS does, each test runs again the other way, and the module has to pass both.
No code of WHMCS is in this repository, and the themes are downloaded only into the test image.

Against a real Deplo, change only the address and the key:

```sh
DEPLO_URL=https://panel.example.com DEPLO_KEY=<key> tests/run.sh
```

This **creates and closes two real services** there, with `example.com` customers. It picks the first
product on sale; `DEPLO_PRODUCT` and `DEPLO_BIGGER_PRODUCT` choose others. Tests that need Deplo to
break run only against the stand-in. Plain `http` works only on `127.0.0.1`.

To test the callbacks too, add `DEPLO_CALLBACK_SECRET` and `CALLBACK_PORT`: the bench listens there, and
the callback address of the integration must lead to `/modules/servers/deplo/callback.php` on that port.

The bench uses the network of the host. Where Docker remaps users that is not possible: put it on a Docker
network that your reverse proxy is also on, with a name to call it by:

```sh
NETWORK=proxy DOCKER_ARGS="--name whmcs-bench" DEPLO_URL=... DEPLO_KEY=... tests/run.sh
```

`tests/contract.json` is the OpenAPI contract in one file. After a change of the contract:

```sh
bunx @redocly/cli bundle <path>/openapi.yaml --ext json -o tests/contract.json
```

## License

MIT
