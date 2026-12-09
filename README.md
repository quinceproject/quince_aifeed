# Quince AI Feed

**Product feeds for AI shopping assistants, for PrestaShop 9.2. Starts with ChatGPT.**

AI assistants are becoming a place where people look for products. ChatGPT shows
products from feeds that shops submit in ChatGPT Business Hub. Quince AI Feed builds
that feed from the shop catalogue, checks every product against OpenAI's rules before
it goes out, and serves the file at a fixed address that Business Hub downloads on its
own. More assistants can be added later as separate feed types.

> Quince AI Feed is a free, open-source module (OSL-3.0). There is nothing to buy.
> If it saves you time, you can support development, see
> [Supporting the project](#supporting-the-project).

> The module prepares and serves the feed. Whether and where ChatGPT shows the
> products is decided by OpenAI; Instant Checkout (buying inside ChatGPT) is not part
> of this module.

---

## Features

- **Feeds for ChatGPT.** One feed per country, language and currency, in the OpenAI
  product feed format, as gzip-compressed JSON Lines (`.jsonl.gz`) or CSV. Only the
  chosen format is built.
- **Fixed address with a key**, ending with the file name
  (`/aifeed/<id>/<key>/products.jsonl.gz`). Business Hub fetches the feed from it (the
  "hosted URL" delivery). A new key can be created at any time; the old address stops working at
  once. Drafts are not served.
- **Checked before it goes out.** Every product is marked ready, with a warning, or
  rejected, with the reason: no brand, no image, an image that is not JPEG or PNG,
  a price of zero, no GTIN, an invalid GTIN check digit, a shortened title. Rejected
  products stay out of the file.
- **What goes to the feed.** Categories, manufacturers, stock, visibility in the shop
  and single excluded products, with a live count.
- **Mapping.** Title template, description source, item ID, GTIN, MPN and brand
  sources, image size and additional images, combinations as separate items with
  `group_id` and `variant_dict`, prices with or without tax and the catalogue discount
  as the sale price.
- **Availability from the shop.** In stock, out of stock, backorder when ordering out of
  stock is allowed, pre-order when a future availability date is set.
- **Shipping cost per product.** Calculated like the cart: the cheapest carrier that
  delivers to the feed country, by weight or price range, with the handling fee, the
  product's additional shipping cost and the carrier's tax. The DPD module carrier
  (`dpdshipping`) is priced from its own special price table by weight. Products
  shipped by another module carrier (its price is computed by that module) go without
  a shipping cost and get a warning. Store pickup does not count as delivery. A default
  carrier in the mapping prices products without carriers of their own.
- **Returns and shop pages.** Return window and links to the return policy, privacy
  policy and terms pages.
- **Built in the background.** The cron rebuilds active feeds when products change, at
  most once per chosen interval, and once a day in any case. The new file replaces the
  old one only when it is complete, so the assistant never gets half a feed.
- **Products tab.** Every product with its check state and the exact data sent to the
  assistant; exclude or bring back selected products.
- **Log.** Builds, fetches by OpenAI and errors.
- **Multistore.** Feeds belong to a shop.

## Requirements

| Requirement | Version |
|-------------|---------|
| PrestaShop  | 9.2 (tested on 9.2.0) |
| PHP         | 8.4 (tested), 8.1 or newer required |
| Quince Engine | not required |

Quince AI Feed works on its own, with any theme. When
[Quince Engine](https://github.com/quinceproject/quince_engine) runs in the shop, the
module appears under **Quince project** in the back office menu.

## Installation

The release ZIP already contains everything the module needs. Composer and the
command line are not required.

**From the back office**

1. Download the latest **`quince_aifeed.zip`** from the
   [**Releases**](https://github.com/quinceproject/quince_aifeed/releases) page.
2. In the back office go to **Modules → Module Manager → Upload a module** and
   choose the ZIP. PrestaShop installs it.

**By copying the files to the server**

1. Unpack the release ZIP. It contains a `quince_aifeed` folder.
2. Upload that folder to the `modules/` directory of the shop, for example by FTP.
3. In **Modules → Module Manager** find Quince AI Feed and click **Install**.

**From Quince Engine**

With Quince Engine installed, **Quince project → Quince modules** installs and updates
this module from the Quince release list, without downloading anything by hand.

**With Composer**

A PrestaShop shop ships without a `composer.json` of its own, so Quince packages are
installed from a separate folder next to the shop. The one-time setup of that folder is
described in the [Quince Engine README](https://github.com/quinceproject/quince_engine#installation).
Then, from that folder:

```sh
composer require "quinceproject/aifeed:*"
php ../bin/console prestashop:module install quince_aifeed
```

> ⚠️ **Do not** use the green **Code → Download ZIP** button on this page. That
> archive contains the source only and is **missing the `vendor/` folder**, so the
> module will not run. Always install from a
> [**Release**](https://github.com/quinceproject/quince_aifeed/releases).

Uninstalling removes the feeds, their settings and files. The feed addresses stop
working.

## Configuration

Open **Quince AI Feed** in the back office menu, or click **Configure** next to the
module in the Module Manager.

1. **ChatGPT → Add feed.** Choose the country, language and currency you set in ChatGPT
   Business Hub, and the file format. The feed is saved as a draft.
2. **What goes to the feed** and **Mapping.** Check which products go out and where
   their data comes from.
3. **Overview → Build the file and turn on.** The module checks every product, builds
   the file and turns the feed on. The **Products** tab shows what was rejected and why.
4. **Copy the feed address** and paste it in ChatGPT Business Hub as the hosted URL.
5. **Settings.** Set the seller name, choose how often the feed may be rebuilt and add
   the cron job shown there to the server.

## Architecture

- **`Feed\FeedRepository`** keeps feed definitions, filters and mapping in the module's
  own tables; **`Feed\Builder`** builds the file in batches, so the back office drives
  it with a progress bar and the cron runs it in a loop.
- **`Catalog\ItemQuery`** selects the items matching the filters; **`Catalog\ItemBuilder`**
  gathers one item's data independently of the assistant (prices, availability,
  images, identifiers); **`Catalog\Shipping`** calculates the shipping cost.
- **`Agent\ChatGpt`** turns an item into an OpenAI feed row and checks it. A new
  assistant is a new class implementing `Agent\AgentInterface`, listed in `Agent\Agents`.
- **`Export\Writer`** writes JSON Lines (compressed with gzip when the build ends) or CSV. Files live in the module's `storage/`
  folder, closed to direct access, and are served only by the `feed` front controller
  after the key is checked.
- **Front controllers** `feed` (the file) and `cron` (the schedule).
- **Symfony controllers and Twig** for the back office, with its own copy of the Quince
  panel shell, so it runs without Quince Engine.

## Development / building from source

This repository tracks **source only**. The `vendor/` directory is git-ignored, so a
`git clone` is **not** directly installable. **Start with `composer install`**.

```bash
git clone https://github.com/quinceproject/quince_aifeed.git
cd quince_aifeed
composer install
```

The folder must be called `quince_aifeed`, the same as the module. A clone of this
repository already has that name.

To build an installable archive, zip the `quince_aifeed/` folder **with its `vendor/`
directory included**, leaving out `.git/` and `.gitignore`.

## License

Code: [Open Software License 3.0 (OSL-3.0)](LICENSE). It is a reciprocal licence:
whoever modifies and distributes this code has to publish the changes under the same
licence and keep the original copyright and author notices. Third-party files are
listed in [THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md).

**The name "Quince" is not covered by the code licence.** A fork may use the code; it
may not use the name.

© 2026 Marcin Gajewski

## Supporting the project

Quince modules are free downloads and there is nothing to buy. You can help in two ways.

**Report what you find.** Open an issue in this repository to report a bug, suggest a
change or share a remark: [github.com/quinceproject/quince_aifeed/issues](https://github.com/quinceproject/quince_aifeed/issues).
Reports from working shops decide what gets built next. When reporting a bug, say what
happened, how to repeat it, and which versions of PrestaShop and the module you run.

**Support the development** on Ko-fi:
**[Ko-fi](https://ko-fi.com/quinceproject)**

The whole project, with every module: [quinceproject.github.io](https://quinceproject.github.io/)
