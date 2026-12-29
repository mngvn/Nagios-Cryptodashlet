# Dashlets for Nagios XI

| Dashlet | What it shows |
|---|---|
| **CryptoDash** | Crypto prices alongside your open warning and critical alerts |
| **Cloud Provider Outages** | Current downtime at AWS, Google Cloud, Azure and other large providers |
| **NagVis Map** | A NagVis map of your choice, as its own dashlet |

## Install

1. Run `./build.sh`. It makes one zip per dashlet in `dist/`.
2. In Nagios XI, open **Admin > Manage Dashlets** and upload the zips you want.
3. For CryptoDash, add your API key (below). The other two need no setup.
4. Add the dashlet to a dashboard. Its settings appear in the "add" dialog.

To install by hand, copy a `*-dashlet` folder to
`/usr/local/nagiosxi/html/includes/dashlets/` and make it readable by the web server.

The XI server needs PHP's curl extension, and outbound HTTPS for CryptoDash and
Cloud Provider Outages. Browsers need neither: everything is fetched by the XI server.

### Upgrading from CryptoDash 1.0

The files moved from the top of the repository into `cryptodash-dashlet/`, and the
API key moved from `ajax.php` to `config.php`. Copy your key across after installing.

## CryptoDash

In `/usr/local/nagiosxi/html/includes/dashlets/cryptodash-dashlet/`:

```bash
cp config.sample.php config.php
chown root:apache config.php && chmod 640 config.php   # www-data on Debian and Ubuntu
```

Then set `xi_api_key`. **Everyone who can see the dashlet sees the alerts that key can
see**, so use the key of a read-only user with suitable permissions. The key is never
sent to the browser.

- Settings: coins, time range (24h, 7d, 30d, 90d), whether to hide acknowledged and
  in-downtime alerts, and theme.
- Prices come from Coinbase, then Kraken if Coinbase fails. Neither needs a key.
  CryptoCompare, used by 1.0, ended its free API in 2026.
- The lower chart counts alerts that are open **now**, by when they started. It is not
  a history of all past alerts.

## Cloud Provider Outages

Reads each provider's own public status feed: AWS, Google Cloud, Google Workspace,
Azure, Cloudflare, Akamai, DigitalOcean, GitHub, Atlassian and OpenAI.

- Settings: providers, AWS regions, all incidents or major outages only, and theme.
- **Set the AWS regions you use.** AWS keeps some regional outages open for months, and
  they otherwise keep AWS red.
- A feed that cannot be read keeps its last answer, marked old, for 15 minutes and then
  shows as **Unknown**, never as operational.
- Providers can be slow to admit a problem. This shows what they report, not a test of
  whether they work from your network.
- Azure's feed has no severity. Azure posts only widespread problems there, so each one
  counts as an outage.
- To add any other Statuspage site, see `config.sample.php`.

## NagVis Map

Pick a map when you add the dashlet; add it again for each further map. Settings also
cover size (fit or actual), hover details and the NagVis menu bar.

- Maps are listed from `/usr/local/nagvis/etc/maps` and opened under `/nagvis`. If yours
  differ, copy `config.sample.php` to `config.php` and change them.
- If that folder is not readable by the web server, you can type the map's name instead.
- If XI does not pass your choice on, the dashlet offers the list itself and remembers
  your pick in that browser.
- "Fit" scales the whole map, pop-ups included, and follows the dashlet's size. If
  `nagvis_url` is on another host, the browser blocks this and the map is fitted only once.
- NagVis's own login and permissions decide who can open a map. The list of map names is
  not filtered, so anyone who can add the dashlet can see the names.

## Behind a proxy

Set `proxy` in the `config.php` of CryptoDash and Cloud Provider Outages.

## Development

```bash
php tests/run.php                 # tests; no Nagios XI or network needed

# all three dashlets on a pretend XI page
php tests/stub/build.php /tmp/xi && PHP_CLI_SERVER_WORKERS=4 php -S localhost:8080 -t /tmp/xi
# then open http://localhost:8080/dashboard.php  (?theme=light, ?config=1)
```

## License

MIT
