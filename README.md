# Deplo Hosting for WHMCS

Sell the products of your Deplo from WHMCS: a paid order creates the service, an overdue invoice
suspends it, a paid one starts it again, a cancelled one closes it. The module only passes requests to
the provisioning API of Deplo; products, limits, servers and IPs stay in Deplo.

Needs PHP 8.1 or later with cURL, and a Deplo installed with `--hosting`.

## Install

1. Copy `modules/servers/deplo` into the `modules/servers` folder of WHMCS.
2. In Deplo, open **Hosting > Integrations** and add a WHMCS billing. Copy the key and the callback
   secret. As callback address, give `https://<your WHMCS>/modules/servers/deplo/callback.php`.
3. In WHMCS, add a server of type **Deplo Hosting**:

   | Field | Value |
   | --- | --- |
   | Hostname | The address of the Deplo panel, for example `panel.example.com` |
   | Password | The key |
   | Access Hash | The callback secret |
   | Secure | Ticked: the module refuses to send the key without SSL |

   Press **Test Connection**, then put the server in a server group.
4. Create a product, choose the module **Deplo Hosting** and the server group, then pick the
   **Deplo product** from the menu.
5. Leave the welcome email of the product empty: Deplo writes to the customer when the service is
   ready. If in Deplo you chose "the billing sends it", the module sends the link through WHMCS.

The database user of WHMCS needs the `CREATE` permission for the first callback, which adds the table
`mod_deplo_events`.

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
  shows it as an error, but the service becomes active by itself when Deplo calls back.
- **Every command can be repeated** without damage.
- **No password** goes from WHMCS to Deplo or back. The key, login links and activation links never
  reach the module log.
- **Resend activation link** is a button in the service page.
- **To see what happened**, turn on the Module Log of WHMCS.

## Tests

They need only Docker. A small stand-in for WHMCS calls every function of the module, against a
stand-in for Deplo, and checks every exchange against the API contract:

```sh
tests/run.sh                                    # everything, about two minutes
tests/run.sh callback                           # only the tests with "callback" in the name
PHP_IMAGE=php:8.4-cli-alpine tests/run.sh       # another PHP
```

Against a real Deplo, change only the address and the key:

```sh
DEPLO_URL=https://panel.example.com DEPLO_KEY=<key> tests/run.sh
```

This **creates and closes two real services** there, with `example.com` customers. It picks the first
product on sale; `DEPLO_PRODUCT` and `DEPLO_BIGGER_PRODUCT` choose others. Tests that need Deplo to
break or to call back run only against the stand-in. Plain `http` works only on `127.0.0.1`.

`tests/contract.json` is the OpenAPI contract in one file. After a change of the contract:

```sh
bunx @redocly/cli bundle <path>/openapi.yaml --ext json -o tests/contract.json
```

## License

MIT
