# Changelog

All notable changes to this module are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the versioning follows
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.1.3] - 2026-12-14

### Added

- **Latvian and Estonian translations.** The module now ships in Polish and eleven more
  languages.

### Fixed

- **Admin menu tab names follow the shop languages.** The tab now has a translatable
  name, and the upgrade re-translates tab names in every installed language.

## [0.1.2] - 2026-12-10

### Added

- **Translations in nine languages**: French, Spanish, Italian, German, Czech, Portuguese
  (Portugal), Ukrainian, Lithuanian and Slovak, in `translations/<locale>/`.

### Fixed

- **Counters in the panel show their label again in Polish.** A translation that began
  with a single word and a colon ("Produkty: 7") was cut down to the number by the
  translator; these now read "Produkty (7)".

## [0.1.1] - 2026-12-09

### Changed

- **JSON Lines is served compressed, as `.jsonl.gz`.** ChatGPT Business Hub accepts
  JSON Lines only gzip-compressed (`.parquet`, `.jsonl.gz`, `.csv.gz`, `.tsv.gz`, or
  uncompressed `.csv` and `.tsv`). CSV stays uncompressed. The update compresses the
  existing file, so the feed keeps working until the next build.
- **The feed address ends with the file name**, for example
  `https://shop.example/aifeed/1/<key>/products.jsonl.gz` or `.../products.csv`, so
  Business Hub recognises the format. The previous address keeps working.
- **The shipping cost is the carrier's rate plus the product's additional shipping
  cost**, also for the DPD module carrier.

### Added

- **Shipping cost for the DPD module.** Products shipped by the DPD carrier
  (`dpdshipping`) with its special prices switched on get the DPD rate for their
  weight and the feed country, with the cash on delivery fee for the COD service and
  the carrier's tax. Before, these products went without a shipping
  cost.
- **Default carrier** in the feed mapping (Shipping). Products without carriers of
  their own are priced with it, and so are products that can go with it among other
  carriers. "Cheapest available" keeps the previous behaviour.

## [0.1.0] - 2026-12-09

First version.

### Added

- Feeds for ChatGPT in the OpenAI product feed format, one per country, language and
  currency, as JSON Lines or CSV, served at a fixed address with a key for the
  "hosted URL" delivery in ChatGPT Business Hub.
- Check of every product before it goes out: ready, with a warning, or rejected, with
  the reason.
- What goes to the feed: categories, manufacturers, stock, visibility and excluded
  products, with a live count.
- Mapping: title template, description source, identifiers, brand, images,
  combinations as separate items, prices with or without tax, sale price, availability
  including backorder and pre-order, shipping cost from the shop's carriers, returns
  and links to shop pages.
- Building in batches with a progress bar in the back office and in a loop from the
  cron; the new file replaces the old one only when complete.
- Products tab with the data sent to the assistant, excluding and bringing back
  selected products.
- Overview, settings (seller name, rebuild interval, cron job) and log.
- Polish translation.
