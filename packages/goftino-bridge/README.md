# Goftino bridge

Telegram and Bale bots ⇄ Goftino. A customer writes to a bot, the message shows up in Goftino as a chat, and the
operator's answer goes back through the bot.

## Set up

1. `php artisan migrate`
2. Admin › گفتینو و ربات‌ها: enter the Goftino key and the bot tokens. Saving connects each bot's webhook by itself; a
   bot already connected to another site is only taken over after a confirmation.
3. Copy the webhook address on that page into Goftino's settings (Goftino has no API for this step).

Saved values are encrypted with APP_KEY and win over `.env`, which still works as a fallback:

    GOFTINO_API_KEY=
    GOFTINO_TELEGRAM_BOT_TOKEN=
    GOFTINO_BALE_BOT_TOKEN=
    GOFTINO_BRIDGE_SECRET=        # optional, made on first save
    GOFTINO_BRIDGE_URL=           # optional, default APP_URL; must be https

`php artisan goftino:setup` does the same from the command line (`--check` changes nothing, `--force` takes a bot over).

Needs the scheduler cron: `goftino:retry` runs every minute.

## Good to know

- `/start` only gets the welcome text. The first real message creates the Goftino chat (one chat of the plan).
- Goftino has no upload for the customer's side, so their files are sent as a link (`/api/goftino-bridge/file/…`) that
  fetches the file from the bot. Nothing is stored here. Anyone with the link can open it.
- Only Goftino messages of type text, file and voice reach the customer.
- `goftino_bridge_messages` holds every relayed message; `status = failed` with `error` shows what did not go through.
- A new bot token means a new bot: customers have to write to it first, and file links from the old bot stop working.
- Texts, limits: `config/goftino-bridge.php` in this package.
