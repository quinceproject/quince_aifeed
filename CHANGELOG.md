# Changelog

All notable changes to this module are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the versioning follows
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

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
