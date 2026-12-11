# Translations

One catalogue, two consumers. Locales: `en` and `fr`; every key exists in both.

| Files | Read by |
|---|---|
| `messages+intl-icu.{en,fr}.xlf` | the API through the Symfony translator, and the SPA: `frontend/scripts/xlf-to-json.mjs` turns them into `frontend/src/locales/*.json` (`npm run i18n`, chained in front of `dev`, `build` and `test`) |
| `validators.{en,fr}.xlf` | the API only (constraint messages) |

Keys the SPA alone uses (`pwa.*`, `form.user.password.mismatch`) live here too: there is no third source.

## Adding a key

1. Add a `trans-unit` to `messages+intl-icu.en.xlf` and `messages+intl-icu.fr.xlf`, next to the keys sharing its prefix (`form.*`, `pwa.*`, `tool.*`, …). `CatalogueParityTest` fails when the two diverge.
2. Messages are ICU: write an apostrophe as is, not as an entity.
3. Run `npm run i18n` in `frontend/` (or `make front-test`); `locales.spec.ts` fails when the SPA asks for a literal key missing from `en`.
