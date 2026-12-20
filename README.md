# oqlos/pay-oqlos-com (`https://pay.oqlos.com/`)

Kanał płatności i subskrypcji dla **OqlOS** ([oqlos.com](https://oqlos.com)), dostępny wyłącznie dla zalogowanych użytkowników (**PersonAuth OIDC + PKCE**, `client_id: pay-oqlos-com`), przekierowujący rozliczenia przez centralny geo-router [`api.prototypowanie.pl`](https://github.com/prototypowanie/api-prototypowanie-pl).

## Testy i standardy

```bash
make validate   # walidacja ssot/project.ssot.json + składni PHP
make test       # test bramki 401, PersonAuth redirect, geo-routingu oraz przekierowania do api.prototypowanie.pl
make check      # make test + wellman check
```

## Dokumentacja

- [Spis dokumentacji (`docs/README.md`)](docs/README.md)
- [Katalog błędów (`errors/README.md`)](errors/README.md)
- [SSOT projektu (`ssot/project.ssot.json`)](ssot/project.ssot.json)
