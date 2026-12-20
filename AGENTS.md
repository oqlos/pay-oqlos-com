# AGENTS.md — oqlos/pay-oqlos-com

Follow `/home/tom/github/AGENTS.md` and `.governance/manifest.json`.
- Authentication via PersonAuth (`pay-oqlos-com`) is mandatory (`HTTP 401` when unauthenticated).
- Keep channel HMAC secrets strictly outside Git in `/var/www/vhosts/oqlos.com/pay-oqlos-com-private/channel.config.php`.
- Run `make test` and `wellman check` before claiming done.
