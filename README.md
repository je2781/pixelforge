# PromptCanvas

An image-generation app built on [Pixelforge](https://pixelforge.promptedit.dev/docs), using Laravel 12, Vue 3 and Inertia. Users sign in, write a prompt, see the cost before they submit, and watch each generation move through its live status. They pay Pixelforge's exact cost plus 25%.

Both stretch goals are included: **credit balances** (with a "Buy credits" button and a check that blocks a generation the user can't afford) and an **admin report** that reconciles against `GET /v1/usage`.

## How money works

| Decision | Why |
|---|---|
| All money is stored as **integer nanodollars** (1e-9 USD) in `bigint` columns. | Pixelforge bills with exactly 9 decimal places, so this is lossless. There are no floats anywhere in the money path, and a $1M balance is still far below the int64 limit. |
| Provider cost = Σ tokens × rate, summed before one final division. | Lines are never rounded individually. For any rate with up to 3 decimals the result is exact (`CostCalculator::cost`). |
| Actual cost uses the **`rates` on the generation object**, not today's `/v1/pricing`. | Pixelforge fixes rates when a generation is created. |
| User price = `ceil(provider × 1.25)` to the nanodollar. | Rounding up a fraction of a nanodollar means we never charge less than cost plus markup. The amount it adds is negligible. |
| The estimate shows **expected** (text ≈ chars/4, reasoning at the midpoint), plus a **low–high range**. | Output and image tokens are exact, but text tokens (±15%) and reasoning tokens are only known afterwards. The estimate is calculated identically in PHP and TS. The server recomputes it on submit. |
| Submitting **holds the worst-case cost**. When the generation finishes, the hold is **released** and the exact **charge** is taken. Failures release the hold and charge $0. | A balance can never go negative, and the user sees "up to $X" up front. |
| Every balance change is a row in `credit_transactions`, with a **unique index on `(generation_id, type)`**. | A generation can be held, released and charged at most once each, enforced by the database, not just the code. |
| Report days are the **UTC day the generation completed** (`billed_on`). | That's how `/v1/usage` buckets costs, so the two can be compared line by line. |

## Robustness

- **One state machine** ([`GenerationSync`](app/Services/GenerationSync.php)). Webhooks, polling and the submit response all pass Pixelforge's generation object through `apply()`. It runs in a transaction with a row lock. Statuses only move forward (`pending → queued → processing → succeeded|failed`), and final states never change. Billing happens only on the transition into `succeeded`, so it runs once regardless of how many events arrive or in what order.
- **Webhooks** ([`PixelforgeWebhookController`](app/Http/Controllers/PixelforgeWebhookController.php)):
  - Verifies the HMAC-SHA256 over `t.rawBody` with `hash_equals` and rejects timestamps older than 5 minutes.
  - The route sits outside the `web` group, so there's no session or CSRF check.
  - Each event id is stored with a unique constraint. A redelivery returns `200 {duplicate: true}` without being applied.
  - Recording the event and applying it share one transaction. If applying fails we return 500, nothing is recorded, and Pixelforge's retry starts clean.
- **Webhook before the POST returns.** We send our row id as `metadata.generation_id`, so an early webhook can find the generation before we know Pixelforge's id.
- **Submission** is a queued job ([`SubmitGeneration`](app/Jobs/SubmitGeneration.php)):
  - Always sends the same `Idempotency-Key`, so a retry after a timeout can't create or bill a second generation.
  - 429s, 503s, 5xx responses and network errors are retried. The delay is `Retry-After`, or exponential backoff up to 60s if that's longer, plus jitter.
  - Errors give up after 6 attempts. Waiting on the concurrency limit doesn't count as an error, but the whole submission gives up after 15 minutes.
  - `content_policy_violation`, `validation_failed` and `daily_limit_exceeded` fail immediately. The user is told why and charged nothing.
- **Polling fallback.** Webhook delivery isn't guaranteed. `generations:sync` runs every minute and polls any in-flight generation we haven't heard about for 60 seconds. Each generation card also has a "Check with Pixelforge now" button.
- **Live UI.** While anything on the page is unfinished, the history list and balance reload every 3 seconds.

### Known gap
If every submit attempt fails with a *network* error but Pixelforge did actually receive one of them, we mark the generation failed while Pixelforge goes on to run it. A webhook for it would then be ignored, because `failed` is final. Pixelforge's limits make this very unlikely. The fix would be to let a webhook "adopt" a generation that failed with `submission_failed` and has no `pixelforge_id`.

## Running locally

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
# set PIXELFORGE_API_KEY, PIXELFORGE_WEBHOOK_SECRET and ADMIN_EMAILS in .env
php artisan migrate
composer run dev          # web server, queue worker, logs and Vite
php artisan schedule:work # polling fallback
```

For webhooks, expose the app with a tunnel (`ngrok http 8000`) and set the key's webhook URL to `https://…/webhooks/pixelforge` in the Pixelforge dashboard.

Use one Pixelforge API key per environment. Each key has its own webhook secret and its own `/v1/usage`.

## Deploying (Laravel Cloud)

1. Create the app from this repo and attach a Postgres database.
2. Environment: `PIXELFORGE_API_KEY`, `PIXELFORGE_WEBHOOK_SECRET` (for the *deployed* key), `ADMIN_EMAILS`, `QUEUE_CONNECTION=database`.
3. Turn on a **queue worker** and the **scheduler**.
4. Deploy commands: `php artisan migrate --force`. Build: `npm ci && npm run build`.
5. Set the deployed key's webhook URL to `https://<app>/webhooks/pixelforge`.

## Tests

```bash
php artisan test
```

The tests cover:
- The exact costs from the docs' worked examples.
- Signature and replay rejection.
- Duplicate and out-of-order webhooks.
- Free failures.
- Early webhooks.
- Retry, backoff and give-up behaviour for each error type.
- The balance check.
- Report reconciliation against `/v1/usage`.
