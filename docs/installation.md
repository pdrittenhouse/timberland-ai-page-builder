---
title: Installation
---

# Installation

## Requirements

- WordPress with the block editor.
- PHP 8.1 or newer (the plugin header declares `Requires PHP: 8.1`).
- A site running a Timberland-based theme. The framework classes the plugin uses (for example the Figma reader) are loaded by the active theme's Composer autoloader. The plugin deliberately does not bundle a second copy. Without a Timberland theme there are no block manifests or catalogue to generate against, and the plugin shows an admin notice when the Figma layer is missing.
- Composer and Node.js, to install PHP dependencies and build the editor script.
- An API key for at least one model provider (see [Configuration](configuration.md)).

## Install

From the plugin directory:

```sh
composer install --no-dev
npm install
npm run build
```

`npm run build` runs `wp-scripts build` and writes the editor script to `build/`. The editor assets are only enqueued when `build/index.asset.php` exists, so a plugin without a build shows no sidebar.

Then activate the plugin in **Plugins**. Activation creates the history table (`{prefix}taipb_history`) and generates the initial manifest.

## After installing

1. Open **AI Page Builder > Settings** and add credentials ([Configuration](configuration.md)).
2. Check the **Manifest** and **Environment** sections on that screen. Use the regenerate button if the manifest is stale.
3. Open a page in the block editor and look for the **Generate Layout** panel in the sidebar.

## Uninstalling

Deleting the plugin from WordPress runs `uninstall.php`, which removes the plugin's options (including stored credentials and the hand-off, design-receipt and promotion records), waiting markers and its tables (history, conversations, draft keys, receipts, MCP access, audit and review). It deliberately keeps what lives on your content: post meta markers such as generation receipts and edit or promotion owners, and short-lived transients that expire by themselves. A persistent object cache is flushed and the connections it issued. On a network it cleans every site.

## Documentation site

To read this documentation as a site, see the plugin `README.md` for the `docs:*` commands.
