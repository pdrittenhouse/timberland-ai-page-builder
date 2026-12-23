# Conversation usage and estimated cost

AI Page Builder > Conversations > **Usage** totals what conversations have used, from the figures the provider reported for each call.

## What you see

- Turns, provider calls, and tokens by category (input, output, cache read, cache write), for the last 7, 30, 90 or 365 days.
- Breakdowns by model, by day (UTC) and by conversation. Administrators (`manage_options`) also see the whole site and a per-user table; everyone else sees only their own usage.
- An **estimated** cost. It comes from a rate schedule shown beneath the tables (currency, source, date written down). It is not an invoice, and does not include discounts, taxes or billing outside this plugin.

## Honest gaps

- A figure the provider did not report is counted as *unknown*, not zero. The cost is then labelled "at least".
- A model with no rate shows tokens and "No rate for this model"; no price is guessed.
- Only conversations are counted. A deleted or expired conversation takes its usage with it, each conversation keeps its latest 100 turns, and at most the 2,000 most recently active conversations in the period are read (the screen says when totals are partial).
- Plugin generation outside conversations, and usage by external MCP clients, are not measured here.

## Rates

The default schedule (USD per million tokens, standard rates, 5-minute cache writes) covers `claude-sonnet-5-5` and `claude-opus-5-5`. Providers change prices; replace it with the `taipb_usage_rates` filter, returning `currency`, `source`, `effective` and `models` (each `input`, `output`, `cache_read`, `cache_write`). Reports always use the schedule in force when they are read; past periods are not repriced at historical rates.

## REST

`GET /wp-json/taipb/v1/conversations/usage?days=30` — same permissions as the other conversation routes; the scope (own or site) is decided by the server from the user's capability, never by a request field.
