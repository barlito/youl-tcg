# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

**Youl TCG** is a Trading Card Game (TCG) application built with Symfony 7.4 LTS. Users authenticate via Discord OAuth2, claim free daily boosters, open them with an animated card reveal and collect trading cards organized into extensions. The application features advanced 3D interactive card rendering with JavaScript-based animations.

## Development Environment

### Stack & Tools
- **Framework:** Symfony 7.4 LTS (PHP 8.4)
- **Database:** PostgreSQL 18
- **Web Server:** FrankenPHP (Caddy-based, non-root user `www`)
- **Authentication:** JWT (cookie-based) + Discord OAuth2
- **Admin Panel:** EasyAdminBundle 5.x (pretty URLs: `/admin/card/{id}/edit`)
- **Frontend interactivity:** Stimulus + symfony/ux-live-component (AssetMapper, no build step)
- **Task Runner:** Castor + Makefile (uses barlito/php-make-rules submodule)
- **Container Orchestration:** Docker Swarm (stack name: `ytcg`)
- **Realtime:** Mercure hub built into FrankenPHP (Caddyfile `mercure` directive) + symfony/mercure-bundle
- **Reverse Proxy:** Traefik (external traefik_traefik_proxy network, TLS terminated by Traefik)

### Common Commands

**Docker & Deployment:**
```bash
# Deploy full stack (docker-compose.yml)
make docker.deploy

# Get shell in PHP container
docker exec -it $(docker ps --filter name="ytcg_php" -q) bash

# View container logs
docker service logs ytcg_php -f
```

**Database:**
```bash
# Create the database if needed, then run migrations (dev)
make doctrine.migrate

# Same against the test database — REQUIRED after every new migration, or the functional suite breaks
make doctrine.migrate.ci

# Create new migration (drop lines for tables of unmerged branches still present in the dev DB)
make doctrine.diff

# Load fixtures — PURGES the database first, no confirmation: count what is there before running it
make doctrine.load_fixtures      # dev  (fixtures/shared + fixtures/dev)
make doctrine.load_fixtures.ci   # test (fixtures/shared + fixtures/test)

# Dev images (cards, masks, covers, logos, banners, packs) from a read-only clone of barlito/youlz-assets
# (YOULZ_ASSETS_DIR in .env.dev / .env.dev.local), idempotent
castor dev:sync-assets

# DESTRUCTIVE: drops and recreates the dev database
make doctrine.reset_db
```

**Code Quality:**
```bash
# Fix: php-cs-fixer + rector
make fix_style

# Check: composer validate + phpcs + cs-fixer dry-run + phpstan + rector dry-run
# (`make quality` is an alias). phpmd is disabled until pdepend supports PHP 8.4 syntax
make check_style
```

**Testing:**
```bash
# Tailwind must be built before functional tests (base.html.twig needs var/tailwind/tailwind.built.css)
make tailwind.build

# Run full test suite (inside the php container)
make phpunit

# Run specific test file
docker exec $(docker ps --filter name="ytcg_php" -q) bin/phpunit tests/Path/To/SpecificTest.php
```

**JWT Setup:**
```bash
# Generate JWT keypair (required for authentication)
castor generate-jwt-key-pair
```

**Symfony Commands:**
```bash
# Run any Symfony command in container
docker exec $(docker ps --filter name="ytcg_php" -q) bin/console <command>

# Clear cache
docker exec $(docker ps --filter name="ytcg_php" -q) bin/console cache:clear

# Create new entity
docker exec $(docker ps --filter name="ytcg_php" -q) bin/console make:entity

# Create new controller
docker exec $(docker ps --filter name="ytcg_php" -q) bin/console make:controller
```

## Architecture

### Domain Model

**Core Entities:**
- **Card**: Trading cards with multi-image support (main image, mask, foil)
  - Fields: name, description, status (DRAFT/PUBLISHED), rarity (CardRarityEnum: common/uncommon/rare/legendary — 4 tiers since the epic removal, grey/green/blue/orange glows), uniqueFlag, claimedBy, alwaysHolo (forces holo whatever the slot's holoChance), visualConfigOverride (JSON, per-card override of the extension's visualConfig)
  - **Uniques 1/1**: `uniqueFlag` + `claimedBy` (ManyToOne DiscordUser, ON DELETE SET NULL). The single holder is enforced by the atomic conditional UPDATE `CardRepository::claimUnique()` (`claimed_by IS NULL`), not by a DB constraint; `findDrawablePool` excludes claimed uniques
  - An owned card (a holder with quantity > 0, or a drawn 1/1 `claimedBy`) can never go back PUBLISHED → DRAFT: `NotDepublishedWhileOwned` constraint + `CardDepublicationGuard` (edit form locks the status field, the batch draft action refuses owned cards one by one)
  - No "type" field: visual customization is the extension→card VisualConfig cascade (see below)
  - Uses VichUploaderBundle for file uploads
  - ManyToOne with Extension

- **Extension**: Card sets/expansions
  - Fields: name, slug (Gedmo, updatable: renaming an extension changes its public URLs), description, status, imageName, logoName (`extension_logos` mapping, shown in the CSS card frame; falls back to the name as text), visualConfig (JSON, set-level card visual defaults — including the shared foilTexture library pick; NO extension-level foil/mask uploads: masks must match each card's artwork, so they are per-card only), completionRewardCoins (per-universe completion reward, null = coin settings default), upcoming (« next universe » teaser: at most ONE extension flagged — saving a flagged one from the admin clears the others; shows as a blurred tile on the homepage and /univers while the extension is still DRAFT — published ones already have their own tile)
  - A universe whose cards players own (quantity > 0 or a drawn 1/1) can never go back PUBLISHED → DRAFT: same `NotDepublishedWhileOwned` constraint, via `ExtensionDepublicationGuard` (edit form locks the status field)
  - OneToMany with Card, Booster and ExtensionBanner (universe page hero banners, position-ordered carousel)

- **Booster**: Booster packs containing cards
  - Fields: purchasable + purchasePrice (whole coins, required when purchasable — see Booster purchase), name (optional display name, falls back to the extension name via getDisplayName()), claimable (default true; false = event/code distribution only — not claimable on the hub, still openable by owners, guarded server-side in BoosterClaimService), rarityRates (JSON, one `{rarities: {rarity: weight}, holoChance: int}` entry per card slot — the slot count IS the card count, holoChance is the 0-100 % holo probability of that slot; there is NO global holoRate anymore), imageName
  - getDropRates() projects rarityRates into player-facing percentages (hub « Taux » panel)
  - ManyToOne with Extension; boosters are free (no currency in v2)

**Visual config cascade:** `CardVisualResolver` (`src/Service/Card/`) resolves `Card.visualConfigOverride` → `Extension.visualConfig` → rarity defaults into a `ResolvedCardVisual` DTO, consumed by templates through the `card_visual(card)` Twig function. Edit visuals through this cascade, never per-template.

**User System:**
- **DiscordUser**: Main user entity (implements UserInterface)
  - Primary key: `discordId` (string from Discord)
  - Discord OAuth2 integration for authentication
  - OneToMany with UserCard and UserBooster

- **UserCard**: User card inventory (composite key: DiscordUser + Card). `quantity` = ALL copies, holo included; `holoQuantity` is a SUBSET of it. Total copies = `quantity`, never `quantity + holoQuantity` (same rule on `BoosterOpeningCard`) — this mistake already caused 3 bugs
- **UserBooster**: User unopened booster inventory (composite key: DiscordUser + Booster)

**Audit Entities (booster opening):**
- **BoosterClaim**: one row per daily free claim; the daily quota (2/day, reset midnight Europe/Paris) is a COUNT since midnight — no mutable counter anywhere
- **BoosterOpening** + **BoosterOpeningCard**: opening history with the RNG seed; duplicates aggregated per card (composite PK). Replaying a seed only reproduces the draw if the drawable pool is unchanged (cards published/unpublished, uniques claimed since) — there is no pool snapshot

**Redeem Codes (`BoosterCode` + `BoosterCodeRedemption`):**
- **BoosterCode**: code (canonical, uppercase, dash-free — `BoosterCodeGenerator` builds 12 chars out of an I/O/0/1-free alphabet with `random_int`), booster, quantity, maxUses (null = unlimited), uses, expiresAt (stored UTC), disabled, batchLabel, assignedTo (player a single-use code was notified to — only that player can redeem it). A "unique" code is just `maxUses = 1`; batches are a shared free-form label, not an entity
- **BoosterCodeRedemption**: audit row, unique `(code, user)` → one redemption per player whatever maxUses says
- **BoosterCodeRedeemService::redeem()**: own distribution channel — no `BoosterClaim`, so the daily quota is neither checked nor consumed, and `claimable = false` boosters are reachable. `FOR UPDATE` on the code row, then the `BoosterCodeRedemptionAttempt` DTO is validated **inside the transaction** (the locked row is what the rules read); a violation becomes a `BoosterCodeRefusedException` carrying a `BoosterCodeRefusalEnum`
- **Refusal rules**: `RedeemableBoosterCode` constraint (+ validator), ordered unknown/revoked/assigned to another player (same UNKNOWN answer and limiter charge — existence never confirmed to a third party) → expired → already redeemed → exhausted → booster not available yet (unpublished extension or no published card — refused *before* consuming a use). Only the first violation is raised, so the most specific reason wins
- Player entry: `redeemCode` LiveAction on the hub, rate limited by the `booster_code_redeem` limiter — 10/hour/player, and **only unknown codes are charged** (a success or any other refusal proves the player holds a real code). Admin: batch generation + CSV export (`/admin/booster-codes/batch`), read-only CRUDs, batch revoke/restore

**P2P trades (`TradeOffer` + `TradeOfferLine`, `src/Service/Trade/`):**
- An offer = copies of the proposer (`OFFERED`) against copies of the receiver (`REQUESTED`); statuses pending/accepted/refused/cancelled/invalidated. Published catalogue only (card + extension published): refused at creation, offer invalidated at acceptance if a card got unpublished
- **Reservation**: copies engaged by their proposer in a PENDING offer cannot be engaged elsewhere (ledger recomputed from the lines by `TradeOfferRepository::sumReservedQuantities()`, no mutable counter). The requested side is NEVER reserved (the receiver consented to nothing); it is re-checked at acceptance (the receiver's own outgoing offers do reserve). Recycling is stricter on the proposer side only: a card the player OFFERS in one of their PENDING offers is not recyclable at all (`TradeOfferRepository::findEngagedCardIds()`, re-read by `RecycleService` under lock; shown locked « ⇄ engagée dans un échange » on /recyclage). A card requested FROM the player stays recyclable — acceptance re-checks their stock anyway
- **Locking**: `UserCardRepository::lockForDebit()` (create) / `lockForCredit()` (accept, missing taker rows created at 0) — the shared FOR UPDATE of openings and recycling; players in discordId order, then card ids. Accept credits the locked rows directly (a second, refreshing lock pass would clobber the pending debits), then moves 1/1 `claimedBy` through a conditional UPDATE. `TradeOfferLine` stores quantities **per finish** (normal/holo), unlike `UserCard` where `holoQuantity` is a subset of `quantity`
- Proposer lost the copies → offer `INVALIDATED` (status committed even though the acceptance fails); receiver cannot cover → the offer stays PENDING
- **Feature flag `trades`**: `#[RequiresFeature(TRADES)]` on `TradeController`, `TradeInbox`, `TradeComposer`; `TradeOfferService::create/accept/refuse/cancel` throw `TradesClosedException` when OFF; `invalidateObviouslyInfeasible()` is a no-op and `pending_trade_offers()` returns 0 without querying; the header falls back to the « bientôt » entry. PENDING offers are FROZEN while OFF (neither cancelled nor released: their offered copies stay reserved and unrecyclable)
- UI: `/echanges` (`TradeInbox`: tabs Reçues / Envoyées / Historique = `tab` LiveProp + `showTab` action, the three panes are ALWAYS rendered and the inactive ones carry `hidden` (`.trade-pane[hidden]` forced to `display: none`), a focus (`?offre=`, fresh acceptance) switches to Historique; each offer reads « Tu donnes ⇄ Tu reçois » (`parts/_trade_lines.html.twig` over `_card_cell`, « tu en as N » from `UserCardRepository::findOwnedQuantities()`, masked = « nouvelle pour toi » on the received side, « plus en ta possession » on the given side) with a rarity digest « X t'offre 1 légendaire contre 1 rare »; received with two-step accept, sent with cancel, paginated history — 20/page, each entry a `<details>` with « Tu as donné / Tu as reçu »), `/echanges/nouveau` (player picker ranked by `TradeMatchScoreService`: distinct published cards he owns that I do not + my free duplicates he lacks, grouped queries, my side through `EngagedCopies`, his side plain possession like the composer; « Meilleur match » on the first non-zero score, « offre reçue » chip for players with a pending offer to me, client-side username search `player_search_controller.js`) and `/echanges/nouveau/{discordId}` (`TradeComposer`: universe `<select data-model="universe">` `?univers=` (empty value = all, normalized to null by `onUniverseUpdated`), name search, two columns on desktop / tabs on mobile, sticky recap bar (above the mobile tab bar) with thumbnails, rarity digest, « Vider » (`clear`) and « Envoyer l'offre »; clicking a tile's artwork (`toggle` action, `tile-toggle` button over the art, aria-label never names a masked card) selects one copy (normal first) or drops the card, steppers per finish stay; tile badges « ✚ Lui manque / Te manque », « doublon ×N », « dernier exemplaire » (last copies stay proposable, the recap bar warns), per-column chip filters `?proposes=|demandes=` all|lacks|doubles with counts, « utile d'abord » sort inside each universe — masked tiles stay card backs, no extra info), pending-offer badge in the header (`TradesNavLink` live component)
- **Received-cards reveal**: at acceptance, `doAccept()` stores `TradeOfferLine.newForTaker` (taker's locked `user_card` row empty BEFORE any copy moves — same criterion as an opening's `newCardIds`; null = legacy line or never accepted). `/echanges?offre=<id>` (`TradeInbox` `focus` prop, set by `mount()` or by a successful `accept()`) opens that offer's history entry, jumping to its history page (`TradeOfferRepository::countHistoryBefore()`), and for an ACCEPTED offer plays the reveal (`parts/_trade_reveal.html.twig` + `trade_reveal_controller.js` + `styles/trade-reveal.css`): the reader's received lines rarest (then holo, then new) last, « Nouvelle carte » stamp on `newForTaker` lines; backdrop tinted by the climax card's rarity (`--reveal-climax`), ✕ + « Retour aux échanges » (the controller's `close` target, Escape) both fire `closeReveal`, « Voir dans ma collection » just links. Unknown, foreign or pending ids are ignored silently (no oracle). Played once per arrival: `revealPending` until `closeReveal`, Mercure re-renders keep the JS state, `?offre=` dropped from the URL after load; reduced motion = shown directly. `TRADE_ACCEPTED` / `TRADE_REFUSED` payloads carry `offerId` → link `/echanges?offre=<id>` (toast included); older entries without it keep plain `/echanges`
- **Realtime** (`TradeEventAnnouncer`, called post-commit by `TradeOfferService`, no-op when `trades` is OFF): every transition (created, accepted, refused, cancelled, invalidated — at acceptance or by the display-time sweep) sends `trades-changed` `{offerId, status}` to BOTH players (other tabs, header badge); accepted also sends `inventory-changed` to both. Notifications go to the player who did NOT act: `TRADE_RECEIVED` (receiver), `TRADE_ACCEPTED` / `TRADE_REFUSED` (proposer), payload `{playerName, playerId}` (+ `offerId` for accepted/refused), link `/echanges` (`/echanges?offre=<id>` when the offer id is known). Cancel/invalidate notify nobody (the offer just drops out of the box). A refusal that changes nothing (receiver cannot cover) publishes nothing. `TradeInbox` and `TradesNavLink` re-render on `live-updates:trades-changed`; inbox actions also dispatch a local `trades:changed` browser event so the badge follows without Mercure
- **History masking**: ACCEPTED → everything in clear (every card went through the reader's hands). REFUSED/CANCELLED/INVALIDATED → only cards the reader owns or once held (`UserCardRepository::findEverOwnedCardIds()`: owned now ∪ drawn in their openings ∪ moved by their accepted trades; a zero-quantity `user_card` row proves nothing — an aborted acceptance creates some), otherwise masked: propose→cancel must never reveal a card
- Admin: read-only `TradeOfferCrudController` (« Économie » section): players, status badge, dates, lines in clear on the detail page, filters proposer/receiver/status/date
- Dev: `app:dev:trade offer <proposerId> <receiverId>` (one engageable card vs one requestable card, preferring one unknown to the receiver) and `app:dev:trade accept|refuse|cancel <offerId>` — goes through the real service, realtime included
- **Masking rule (whole trade screen)**: a card the reader does not own is rendered as a card back (`parts/_masked_card.html.twig` with `rarity`, included **without context**) labelled « Carte inconnue », rarity kept (an offer is judged on it). Decided server-side: masked entries carry `card: null` (`TradeComposer` entries, `TradeLineView`). The composer addresses cards by an opaque per-viewer HMAC token (`kernel.secret`), never the uuid — selection props and action params included; masked cards sort by token, not name, and ignore the name search (no oracle)

**Market (`MarketListing` + `MarketPurchase`, `src/Service/Market/`) — player-to-player sales paid in Youl Coin:**
- A listing = ONE copy (normal or holo) at a free integer price (1 to `MarketListingService::MAX_PRICE`); at most 3 engaged listings (`active` + `reserved_for_purchase`) per player, counted under `FOR UPDATE` on the seller's `discord_user` row. The last copy and a 1/1 (`claimedBy` follows the card) can be sold; the trade system never had a « keep one copy » rule, so nothing was lifted there (recycling keeps its own rule). Listings are visible in clear (assumed exception to the masking rule)
- **Single reservation ledger `EngagedCopies`** (`src/Service/Trade/`): pending trade offers (proposer side) + engaged listings. `TradeOfferService`, `RecycleService`, `RecycleHub` go through it, never through `TradeOfferRepository`/`MarketListingRepository` directly. It is NOT gated by the `trades` flag (`pending_trade_offers()` is the only flag-aware bit and it is just the header badge). A listed card is not recyclable at all and cannot be offered or listed twice. Creation locks the `user_card` row (`lockForDebit`) BEFORE reading the ledger
- **Escrow through the bank**, `MarketPurchaseService::purchase()`: (1) locked listing `active` + buyer ≠ seller → `MarketPurchase` `payment_pending`, listing `reserved_for_purchase`, commit; (2) HTTP `market_payment` buyer → bank with the buyer's `jwt` cookie as `X-Player-Token`, id `ytcg:market-payment:<id>`; (3) PAID → one transaction: purchase locked, then seller and buyer `user_card` rows locked in discordId order, copy moved (`claimedBy` by conditional UPDATE BEFORE any row moves), listing `sold`, purchase `card_transferred`; post-commit `inventory-changed` ×2, `MARKET_SOLD` notification to the seller (not `alreadyRead`), universe completion check for the buyer, then HTTP `market_payout` bank → seller (price − fee) → `completed`. REFUSED/UNAVAILABLE → `failed`, listing `active` again. UNCERTAIN → stays `payment_pending`
- Guard: card cannot move after the payment (copy gone, 1/1 changed hands) → `refund_pending`, listing `invalidated`, `market_refund` bank → buyer, id `ytcg:market-refund:<id>` → `refunded`. Never a card without payment, a payment without card or refund, or a double payout: each step is idempotent on its `externalIdentifier`
- **Fee**: `CoinSettings.marketFeePercent` (integer 0-100, default 5, admin « Réglages coin »), frozen on the purchase (`feeMinor`); `MarketPurchaseService::feeMinor()` uses 64-bit integer math (no float, no bcmath), which is why the price is capped
- **Reconciliation** `MarketPurchaseService::reconcile(?DiscordUser)`: `payment_pending` → `findTransaction` (found = transfer, NOT_FOUND after 10 min = `failed` + listing `active`); `card_transferred` / `refund_pending` → look the payout/refund up first, resend only if NOT_FOUND. Run by the `app:coin:reconcile-market` command (to schedule) and, for the player's own purchases, by the `kernel.terminate` listener `ReconcileMarketPurchases` on their GET requests. A refused payout/refund is only logged: the status stays and the next run retries
- UI: `/marche` (`MarketController::board`, `MarketBoard` live component, which also renders the page header — « ♡ Ma wishlist » + « Ma boutique · x/3 » = `countEngagedBySeller()`: every active listing rendered in clear with the normal card component, name search `?q=` (LIKE in the listing query), universe / rarity / finish `<select>` filters mirrored in the url, « Me manquent » `?manquantes=1` (one `NOT EXISTS user_card quantity > 0` in the same query, `findActivePage(…, $search, $missingFor)`), each listing says « te manque / tu l'as déjà » (`isOwnedByMe()`, one query per render), sort date or price beside the count, 12 per page, two-step purchase, button dead with « Solde insuffisant » / « Youl Coin indisponible »; the player's OWN listings are mixed in, marked « ★ Ton annonce » (`data-own-listing`, `live` border), never purchasable nor wishable — a « Gérer » link to the shop instead —, chip « Mes annonces » `?mine=1` restricts to them (mutually exclusive with `?wishlist=1`, which always excludes own listings)), `/marche/ma-boutique` (`MyShop`: 3 slots (empty ones link to `#vendre`), reprice / withdraw, « Mettre en vente » table of free copies per (card, finish) filtered in PHP — search, universe, rarity, finish, « Doublons seulement » (≥ 2 free copies), sort copies/rarity/name, 24 rows max — with « Dernière vente » = `MarketPurchaseRepository::findLastSalePrices()` (ONE query, correlated MAX on `requestedAt`, sale = `card_transferred` or `completed`, per card AND finish), history table Vente/Achat with status chips and the net payout « (reçu x) »). The same `MarketBoard` with `sellerId` is the shop shown on `/joueur/{id}` (no filters, renders nothing while empty). Header entry « Marché » (desktop nav only: the header has no mobile menu)
- Realtime: every listing change (created, repriced, withdrawn, reserved, reopened, sold, invalidated) broadcasts `market-changed` `{listingId, status}` on the PUBLIC `/broadcast` topic (post-commit, no personal data) — `MarketBoard` and `MyShop` re-render on `live-updates:market-changed`. The seller's toast is the `MARKET_SOLD` notification (link `/marche/ma-boutique`). The reconciliation also runs lazily at the first render of `MarketBoard` / `MyShop` for the player's own purchases
- `/recyclage` (badge « ¤ en vente », `RecycleHub::isListed()`) and the trade composer (locked tile « en vente ×n », listed cards with no free copy stay visible without steppers) show engaged listings; the composer and the recycle page never re-implement the ledger
- **Seller wallet**: `YoulCoinClient::hasWallet()` (true / false = 404 / null = coin down) is checked at listing creation and BEFORE the purchase row exists; a seller without coin wallet gets a clear refusal (a payout to a missing wallet would fail forever with the buyer already debited)
- Refusals are returned from the transaction closure and thrown outside (throwing inside `wrapInTransaction` would close the EntityManager). Admin: read-only `MarketListingCrudController` (« Annonces du marché ») and `MarketPurchaseCrudController` (« Ventes du marché »)
- Discord ids are numeric strings: PHP turns them into int array keys, so never compare a foreach key with `getDiscordId()` using `===`

**Wishlist + market alerts (`WishlistEntry`, `WishlistUniverse`, `WishlistAlert`, `src/Service/Wishlist/`):**
- **Feature flag `wishlist`** (migration inserts it OFF): `#[RequiresFeature(WISHLIST)]` on `WishlistController` and the `WishlistPanel` live component; `WishlistService` mutations throw `WishlistRefusedException` (« momentanément fermée ») and `isEnabled()` gates every read helper, `WishlistAlertService::alertListing()` and `fulfil()` are no-ops; hearts, filters and links are hidden through `feature_enabled('wishlist')` / `isWishlistEnabled()`. While OFF the data is frozen, nothing is deleted
- Two kinds of wish: **direct** (`WishlistEntry`, unique `(player, card)`, cap `WishlistService::MAX_ENTRIES` = 30 checked under `FOR UPDATE` on the player's row, idempotent re-add) and **universe watch** (`WishlistUniverse`, unique `(player, extension)`, no cap) = « all my missing cards of this universe ». A watched card matches only while the player owns none of it (`quantity > 0 OR holo_quantity > 0`)
- `/wishlist` (`WishlistPanel`): watched universes + « Ajouter un univers » select (`listWatchableUniverses()`: published universes not watched with missing cards, same grouped counts as `listUniverses()`, `watch` action on the `watchSlug` prop), wished cards x/30 (masked = « Carte repérée » card back), « En vente et qui te manquent » = the 4 newest listings of other players for cards the player owns no copy of (`findActivePage(… missingFor)`, listings are public), ♡ toggled by `toggleListingWish(listingId)`
- **Masking rule**: a card can be wished only where the player already sees it in clear — `WishlistService::canSee()` = published card AND (owned now / held once through `UserCardRepository::findEverOwnedCardIds()` / on an ACTIVE market listing). Otherwise the add is refused. `POST /wishlist/carte/{id}` answers 404 for an unseen card, identical to an unknown id (no existence oracle; removing an existing wish never needs visibility). The universe page offers only `POST /wishlist/univers/{slug}` (« Me prévenir pour mes cartes manquantes »), never a card id for a masked tile; hearts exist only on owned cards (collection, universe grid), market listings (`MarketBoard::toggleWish(listingId)`) and clear composer tiles (`TradeComposer::toggleWish(token)`, a masked token is ignored). The wishlist page (`WishlistPanel`) shows a wish in clear only while visible (`listEntries()`: owned / ever owned / listed), otherwise a card back « Carte repérée » (entries addressed by the entry's own uuid); watches show « N cartes manquantes surveillées » with no list. A wish on an owned card means « one more copy »
- **Alerts**: `WishlistAlertService::alertListing()`, post-commit and best effort, from `MarketListingService::create()` and from `MarketPurchaseService::fail()` (listing reopened). Audience = `WishlistEntryRepository::findListingAudience()` (direct wish OR watched universe + card not owned; never the seller). Dedup = unique row `WishlistAlert(player, listing)` inserted with `ON CONFLICT DO NOTHING` — only the caller that really inserted notifies, so a reopen or a retry never re-alerts (a player who started wishing since is alerted once). `WISHLIST_LISTED` payload `{listingId, cardName, universe, slug, price}`: `cardName` only for a direct wish (a watched universe never names the card), link `/marche?univers=<slug>`. `/marche?wishlist=1` is the « ♡ Ma wishlist » filter (`MarketBoard::$wishlistOnly`, same matching rule in DQL)
- **Composer**: on MY cards, badge « ♡ <name> la cherche » (+ chip « ♡ Il la cherche », wanted cards sorted first inside each universe) when the counterpart wishes it or watches its universe without owning it (`WishlistService::wantedAmong()`, only fed with my own cards — nothing about a card I do not hold)
- **Cleanup**: a direct wish is DELETED (not marked satisfied: keeps the cap free, one click to wish again) as soon as the player obtains a copy — `WishlistService::fulfil()` post-commit from `BoosterOpeningService`, `TradeOfferService::accept()` (both takers) and `MarketPurchaseService::afterTransfer()`. Universe watches stay
- Stats API section `wishlist` (totals, most wished cards, watched universes, alerts sent per day) + `players[].wishlist`; no admin CRUD (the data is player-private and already in the stats API)

**Opening streak (`StreakReward` + `OpeningStreakService`/`StreakRewardService`):**
- Streak = consecutive Europe/Paris days with ≥1 `BoosterOpening` — computed by QUERY (`BoosterOpeningRepository::findDistinctOpeningDays`, native SQL `AT TIME ZONE`, capped at 3650 distinct days: a shorter window would shift the series identity of long streaks and re-grant milestones), consecutive run walked in PHP (`OpeningStreakService` → `OpeningStreak` DTO). A series ending yesterday still counts (today's opening keeps it alive: `isAtRisk()`)
- **Series identity** = Paris day the run started; milestones every 7 days (7/14/21…). `StreakReward` is unique on `(user, series_started_on, milestone)`; granting is `INSERT … ON CONFLICT DO NOTHING` (raw SQL — a caught unique violation would close the EntityManager), triggered post-commit in `BoosterOpeningService::open()` (the streak only changes on an opening; all reached milestones are (re)inserted, so a missed grant self-heals)
- **Spending**: `StreakRewardService::chooseBooster()` — `FOR UPDATE` on the reward row, claim-like guards (claimable + published extension), credits `UserBooster` via `UserInventoryService`. Own distribution channel: no `BoosterClaim`, daily quota untouched
- Hub UI: flame chip in the hero (always visible — running / at-risk / empty states) + "Récompense de streak" banner surfacing the oldest pending reward with one button per claimable booster (`chooseStreakReward` LiveAction)

**Recycling (`RecycleService`):**
- One operation per player and Europe/Paris day, whatever the number of cards: a COUNT on `RecycleOperation` since the last Paris midnight (`RecycleOperationRepository::existsSince()`, window derived from `BoosterClaimQuotaInterface::getNextResetTime()`), no mutable counter. Checked INSIDE the transaction after a `FOR UPDATE` on the `discord_user` row (first lock, like a claim, before `user_booster` / `user_card`), so two simultaneous recyclings serialize; refusal = `DailyRecycleLimitReachedException`. `/recyclage` shows a banner with the countdown and disables the confirm button, the rest of the page stays browsable. No dev bypass
- **One booster per operation**: a recycling credits EXACTLY ONE booster (`BOOSTER_COST` = 10 points; normal copy = rarity points 1/2/3/5, holo = +1). The selection must be minimal: refused (`InvalidRecycleSelectionException`) when it is still worth >= 10 points without its cheapest copy (`RecycleService::isOvershooting()`), so only the last card added can overshoot. `RecycleHub::canAddCopy()` disables every « + » once 10 points are reached or when a copy would make the selection non-minimal; `RecycleOperation.boosterCount` stays (history, always 1)
- **« Compléter automatiquement »** (`RecycleHub::autoComplete()` → pure `RecycleAutoFill::complete()`, unit-tested): tops the CURRENT selection up to 10 points with a minimal selection in the sense of `isOvershooting()` (the cheapest copy counts the player's own picks), candidates = free copies after the keep-one rule, `EngagedCopies` (engaged cards have 0 recyclable copies) and the current selection, filters ignored — and reset after a successful fill, so every selected copy is visible (and removable) before the irreversible recycling. Ranking: lowest most precious copy, then fewest points, then the spread towards cheap copies; cards with the most spare copies first. A card's normal and holo share ONE cap (keep-one), solved as a tiny b-matching. Impossible → error « Pas assez de doublons… » or « Impossible de compléter… retire des copies ». It only fills the selection: `recycle()` re-validates as usual
- `/recyclage` layout: universe / rarity `<select>` + « Holos seulement » (`?univers=`, `?rarete=`, `?holo=`), barème, rows per universe with steppers per finish, panel « Ton recyclage du jour » (sticky right column on desktop, sticky bottom bar above the tab bar on mobile, `data-testid="recycle-bar"`)

**Duplicate fusion (`FusionService`, `FusionOperation`):**
- Rule: `FusionService::FUSION_COST` (10, the only place) FREE normal copies of one card → +1 holo of the same card, i.e. `quantity` −10+1 and `holoQuantity` +1 per fusion. Normal copies = `quantity − holoQuantity`; free = minus the `normal` side of `EngagedCopies::reservedQuantities()` (pending trade offers as proposer + engaged listings; a reserved holo never locks normals). Up to `MAX_FUSIONS_PER_OPERATION` (10) fusions of ONE card per operation; refused for a 1/1 (`uniqueFlag`), a DRAFT card or an unpublished universe (`FusionService::isFusable()`). No keep-one rule (the result is a holo). No daily limit
- Concurrency: one transaction, `UserCardRepository::lockForDebit()` on the card row (the holo credit lands on the same locked row, so no `lockForCredit`), THEN the ledger is read — an offer or listing committed meanwhile is seen. Refusals leave the closure as values and are thrown outside (a throw inside `wrapInTransaction` closes the EntityManager). Post-commit `inventory-changed`. No notification, no universe-completion check (no new card), and NOT counted as « drawn by the player » for the completion reward
- `FusionOperation` (player, card, `fusionCount`, `copiesConsumed`, `holosCreated`, `fusedAt`): audit + stats, read-only admin CRUD « Fusions » (« Économie »); a fused card cannot be deleted (guard in `CardCrudController`)
- **Feature flag `fusion`** (inserted OFF by the migration): `#[RequiresFeature(FUSION)]` on `FusionController` and the `FusionHub` Live Component, `FusionService::fuse()` throws `FusionClosedException`, the `feature_enabled('fusion')` guard hides the collection link. UI: `/fusion` (not the collection page: « Prêtes à fusionner » (`getReady()`, ≥ 1 fusion on free copies, count badge on the « Fusion » tab) and « Presque » (`getAlmost()`: ≥ 10 normals but some held by a listing → « Retirer de la vente » link to the shop, or by a pending offer → « Voir mes échanges »; only NORMAL copies on sale count as « en vente » — `EngagedCopies::listedQuantities()` — a listed holo never locks the normals); two-step ask → confirm with a fusion counter; « ¤ en vente / ⇄ en échange » badge on engaged copies; light `.fusion-flash` banner animation, plain CSS in `theme.css`)
- Stats API: `fusion` section (totals, perDay, topCards, topPlayers) + `players[].fusion` counters + `meta.gameRules.fusionCostCopies / fusionMaxPerOperation`

**Feature flags (`FeatureFlag` + `FeatureFlags`):**
- `FeatureEnum` (`trades`, `recycling`, `universe_rewards`, `fusion`, `wishlist`); one `FeatureFlag` row per case (PK `name`), created OFF by the migration — a missing row is OFF. Test and dev fixtures switch them all ON; "OFF" tests flip the flag with `tests/FeatureFlagTrait.php`
- `App\Service\Feature\FeatureFlags::isEnabled()/assertEnabled()`: one query per request (memoized, `ResetInterface`)
- `#[RequiresFeature(FeatureEnum::X)]` (class or method, repeatable) → `RequiresFeatureListener` on `kernel.controller_arguments` answers 404, sub-requests included. Put it on the page controller AND the Live Component class: `/_components/...` actions and re-renders bypass the page controller
- Services guard their own entry points too (`RecycleService::recycle()` → `RecyclingClosedException`); templates use `feature_enabled('recycling')` (unknown name = error). Audit data and admin deletion guards are never flag-dependent
- Admin: « Fonctionnalités » (`FeatureFlagCrudController`, edit only)

### Youl Coin (`src/Service/Coin/`)

- The coin (neighbour repo `youl-coin-api`) is the game currency, never required for the free loop. **Never a broken page**: `YoulCoinClient` (scoped client `youl_coin.client`, Bearer key, 2 s timeout, base URI `YOUL_COIN_API_URL` = the coin's php service on the shared Traefik network) turns any network/5xx/decoding failure into `null` = « unavailable » (logged), and a 404 wallet into a zero balance. Callers must handle `null`: header shows « — YLC », buy/sell must refuse with a clear message
- `CoinAmount`: minor units as string (1 coin = 10^8), never a float; `format()` gives the French display (thin-space thousands, decimal comma, no useless decimals)
- `WalletBalances`: per-player balance in `cache.app` (60 s; « unavailable » cached 10 s so a coin outage does not cost a timeout per page); `store()` overwrites it. Header: `wallet_balance()` Twig function + `wallet_balance_controller.js` (updates on `live-updates:wallet-changed`), chip links to `YOUL_COIN_HUB_URL`
- **Transaction description**: `debitToBank()` / `creditFromBank()` take an optional `?string $description` (trimmed, cut at 140 chars with « … », omitted when empty) shown in the coin's player history as « Youl TCG · <description> ». Sent by every flow: booster purchase (pack name), universe reward (« Univers X complété »), market payment / payout / refund (« <carte>[ holo] · vendue par … » / « … achetée par … (commission x YLC) » / « … achat annulé »). Built from the stored entities at send time; the coin ignores it in the idempotence comparison, so a replay after a rename is harmless
- **Webhook** `POST /webhooks/youl-coin` (`YoulCoinWebhookController`, firewall `webhooks` without JWT): `X-Youl-Signature: sha256=hmac(secret, "<X-Youl-Timestamp>.<raw body>")` checked by `WebhookVerifier` (`hash_equals`, ±300 s, empty `YTCG_WEBHOOK_SECRET` refuses everything) → 401; bad JSON → 400; else 204. Each known wallet: `WalletBalances::store()` + `wallet-changed` `{balance, formatted}` on the private topic; unknown players ignored
- Env: `YOUL_COIN_API_URL`, `YOUL_COIN_HUB_URL`, `YOUL_COIN_API_KEY`, `YTCG_WEBHOOK_SECRET` (the last two are prod secrets, same webhook secret as the coin). In test every HTTP call goes through `tests/Support/CoinMockResponses` (queue a `MockResponse` to simulate an outage)

### Booster purchase (`BoosterPurchaseService`, `BoosterPurchase`)

- Boosters flagged `purchasable` with a `purchasePrice` (whole coins) are sold in the hub « Boutique » (`BoosterHub`, two-step confirm like trades): **one purchase per player and Paris day**, all boosters together (`ParisDay`, COUNT of `pending` + `completed` rows since midnight — `failed` costs nothing). Own channel: no `BoosterClaim`, free claim quota untouched. `BoosterAvailabilityService::isPurchasable()/filterPurchasable()` = purchasable + price + distributable (published extension, drawable pool)
- **Flow**: (1) tx: `FOR UPDATE` on the `discord_user` row, guards + quota, `BoosterPurchase` `pending` committed; (2) HTTP debit OUTSIDE any DB tx — `YoulCoinClient::debitToBank()` (`CoinTransactionTypeEnum`, also used by `creditFromBank()`): player wallet + cached bank wallet, `POST /api/transactions` type `purchase`, `externalIdentifier = ytcg:booster-purchase:<purchase id>` (idempotent on the coin), `X-Player-Token` = the request's `jwt` cookie; (3) tx: `refresh(LOCK)` the purchase, still `pending` → credit `UserBooster` + `completed`; then `inventory-changed` and the cached balance is dropped (the coin webhook refreshes it)
- **Outcomes** (`CoinPayment`): PAID → completed; REFUSED (4xx: 422 balance, 403 token, 409 payload) and UNAVAILABLE (wallets unreadable, nothing sent) → `failed` + French message; UNCERTAIN (timeout, 5xx, unreadable 201) → stays `pending` (« paiement en cours de vérification »), quota held
- **Reconciliation**: `reconcilePending()` asks the coin by `externalIdentifier` — found → completed (once: lock + status check), not found for ≥ 10 min → failed, unreachable → still pending. Run on every hub render for the player AND by `bin/console app:coin:reconcile-purchases` (schedule it regularly, no cron shipped). Never a booster without payment, never a double credit
- Admin: `BoosterCrudController` (Achetable + Prix, price required by an entity callback), read-only « Achats de boosters » (« Économie »), booster deletion blocked while purchases reference it

### Universe completion reward (`UniverseCompletionChecker`, `UniverseRewardService`)

- **Feature flag `universe_rewards`** (shipped OFF in prod since players farmed it by lending each other the missing card through trades): OFF = `UniverseCompletionChecker::checkAfterCredit()` and `rewardCompleted()` are no-ops (no row, no payment, no notification), `UniverseRewardService::pay()/payPending()` pay nothing, `RetryPendingRewards` does nothing, `app:coin:pay-pending-rewards` and `app:coin:grant-completed-universes` exit with FAILURE. Pending/failed rows stay as they are; a universe completed while OFF is only rewarded later by the catch-up command
- **Status `cancelled`** (admin batch action « Annuler » on the read-only CRUD → `UniverseRewardService::cancel()`, row locked): never paid again (`findToPay` only reads pending/failed, `pay()` and `settle()` skip it — a credit landing after a cancel is logged as a warning to reverse by hand), excluded from the dashboard alerts, the rewards series and the bank « out » flow (they only read `pending`/`failed`/`paid`). A paid reward can be cancelled too: the coins must then be reversed by hand in the youl-coin admin
- A player earns the reward of a universe when they still own (`quantity > 0`) every PUBLISHED non-unique card of a PUBLISHED extension **and pulled at least one copy of each in their OWN booster openings** (any channel: claim, code, purchase, streak, recycle), **1/1 uniques excluded** (`CardRepository::countPublishedNonUniqueByExtension()` / `UserCardRepository::countDrawnOwnedNonUniqueByExtension()` and `…ByPlayerAndExtension()` for the catch-up; the displayed completion % is unchanged and still counts traded / bought cards). Empty (or uniques-only) universes never reward
- **Drawn-by-owner rule** (phase 26, answer to the trade / market farming): the two count queries add `EXISTS (SELECT 1 FROM BoosterOpeningCard boc JOIN boc.boosterOpening bo WHERE boc.card = c AND bo.discordUser = uc.discordUser)` (`UserCardRepository::DRAWN_BY_OWNER`), still grouped, never per card. Cards received by trade or bought on the market stay in the collection but never count; once the missing card is pulled, the next opening re-triggers the check. No retroactivity: existing `UniverseCompletionReward` rows (paid, pending, failed) are untouched, the catch-up only inserts for players eligible under the new rule. Pitfall: a card pulled then given away must be owned again to count, and tests creating `UserCard` rows directly must also record a draw (`tests/DrawnCardTrait.php::recordDraw()`) or no reward fires. UI: the universe page shows « Récompense : x/y cartes tirées par toi » (`UniverseController::rewardProgress()`, hidden while the flag is OFF or the amount is 0)
- **Single entry point**: `UniverseCompletionChecker::checkAfterCredit(DiscordUser, iterable<Extension>)`, called POST-commit by every service that credits cards (`BoosterOpeningService`, `TradeOfferService::accept` for both takers — the future market too) with only the extensions of the cards credited. Best effort: failures are logged, never thrown
- One reward per (player, universe) **forever**: `UniverseCompletionReward` unique on both, inserted by raw `INSERT … ON CONFLICT DO NOTHING` (amount frozen at that moment: `Extension.completionRewardCoins` ?? `CoinSettings.defaultUniverseRewardCoins`, 500 by default; 0 = trace row already `paid`, nothing paid nor notified). `CoinSettings` is a singleton row (id 1, seeded by the migration and by `fixtures/shared`), edited in the admin « Réglages coin »
- **Payment**: `YoulCoinClient::creditFromBank()` type `reward`, `externalIdentifier = ytcg:universe-reward:<id>`, no player token. PAID → `paid` (lock + status check) then a `UNIVERSE_COMPLETED` notification, NOT `alreadyRead` (the coins arrive asynchronously, not as something the player watched); REFUSED (4xx, e.g. empty bank) → `failed` + `error` log; UNAVAILABLE/UNCERTAIN → stays `pending`. The credit is idempotent on the coin, so retrying is just calling it again (no lookup needed)
- **Retry**: `RetryPendingRewards` (kernel.terminate, after the response, GET pages of a logged-in player, pending rewards older than 60 s) and `bin/console app:coin:pay-pending-rewards [--retry-failed]` (schedule it regularly; `--retry-failed` after an admin refilled the bank)
- **Catch-up at deployment**: `bin/console app:coin:grant-completed-universes [--dry-run] [--player=<discordId>]` rewards the universes completed BEFORE the feature (the checker only fires after a credit). `UniverseCompletionCatchUp::findMissing()` crosses three grouped queries (published totals, owned counts per player × universe, existing rewards), then each hit goes through `UniverseCompletionChecker::rewardCompleted()` — same amount rule, `insertIgnore`, payment and notification as the live path. `--dry-run` lists (player, universe, amount) + the total to provision in the bank, writes and calls nothing. The total covers paid, pending and failed rewards; replaying does nothing; failures → `app:coin:pay-pending-rewards --retry-failed`
- Admin: read-only « Récompenses d'univers » (« Économie », batch « Annuler » only), extension field « Récompense de complétion (coins) » (empty = default, 0 = none), extension deletion blocked while rewards reference it

### Booster Opening Flow (`src/Service/Booster/`)

1. **BoosterClaimService::claim()** — asks the quota policy (`BoosterClaimQuotaInterface` / `DailyBoosterClaimQuota`) for remaining claims, credits `UserBooster` via UserInventoryService, persists a `BoosterClaim`. In dev only, the `UnlimitedBoosterClaimQuota` decorator (`#[When(env: 'dev')]`) lifts the limit unless `BOOSTER_DAILY_LIMIT_ENABLED=true` is set in `.env.dev` — prod code carries no bypass
2. **BoosterOpeningService::open()** — one transaction: pessimistic-locked inventory debit, seeded `CardDrawer::draw()` (per-slot weighted rarity roll, uniform pick in the tier, fallback to the nearest tier with cards, holo roll), duplicate aggregation, `UserCard` credit (`UserInventoryService::addCards()`), audit persistence
3. **RandomService** (`src/Service/Random/`) — seedable `Random\Randomizer` wrapper; the seed is stored on `BoosterOpening`
4. **BoosterAvailabilityService** — single source of truth for "can this booster be claimed / opened / drawn" (claimable, published extension, drawable pool). Every distribution channel must go through it rather than re-implementing the guards
5. UI: `/boosters` is the hub (`BoosterHub` Live Component — claim, redeem code, streak reward, per-universe completion on each pack from two grouped queries, « Prêts à ouvrir » section `#prets` on top (owned + drawable packs, `readyCount`; the « En stock » header chip counts the same), then « Tous les packs » = one tile per universe with its variants inside and a `+` corner button; filter « Tous / Incomplets / Payants » = `filter` LiveProp mirrored as `?filtre=tous|incomplets|payants` (unknown = tous), sort `sort` LiveProp `?tri=completion|az`); opening happens on the dedicated page `/boosters/{id}/open` (`BoosterOpening` Live Component + three.js pack `pack_opening_3d_controller.js`, 2D fallback when WebGL/GLTF is unavailable). Layout: pack + « Tes cartes · x / n révélées » slots on the left; aside (folded behind « Voir le contenu et les taux » under lg) with « Taux de ce pack » (`getPackRates()` = per-slot rates averaged over the slots, + per-card detail) and « Contenu du set » (`x / y trouvées`, owned cards in clear through `_card_cell`, the others card backs with their rarity only; the name search and the « Manquantes » toggle are client-side in `set_contents_controller.js` and match owned cards only — a masked tile has an empty `data-name`). Cards FIRST won by the current draw stay masked (`is-pending`, real cell hidden) until `booster_opening_controller.js` swaps them in after their flip. End-of-opening summary `getRecap()` (best find = 1/1 › rarity › holo › new, n cards / k new, universe completion before → after from the already loaded catalogue + pre-draw owned set, no extra query) is rendered with the draw but `hidden` until the last card is face-up and « Voir le récap » (or a tap) shows it; « Ouvrir le suivant » seals the pack and hides it BEFORE the `open()` round-trip (never show the next draw — cf. #247). Unflipped tracker cards are `visibility: hidden`, not just transparent. An owner can open a booster even if its extension was unpublished since (accepted product rule)

**Concurrency rules:** every write on inventory rows (`user_booster`, `user_card`) happens under a pessimistic lock (`FOR UPDATE`) inside the transaction, locks taken in a deterministic order (by card id) to avoid deadlocks. A plain find-modify-write on `user_card` is a lost update: two concurrent transactions read N, both write N+1. Refusals thrown inside `wrapInTransaction` close the EntityManager — never write after a caught refusal in the same request.

**Common Traits:**
- `IdUuidTrait` (from barlito/utils **>= 2.0.1 only**): UUID primary keys. Older versions typed `$id` as `?string` against the UuidType column, making Doctrine flag `id` as changed on every hydrated entity (each flush rewrote every loaded row and trashed updated_at) — fixed upstream in barlito/utils#13.
- `TimestampableEntity` (Gedmo): createdAt/updatedAt timestamps
- `HasVisualConfigTrait` (`src/Entity/Traits/`): shared VisualConfig accessors of Card and Extension

**Time zones:** everything is stored in UTC; Europe/Paris is applied only at business boundaries (daily quota reset, streak days, admin display). Doctrine binds datetimes WITHOUT converting their time zone → convert to UTC at the repository boundary.

### Authentication Flow

1. User visits protected route without JWT
2. **JwtNotFound** listener redirects to external Discord OAuth2 flow
3. OAuth2 provider returns JWT token (set as cookie)
4. **JwtInvalid** listener auto-creates DiscordUser if not exists (pulls from JWT payload)
5. **JwtAuthenticated** listener syncs roles from JWT to database on each request, **filtered by app prefix** through `TokenRoleMapper` (`src/Service/Security/`): only `ROLE_YTCG_*` token roles are kept, prefix stripped (`ROLE_YTCG_ADMIN` → `ROLE_ADMIN`). They are managed from the youl-coin admin (« Joueurs » screen); the coin's own `ROLE_ADMIN` has NO effect here. `JwtInvalid` (player creation), `app:dev:forge-jwt` and `JwtAuthTrait` use the same mapper (`toToken()` for forged tokens)
6. JWT token stored in cookie (lifetime: 900s, secure, httpOnly, samesite: lax)

**Important:** User creation happens automatically via JwtInvalid listener. Never manually create DiscordUser entities in code.

### Realtime (Mercure, `src/Service/Realtime/`)

- Hub = FrankenPHP's built-in Mercure (`.docker/franken/Caddyfile`), same origin under `/.well-known/mercure`, bolt transport in `/app/var/mercure.db` (never on the `/data` volume: an old root-owned volume breaks the boot), no anonymous subscribers. One secret (`MERCURE_JWT_SECRET`) signs publisher and subscriber JWTs; Caddy reads it from the real env (compose), never from `.env*`
- **Protocol 1.0 (modern mode, no `protocol_version_compatibility`)**: tokens are RFC 9068 access tokens (`typ: at+jwt`, `authorization_details`) signed by symfony/mercure (`config/packages/mercure.yaml`, `jwt.claims`). `iss` = `MERCURE_JWT_ISSUER` (the app's origin) must equal the Caddyfile `issuer` block (`MERCURE_TRUSTED_ISSUER` in compose); `aud` = `MERCURE_PUBLIC_URL` must equal `resource_identifier` (`MERCURE_RESOURCE_IDENTIFIER` in compose) — pinned because TLS ends at Traefik (the hub would derive an `http://` audience) and PHP publishes through `http://localhost`. Caddy-only var names on purpose: a real `MERCURE_PUBLIC_URL` in the dev container would override `.env.test`. `client_id` = `youl-tcg`; `sub` = `youl-tcg` for the publisher token, the player's topic IRI for subscriber cookies. A mismatch = 401 on every subscription and publish
- Topics are IRIs rooted on the hub's public origin (`RealtimeTopics`): `/users/{discordId}` = private per-player topic
- **Publishing**: `UserEventPublisher::publish(DiscordUser, UserEventEnum, payload)` → private update `{type, payload}`. Always call it AFTER the transaction committed (never inside `wrapInTransaction`); failures are logged, never rethrown. PHP publishes over HTTP (`MERCURE_URL`, in-container), so CLI works too; http_client timeouts are capped (framework.yaml)
- **Subscribing**: the layout calls `live_updates_url()` (`RealtimeExtension`), which sets the `__Secure-mercure_access_token` cookie (pinned on both sides, also in dev/test) granting ONLY the player's own topic(s); the URL uses `match=` (the 0.x `topic=` is a 400). A token's grants only filter PRIVATE updates: subscribing to another player's topic connects but delivers nothing; `/broadcast` is public. `live_updates_controller.js` opens one EventSource and redispatches each message as a `live-updates:<type>` window event — Live Components listen with `data-action="live-updates:<type>@window->live#$render"` (BoosterHub re-renders on `inventory-changed`)
- **Toasts**: `toast_controller.js` in the layout; dispatch `toast:show` on window with `{message, title?, link?}` (internal links only). `live-updates:toast` is wired to it
- Tests: `App\Tests\Support\SpyHub` decorates the hub in test (records updates, never hits the network). Dev check: `bin/console app:dev:notify <discordId> [message] [--link=/…]`

### Notification center (`src/Service/Notification/`)

- **Notification** entity: `recipient` (nullable — null = broadcast to every player), `type` (`NotificationTypeEnum`), `payload` (JSON, scalars only), `createdAt`, `readAt` (personal entries only). Broadcast read state = `DiscordUser.notificationsSeenAt` (falls back to the player's sign-up: no backlog of older broadcasts) + one `NotificationBroadcastRead` row per broadcast opened individually (`insertIgnore`, purged by « tout marquer comme lu »). Unread = personal `readAt IS NULL` + broadcasts `createdAt > seenSince` without a read row
- Never store text/HTML: `NotificationRenderer` renders text + link from type + payload; links come from route names only (internal by construction)
- `NotificationService::notify(?DiscordUser, type, payload, alreadyRead)`: persist, then push `notification` (private topic, or the PUBLIC `/broadcast` topic — no personal data there). Post-commit only; best effort (failure logged)
- Emitted: `UNIQUE_PULLED` (broadcast from `BoosterOpeningService`, names the player + universe, NEVER the card), `STREAK_REWARD_AVAILABLE` (only when `StreakRewardRepository::insertIgnore` really inserted), `BOOSTER_CREDITED` for code / streak choice / recycle — all three are the player's own action in the same request, so they are stored `alreadyRead` + `silent` (history only, no badge, no toast); a future credit NOT triggered by the player (admin grant, trade) must pass `alreadyRead: false`. `WISHLIST_LISTED` from `WishlistAlertService` (see Wishlist; never `alreadyRead`), `ANNOUNCEMENT` / `BOOSTER_CODE` from the admin (below). `TRADE_RECEIVED` / `TRADE_ACCEPTED` / `TRADE_REFUSED` from `TradeEventAnnouncer` (see P2P trades), never `alreadyRead`
- UI: `NotificationBell` live component in the header (badge, last 15 split « Nouveau » (unread + the daily boosters entry « Récupérer › ») / « Plus tôt », icon squares coloured per icon, « Voir › » on unread linked entries, no « Tout l'historique » link (no such page), "tout marquer comme lu", entry click = mark read + redirect — broadcasts included; opening the dropdown marks read the unread entries WITHOUT a link, still highlighted for that render via `justRead`), re-rendered on `live-updates:notification`, toasts via `toast_controller`. "Daily boosters available" is NOT stored: computed on render from the claim quota, toasted client-side once per Paris day (`notification_bell_controller.js`, timer from `BoosterClaimService::getSecondsUntilReset()`)
- Dev: `app:dev:notify <discordId> --notification=unique|streak|credited`
- `NotificationRenderer::describe()` returns a `NotificationContent` (icon, text, `?link`, `?body`); with a body the toast uses text as title and body as message. A null link = entry click only marks read
- **Links under a feature flag**: a link to a page that 404s while its flag is OFF is rendered `null` at render time (bell, toasts, entry click): `TRADE_*` while `trades` is OFF, and an announcement link to `/echanges`, `/recyclage`, `/fusion`, `/wishlist` (`NotificationRenderer::FLAGGED_PATHS`) while the matching flag is OFF. The entry stays readable and is marked read like any linkless entry. Links to always-on pages (market, universe, profile) are kept. A new notification type linking to a flagged page must follow the same rule

### Admin announcements & code notifications

- `/admin/announcements` (`AdminAnnouncementController`, `AnnouncementType` → `AnnouncementDraft`): title (120) + plain-text message (1000) + optional link, to every player (ONE broadcast row) or a selection (`RecipientTargetType`, EA local autocomplete; one row per player). `AnnouncementService::send()` → `NotificationService::notify(ANNOUNCEMENT)`
- **Links**: `InternalLink` constraint + `InternalLinkPolicy::toInternalPath()` — a `/path` (no `//`, no `\`, no whitespace/control chars) or an http(s) URL on the app host, stored reduced to its path; the renderer re-checks `isInternalPath()` at render time. Text is always escaped (`whitespace-pre-line`, never `|raw`)
- **Send log**: `Announcement` entity (type ANNOUNCEMENT|BOOSTER_CODE, author, recipients ManyToMany — empty = broadcast, sentCount, context), read-only `AnnouncementCrudController` at `/admin/send-log`
- **Code notifications** (`BoosterCodeNotifier`): payload `{code, quantity, boosterName, message}`, link `/boosters?code=CODE` (hub `mount(?code)` pre-fills and highlights the field, never auto-submits). Batch screen option: single-use + selection = one personal code per player (count = selection size, each code `assignedTo` its player); multi-use = ONE code, same for everyone (broadcast allowed). Refused: single-use to all, several multi-use codes, selection larger than the remaining uses, non-distributable pack. CRUD action « Notifier » (`/admin/booster-code/{id}/notify`): refused on revoked/expired/exhausted codes; a single-use code goes to exactly one player, and never to another one once assigned. A single-use code is never in a broadcast (LogicException guard)

### Controllers

**Frontend (`src/Controller/`):**
- **BaseController**: Homepage « Salut <pseudo> » with 3 random published cards (cached daily, key `daycards`), a summary sentence (`HomeDashboardBuilder::headline()`, built from the real QG data), « À faire aujourd'hui » tiles + collection/rank/streak/wishlist band, upcoming-universe teaser (no « Me prévenir » button)
  - `HomeDashboardBuilder` (`src/Service/Home/`) feeds the player blocks: « Ton QG » (`today()`: claims left + countdown, unopened packs, streak, rank/completion, then one tile per feature flag ON — pending trades received, fusions available on FREE normal copies via `EngagedCopies`, recycling done today, wished cards other players sell), « Presque complets » (`universesToFinish()`: the 3 started-but-unfinished universes with the highest completion, same formula as `/univers`, + self-drawn reward progress while `universe_rewards` is ON and the universe is not rewarded yet), « En direct » (`community()`, cached 5 min in `cache.app` key `home_community`: last 7 days legendary / 1/1 pulls, 1/1 found/total, holo copies, accepted trades, fusions, distinct openers on 7 days; `latestListings()`: the 4 newest listings of OTHER players, live)
  - Masking: the pull feed exposes player + rarity + universe only, NEVER the card (name, id, artwork); listings are the assumed market exception
  - Routes: `/` (homepage), `/boosters` (hub), `/extensions` (301 → `/univers`)
  - Uses custom `CardRepository::findRandomCardId()` with RANDOM() DQL function
- **BoosterController**: `/boosters/{id}/open` (route `booster_open`) — dedicated opening page, redirects to the hub when the player owns none
- **CollectionController**: `/collection/{slug?}` (route `collection`) — the player's own profile + collection: « Par univers » strip (`CompletionStripBuilder`, `parts/ui/_universe_strip.html.twig`), full published catalogue with missing cards face down (rarity shown), server-side GET filters (`CollectionQuery` ← url, applied in PHP by `CollectionBrowser`, no query): `?filtre=toutes|possedees|manquantes`, `?q=` name search, `?rarete=<rarity>`, `?finition=holo|normale` (owned cards with a copy of that finish), `?tri=univers|rarete|nom|quantite` (univers = per-universe sections, the others flatten the grid with the universe in each cell). Unknown values fall back to the default. **Masking**: the name search NEVER matches a card the player does not own (no oracle on hidden names), and the name/quantity sorts put face-down cards last in catalogue order. Desktop selects auto-submit (`collection_filters_controller.js`, drops empty params); under md they sit in the « Filtres · n » panel with « Appliquer ». Legacy `?extension=<uuid>` → 301 to the slug. `/joueur/{own discordId}` redirects here
- **OpeningHistoryController**: `/mes-ouvertures` (route `opening_history`) — paginated opening history + « Ma chance » luck stats (`OpeningLuckStatsProvider`)
- **LogoutController**: `/logout`
- **WishlistController**: `/wishlist` (« Ma wishlist », `WishlistPanel`) + the two POST toggles `/wishlist/carte/{id}` and `/wishlist/univers/{slug}` used by the static pages through `wish_toggle_controller.js` (see Wishlist)
- **UniverseController**: `/univers` (index of published extensions with per-universe completion, split « À compléter » / « Complétés » / « Bientôt », server-side search `?q=` on the name and sort `?tri=presque` (default, completion desc) `|recents|az`) + `/univers/{slug}` (pokédex page: banner carousel, full description, personal completion, set grid with unowned cards masked behind the card back (rarity kept, via `_card_cell`) and filter `?filtre=possedees|manquantes`, related boosters using the hub's claimable-or-owned visibility rule, unique 1/1 drop status without revealing the holder)
- **LeaderboardController**: `/classement` (route `leaderboard`) + `/joueur/{discordId}/{slug?}` (route `leaderboard_player` — discordId, not username: usernames are not unique; your own id redirects to `/collection`). `LeaderboardService` (`src/Service/Leaderboard/`) ranks every player from one grouped query per metric (never one query per player): `?tri=completion|holos|packs` (`LeaderboardSortEnum`, unknown = completion) sorts on that metric, then the completion order (distinct → total copies → username → discordId); the displayed rank is the position in the chosen ranking (`getEntryFor()` stays on completion). « ⇄ Échanger » per row and « Proposer un échange » on a profile only with the `trades` flag. A profile's « Entre vous deux » panel = `TradeMatchScoreService::scoreAgainst()` (same rules as the player picker, constant query count); its shop is `MarketBoard` with `sellerId` (`isOwnedByMe()` → « te manque / tu l'as déjà »). Every public counter is computed on the PUBLISHED catalogue (card AND extension published), otherwise it diverges from its denominator
- **Profile comparison** (`ProfileComparisonService`, `ProfileCardStateEnum`): the visited profile is crossed with the visitor's collection over the whole published catalogue — 4 states `common` / `profile-only` / `visitor-only` / `missing-both`. A card renders in clear ONLY if the visitor owns it too, otherwise the shared `parts/_masked_card.html.twig` card back (also used by the universe page and the collection) with zero name/artwork leak in the DOM. Exception by product decision: a 1/1 reveals WHO holds it (chip), never its name or artwork

**Admin (`src/Controller/Admin/`):**
- **Theme « Violet Arcade » (dark only)**: `assets/styles/admin/theme.css` (unlayered, so it beats EA's cascade layers without `!important`; a Bootstrap `!important` utility lives in `vendor` and is only beaten by an `!important` in the earlier `ea-overrides` layer — see `.text-muted` —, so prefer EA's `badge-*` classes over `bg-*` utilities) overrides EA5's CSS variables on `.ea-dark-scheme` — violet-tinted `--gray-*` ramp, `--ea-primary` #a435f0, `--ea-radius: 0`, buttons/badges/alerts/tables/forms, Space Grotesk / Inter / JetBrains Mono (Google Fonts via `addHtmlContentToHead`). Dark is FORCED: `Dashboard::disableDarkMode()` hides EA's light/dark/auto selector and `templates/bundles/EasyAdminBundle/layout.html.twig` replaces EA's color-scheme script with one pinning `ea-dark-scheme` before the first paint (EA's own handler would fall back to light once dark mode is disabled). Admin styles must target `.ea-dark-scheme` and the `--va-*` tokens of theme.css
- **Menu** (`DashboardController::configureMenuItems()`, locked by `AdminLayoutTest::testMenuIsGroupedAndKeepsEveryEntry`): Tableau de bord · Contenu (Cartes, Ajout en masse, Univers, Bannières d'univers, Boosters) · Distribution (Générer des codes, Codes, Utilisations de codes, Annonces, Historique des envois) · Économie · lecture seule (Joueurs, Ouvertures, Récupérations, Échanges, Annonces du marché, Ventes du marché, Achats de boosters, Récompenses d'univers, Fusions) · Réglages (Fonctionnalités, Réglages coin, API admin, Guide admin) · « Retour au site » in an unlabeled group (`ytcg-menu-exit`). A new CRUD goes in one of these groups, never a new section
- **DashboardController**: EasyAdmin entry; `/admin` renders the economy dashboard (`?period=7|30|90`, `EconomyPeriodEnum`). `EconomyStatsProvider` (`src/Service/Admin/`) builds an `EconomyDashboard` DTO from native SQL aggregates — one grouped query per indicator, UTC timestamps bucketed into Europe/Paris days in SQL — cached 5 min per period in `cache.app`; `EconomyChartFactory` turns it into `symfony/ux-chartjs` charts. The admin loads its own `admin_dashboard` importmap entrypoint (Stimulus + chart controller only, Violet Arcade palette hard-coded in `assets/admin_dashboard.js`). Coin alerts render as an « À traiter » banner at the top of the page. Rarity « expected » = configured rates of the opened boosters weighted per slot × openings, uniqueChance → a separate 1/1 bucket, empty tiers remapped with `CardDrawer::nearestAvailableRarity()` over TODAY's pool (approximation, documented in the provider). Active player = opening, claim, trade, booster purchase, listing or market purchase action (`ACTIVITY_SOURCES`: table + player column + timestamp column + optional condition — offer created by the proposer, accepted/refused by the receiver on `resolved_at`, cancelled by the proposer; invalidated offers never count). Trades block: offers created/accepted/refused per Paris day + acceptance rate = accepted / (accepted + refused)
- **Youl Coin block** (`CoinEconomy` DTO, `EconomyStatsProvider::buildCoinEconomy()`): tables of ytcg ONLY, the coin API is never called (so it is ytcg's view of the bank, not its real balance). Booster purchases `completed` per `resolved_at` day + breakdown per booster; universe rewards `paid` per `paid_at`; market **sale** = `card_transferred` or `completed`, per `requested_at` day (volume, fees kept by the bank, average price per rarity), refunded/failed/pending are not sales. Bank flows in minor units (`price::bigint` — an INT × 10^8 overflows): in = completed booster purchases + market payments received (`card_transferred`, `completed`, `refund_pending`, `refunded`), out = paid rewards + payouts (`price − fee_minor` of `completed`) + refunds (`refunded`). `payment_pending` counts as neither. Alerts (`CoinAlerts`, all-time current state, not period-bound) list pending/failed purchases and rewards and market purchases in `payment_pending` / `card_transferred` / `refund_pending`, each linking to its filtered read-only CRUD with the reconcile command (`app:coin:reconcile-purchases`, `app:coin:pay-pending-rewards`, `app:coin:reconcile-market`)
- **CardCrudController**: Card management with custom ImageField, live preview (`CardPreviewController`, `/admin/card-preview/{id}`), batch publish/draft actions
- **ExtensionCrudController** / **ExtensionBannerCrudController**: Extension (upcoming flag uniqueness handled in persist/update) and universe banners
- **BoosterCrudController**: Booster management — rarityRates edited as a form collection (`BoosterSlotType` + `RarityWeightsType`), validated by the ValidRarityRates constraint
- **AbstractGuardedCrudController**: base for CRUDs whose deletion must be refused with an explicit message when rows still reference the entity (count references BEFORE trying: a failed flush closes the EntityManager). **AbstractReadOnlyCrudController**: base of the read-only economy screens (DiscordUser, BoosterClaim, BoosterOpening, BoosterCode, BoosterCodeRedemption)
- Custom admin pages: `/admin/cards/batch` (bulk card import, PNG/JPEG/WebP), `/admin/booster-codes/batch` (+ `/export` CSV), `/admin/api` (admin API token), `/admin/guide` (French admin handbook). Custom routes under `/admin` go through the EA dashboard, which injects its routeParams as request ATTRIBUTES (read them as controller arguments, not `$request->query`); any `linkToCrudAction` action needs `#[AdminRoute]`
- Wide index lists scroll horizontally inside their panel (`admin.css`: grid columns `min-width: 0`, `.content-body` `overflow-x: auto` + `position: relative`); the row action dropdowns use a fixed Popper strategy (`scripts/admin/datagrid-scroll.js` sets `data-bs-popper-config`) so the scroll box never clips them. Never hide columns per breakpoint instead
- An `AssociationField` pointing at a composite-key entity (UserCard, BoosterOpeningCard) 500s — use a virtual field + `setTemplatePath()`. EA filters target the Doctrine property (`uniqueFlag`), not the virtual field (`unique`)
- `CardStatusEnum`, `ExtensionStatusEnum` and `CardRarityEnum` implement `TranslatableInterface` (French `label()`): EA choice fields and `ChoiceFilter::setTranslatableChoices()` show « Publiée », « Peu commune »…, never the case names. A non-uuid `entityId` (`/admin/card/not-a-uuid`) answers 404 through `AdminEntityIdNotFoundListener`
- Access: Requires ROLE_ADMIN

**Admin API (`/api/admin`, `src/Controller/Api/`):** one bearer token, several scopes (`AdminApiScopeEnum`: `import` → `ROLE_IMPORT_API`, `stats` → `ROLE_STATS_API`, `manage` → `ROLE_MANAGE_API`, the last one NOT ticked by default on `/admin/api`). Firewall `api_admin` (stateless, declared BEFORE `main`, so the JWT cookie listeners never see these routes) with `AdminApiAuthenticator` (`Authorization: Bearer`, any failure or missing header = 401 JSON). `access_control` order matters: `^/api/admin/stats` → `ROLE_STATS_API`, then the management paths (`cards|boosters|settings|features`, and `extensions/{slug}` with `/files|/publish|/banners` only, so `…/cards` stays import) → `ROLE_MANAGE_API`, all BEFORE `^/api/admin` → `ROLE_IMPORT_API`, and before `^/admin` and `^/`; a token lacking the scope gets a JSON 403 (`AdminApiExceptionListener` turns any HttpException under `/api/admin` into JSON, unknown paths included). The principal is an `AdminApiUser` (identifier `admin-api:<discordId of the generator>`, ONLY one role per granted scope, never `ROLE_ADMIN`): the token can never open the back-office. The token is generated from the admin page `/admin/api` (menu « API admin », `AdminApiController`, one checkbox per scope — `import` and `stats` checked by default, `manage` opt-in, at least one required —, CSRF, shown once, active scopes displayed): `AdminApiTokenManager` keeps ONLY its sha256 hash + generator + scopes + expiry in the dedicated `cache.import_api` pool (filesystem of the PHP container, key `import_api_token` kept from the import-only days — an entry without `scopes` is read as an import token —, TTL 3600 s, expiry re-checked against `ClockInterface`), one active token (generate overwrites, revoke deletes).

- **Import** (create + read only, everything created is DRAFT, meant for importing cards from the disk with `curl`, guide admin §14): `GET|POST /api/admin/extensions`, `GET|POST /api/admin/extensions/{slug}/cards` (multipart; optional `unique` / `alwaysHolo` booleans `1|0|true|false` — `alwaysHolo` defaults to true for a legendary, false otherwise, an explicit value wins; 409 + the existing row on a duplicate name — case-insensitive, per extension for cards —, 422 with `violations` per field via `ImportApiInputValidator`: `Assert\Image` png/jpeg/webp 8M, mask PNG only; SVG refused). No update/delete/publish endpoint on the import scope on purpose (see Management).
- **Stats** (read only, `StatsApiController`, `GET /api/admin/stats?period=7|30|90&sections=a,b`): `ApiStatsProvider` builds one array per `StatsSectionEnum` (`meta`, `catalogue`, `boosters`, `draws`, `players`, `activity`, `economy`, `market`, `trades`, `recycling`, `codes`, `streaks`, `universeRewards`, `notifications`) from one `StatsSectionInterface` builder each (`src/Service/Admin/Stats/Section/`, auto-tagged `app.admin_stats_section`), the whole answer cached 5 min in `cache.app` per (period, sections). Invalid `period` / unknown section = 422 `violations`. Players are exposed in clear (`discordId`, `username`): no anonymisation, by decision.
  - Rules: native SQL grouped by player/card/booster (never one query per player: `testQueryCountDoesNotGrowWithThePlayerCount`), days bucketed into Europe/Paris in SQL (`StatsDb::day()`), timestamps ISO 8601 UTC, coin amounts as `{minor, coins}` (`StatsFormat::coins()/minor()`, minor exact as string, whole coins truncated) except market prices that are whole coins in `…Coins` fields. The Youl Coin API is never called (ytcg view of the bank, like the dashboard). The dashboard numbers are REUSED, not recomputed: `EconomyStatsProvider` exposes `compareRarities()`, `buildCoinEconomy()`, `countActivePlayersPerDay()`, `countOpeningsPerDay()`, `countBoostersPerChannel()`, `countTradesPerDay()`, `aggregateWeeklyRecycles()`, `activitySql()` publicly (DAU/WAU/MAU, first/last activity and cohorts all go through `ACTIVITY_SOURCES`)
  - Computations: retention = weekly cohorts by first ACTIVITY_SOURCES day (Monday of that Paris day), J+N = active exactly on first day + N, a member only counts once that day has been reached (`RetentionCalculator`); streaks = same rule as `OpeningStreakService`, computed for every player from ONE (player, day) query (`StreakCalculator`); medians in PHP from `json_agg` price/delay lists (`StatsMath`); a sale = purchase `card_transferred` or `completed` (dashboard rule), sale delay = listing creation → purchase request; broadcast read = `notificationsSeenAt` after it or a `notification_broadcast_read` row, only players registered before it are eligible; announcement reads are matched to their notification rows by type + title + 60 s window (approximate); `holders` = `quantity > 0` (`quantity` already includes the holos)
  - Pitfalls: `DiscordUser` DOES have `createdAt` (Gedmo), exposed as `registeredAt`; « first / last activity » comes from the actions, as there is no last-seen. `meta.commit` is `null` (only `APP_VERSION` exists). A JSON-object column must go through `StatsFormat::jsonObject()` and the response is built with `new JsonResponse` (never `$this->json()`: the serializer turns `{}` into `[]`) with `JSON_PRESERVE_ZERO_FRACTION`. In tests clear `cache.app` after changing data (`StatsApiScenarioTrait`)

- **Management** (`ROLE_MANAGE_API`, `src/Controller/Api/ManageApi*Controller.php` over `AbstractManageApiController`, logic in `src/Service/Admin/Manage/*ManageService`; JSON body, multipart for files and always `POST` for files — PHP does not parse multipart on PATCH; no DELETE route on purpose = 405). Endpoints: `GET|PATCH /extensions/{slug}` (name, description, status `draft|published`, upcoming, completionRewardCoins, visualConfig), `POST /extensions/{slug}/files` (image, logo), `POST /extensions/{slug}/publish[?dryRun=1]`, `GET|POST /extensions/{slug}/banners`, `GET|PATCH /cards/{id}`, `POST /cards/{id}/files` (image, mask PNG, foil), `GET|POST /boosters`, `GET|PATCH /boosters/{id}`, `POST /boosters/{id}/files`, `GET|PATCH /settings` (`CoinSettings`), `GET /features`, `PATCH /features/{key}` (`{"enabled": bool}`, creates the missing row).
  - Rules = the back-office's: the Symfony validator runs on the whole entity after the payload is applied (`ManageApiValidator`: `ValidRarityRates`, `Positive`, `NotDepublishedWhileOwned`, unique lock callback…), plus explicit pre-checks that answer **409** (depublishing an owned card/extension via `CardDepublicationGuard` / `ExtensionDepublicationGuard`, unflagging a drawn unique, moving an owned card to another extension, duplicate name, case-insensitive: global for extensions, per extension for cards) while payload/constraint errors answer **422** `violations` per field (`ApiInput` reads typed fields, refuses unknown keys, never fails on the first). Unknown target = 404. `upcoming` stays unique (`clearUpcomingExcept` in the same transaction). Renaming an extension changes its Gedmo slug (BO behaviour).
  - `visualConfig` / `visualConfigOverride` are merged key by key (`VisualConfigPatch`: null clears a key, a null payload clears all, unknown keys and values the model would silently drop — bad enum, non-hex colour — are 422). `rarityRates` keeps only `rarities` / `holoChance` / `uniqueChance` per slot.
  - `publish` = extension + every DRAFT card in one `wrapInTransaction`, the validator cascades over all cards first (one invalid card = nothing published); `dryRun` writes nothing. `warnings` (never blocking): no card, cards without image, no booster, no claimable/purchasable booster, upcoming flag on a published extension. Boosters answer `warnings` for weighted rarities without drawable cards.
  - Audit: `ManageApiAudit` logs `admin_api.write` on the dedicated monolog channel `admin_api` (admin discordId of the token generator, route, target, `changes` field → `{from, to}`), only when something changed; no table (stdout in prod). Cache: `AdminApiCacheInvalidator` after every write — stats API keys carry a version token (`ApiStatsProvider::VERSION_KEY`, dropped to orphan every cached combination), economy dashboard keys and `daycards` are deleted. Tests: `ManageApiTestTrait` (`monolog.handler.admin_api_spy` test handler, reset at the start of the NEXT request).

### Frontend Architecture

**3D Card Rendering System:**
- **CSS**: `assets/styles/cards/` — `base.css` (3D core: perspective, shine/glare/foil layers), `holo.css` + `holo-presets.css` (holo recipes per rarity/preset, layers off outside `.interacting` for grid perf), `frame.css` (CSS card frame: name, extension logo, YOUL watermark, rarity icon — sized in `cqi` container units)
  - Rarity glows via `--card-glow` set on `.card[data-rarity=…]`: an override must target `.card` itself, not an ancestor
  - Selectors on dynamic classes / `[data-rarity]` live in plain CSS, never in a Tailwind `@layer` (purged)
- **JavaScript (Stimulus controllers in `assets/controllers/`):**
  - `card_controller.js`: lifecycle glue around `assets/lib/card_tilt.js` (pointer tracking with in-house springs, one style write per frame — no anime.js); attached via `data-controller="card"`, so dynamically rendered cards (Live Components) work too
  - `booster_opening_controller.js` (reveal sequence in draw order, tracker / set unmasking, summary, mobile aside toggle; reduced motion = straight to the summary) + `pack_opening_3d_controller.js` (three.js GLTF pack, `public/models/pack-wide.gltf`)
  - « Nouvelle carte » stamp: `parts/_new_card_tag.html.twig` + `assets/styles/cards/new-tag.css` (loaded by the layout), hidden until a controller adds `is-on` (stamp + burst + shine, static under reduced motion). The opening puts it on the big revealed card of the FIRST copy of each `newCardIds` card (not owned right before the draw), played right after the flip
- **Design system « Violet Arcade »**: tokens in `assets/styles/theme.css` (+ Tailwind palette), helpers `.btn-arcade`, `.eyebrow`, `.chip-mono`; rarity colors `--rarity-*`
- **1/1 unique mark**: ♛ (`CardRarityEnum::UNIQUE_ICON`, distinct from the rarity shapes ● ◆ ★ ★★), rendered ONLY through the `unique_icon()` Twig function (`<span class="unique-ic" aria-hidden="true">`, tinted `--soon` in `ui.css` and `admin/admin.css`), always labelled by a « 1/1 » / « Unique » text — or, in the leaderboard « 1/1 » cell, by its `.sr` column heading only — front, notifications (`UNIQUE_PULLED` icon) and admin (card list/detail `admin/field/unique_flag.html.twig`, opening/trade badges, drop rates) alike. The card frame keeps its own CSS crown (`frame.css`)
- **UI components (`assets/styles/ui.css`, light redesign)**: plain CSS port of the mockup `shared.css`, loaded BEFORE `app.css` so Tailwind utilities still override (`btn btn-p w-full`). Classes: `.btn` + `.btn-p/-g/-x/-s/-w`, `.panel`/`.hot`, `.chip` (+ `-live/-soon/-holo/-fill/-err`), `.badge`, `.soon`, `.seg(.on)`, `.dd`, `.field`, `.tab` (`aria-current="page"` = active), `.ib` (44 px icon button), `.bar > i`, `.tbl`, `.av`, `.notch/.oct/.oct-s`, `.h1/.h2/.lead/.lbl/.grad/.wrap/.ph`, rarity `.r-c/-u/-r/-l/-s` + glows `.g-*`. The mockup `.card`/`.back` are NOT ported (`.card` is the 3D card): use `.card-thumb` or `CardComponent`, and `_masked_card` for card backs. `rarity_icon()` / `CardRarityEnum::icon()` give ● ◆ ★ ★★ (never colour alone). `.btn-arcade` / `.btn-ghost` are aligned on `.btn-p` / `.btn-g`
- **Header + mobile tab bar**: `parts/_header.html.twig` (full nav from `lg`, compacted under `xl`; « Duels » from 1360 px) with `BoostersNavLink` / `TradesNavLink` live components (`variant: 'nav'|'tab'`, re-render on `inventory-changed` / `trades-changed`), wallet chip, bell, account menu (`disclosure_controller.js`: aria-expanded, Esc, arrows, outside click). Under `lg` the nav moves to `parts/_mobile_tabbar.html.twig` (outside `<header>`: Accueil, Boosters, Collection, Échanges — Univers when `trades` is OFF —, « Plus » sheet with the rest, flags respected); `body.has-tabbar` pads the page and lifts the toasts. Claims badges + bell share ONE quota query per request (`RemainingClaimsDisplay`, display only, never in a claim flow)
- **Shared partials (`templates/parts/ui/`)**, parameters documented in each file: `_page_header` (embed: eyebrow, title, lead + blocks `title`/`actions`/`aside`/`nav`), `_my_space_nav` (current, counts; wishlist/recycling/fusion flags), `_universe_tile` (extension, href, coverUrl, class, nameClass, soon + blocks `top`/`name_aside`/`content`), `_card_cell` (card or null + rarity = masked, quantity, holoQuantity, holo, interactive, wishUrl/wished = ♡ on a VISIBLE card, plus suffix, unique (1/1 mark of a masked card), holoToggleClass (« ✦ Holo » toggle), badge, artClass, state, attrs), `_profile_head` (embed: avatar, name, completion, stats + blocks `top`/`meta`/`aside`/`nav`; collection and player profile), `_universe_strip` (« Par univers »: image tiles from md, `.seg` row on mobile, `query` keeps the url filters), `_tab_icon`, `_card_thumb` (flat image + rarity glow of a VISIBLE card for list rows: recycling, fusion, shop slots, wishlist). Also `parts/_universe_progress` (bar + owned/total + « il en manque ») and `parts/_soon_tile` (striped teaser, no link). **Masking**: a universe tile / strip / banner without extension image falls back to the gradient, NEVER to a card artwork (the old `findCoverImageNamesByExtension()` fallback leaked the rarest card to players who do not own it); only the blurred upcoming teaser (`findTeaserCoverImageName()`) keeps an artwork
- **Page layouts (`assets/styles/pages.css`)**, plain CSS loaded after ui.css: home (`.home-hero`, `.act` tiles that turn into rows on mobile, `.qg-band`, `.near-row`, `.home-univ`), hub (`.hub-stats`, `.pack`, `.pack-grid`, `.booster-rates__panel`), universes (`.universe-list`, `.uni-hero`, `.set-grid` + `.set-grid--dense` = 3 columns on mobile), collection/profiles (`.profile-head`, `.strip-row/.strip-tile/.strip-segs`, `.coll-filters`, `select.dd-select` = `.dd` on a native select, `.cell__toggle/.cell__badge`), leaderboard (`.lb-table`), openings (`.luck-grid`, `.rate-row`, `.opening-row`); the opening page keeps its own `assets/styles/opening.css`. `[data-profile-filter-target][hidden]` is forced to `display: none` (display utilities would beat `hidden`)
- **Large screens + full-bleed (ui.css)**: `.wrap` is `width: 100%` (a flex item of the body column would shrink to its content) capped by `--wrap-max` (1360 → 1640 from 1800 px → 1980 from 2200 → 2480 from 2800) with `--wrap-pad`; the header content (`.site-header__inner`) follows the same container. Backgrounds, gradients and section borders are never drawn on a `.wrap`: put them on a full-width band around it (`.ph`, `.home-hero-band` with `overflow-x: clip`, `.uni-hero`). Card grids gain columns on large screens (block « Grands écrans » at the end of pages.css) instead of stretching the cards. Halos must fade out inside their own box: `radial-gradient(closest-side, …, transparent)` on a pseudo-element bigger than the element (recap best card, home stage, opening aura, trade reveal aura), or a `mask-image` fade (universe banner) — never a gradient cut by a container edge or an `overflow: hidden` parent
- **Opening reveal (`opening.css`)**: in `.is-revealing` the pack column becomes one screen (`100svh − header`), the stage stretches and is a size container (`container-type: size`), and the revealed card is sized in `cqh`/`cqi` (`--rv-chrome` = label + next + counter); from `lg` « Tes cartes » is a vertical column on the left (`--slots` = booster card count, set inline). The 3D pack follows its element with a `ResizeObserver` (zero sizes ignored)
- **Hub pack tile actions**: the `+` corner button (`data-testid="pack-claim"`) claims a free pack (yellow `shop-buy` = purchase in Youl Coin), « Ouvrir · N » (`pack-open`) sits in the tile foot; the claim button is `disabled` during the Live request (`data-loading="addAttribute(disabled)"`) and when no claim is left; shop notices (pending / error / success) render even with no pack on sale

**Asset Pipeline:**
- Uses Symfony AssetMapper (no Webpack/build step)
- Importmap manages dependencies
- Tailwind CSS for styling (carousels are the in-house `carousel` Stimulus controller). The CSS is COMPILED (symfonycasts/tailwind-bundle, binary pinned to v3.4.17): run `make tailwind.build` after any template/style change introducing utility classes, or the new classes simply don't exist
- Switching branches empties `assets/vendor/` (gitignored) → `bin/console importmap:install`

### File Uploads

**Uploaded content vs static assets — the split matters in prod:**
- `public/uploads/` = Vich-uploaded content ONLY. It is the ONLY path mounted as a volume in prod (`ytcg_uploads_data`); anything written elsewhere under `public/` is lost on the next deploy.
- `public/images/` = static, git-tracked, baked into the Docker image (holo/poke textures used by `holo-presets.css` and `FoilTextureEnum`, `card-back.svg`, `default_card.png`, `default_extension.png`). NEVER mount a volume over it: the volume would shadow the image content forever (a stale volume is exactly what made the cosmos textures 404 in prod).

**VichUploaderBundle Mappings (all under `/public/uploads/`, served at `/uploads/{mapping}/{filename}`):**
- `cards`: Main card artwork. Players get WebP variants (`card_image(card, 'thumb'|'full')` → `/uploads/variants/{variant}/{imageName}.webp`), written on the first request by `CardImageController`, then served by Caddy; never render the original in a player page
- `masks`: Foil/holo masks
- `foils`: Foil textures (per-card uploads only — the shared library uses the static `FoilTextureEnum` textures instead)
- `boosters`: Booster images
- `extensions`: Extension images
- `extension_logos`: Extension logos (card frame)
- `banners`: Universe page hero banners (ExtensionBanner)

Only `/admin/cards/batch` and the import API validate the uploaded file type today; the CRUD upload fields have no `Assert\Image` yet (see security backlog).

### Custom Doctrine Features

**Custom DQL Function:**
- `RANDOM()` function in `src/Doctrine/DBAL/FunctionNode/Random.php`
- Enables database-level randomization in queries
- Used by `CardRepository::findRandomCardId()`

### Configuration Notes

**Environment Variables (required):**
- `APP_SECRET`: kernel secret (signs Live Component checksums — an empty value 500s every page rendering one, hub and admin included)
- `DATABASE_URL`: PostgreSQL connection string
- `JWT_SECRET_KEY`: Path to JWT private key
- `JWT_PUBLIC_KEY`: Path to JWT public key
- `JWT_PASSPHRASE`: JWT key passphrase
- `JWT_COOKIE_DOMAIN`: Domain for JWT cookie
- `OAUTH_DISCORD_CLIENT_ID` / `OAUTH_DISCORD_CLIENT_SECRET`: only required by the (unused) `knpu_oauth2_client` config — OAuth is handled by the external IdP
- `MERCURE_URL` (in-container publish URL), `MERCURE_PUBLIC_URL` (browser URL, prod value in `.env`), `MERCURE_JWT_SECRET` (secret, also read by Caddy)
- `REFRESH_TOKEN_URL`: Discord OAuth2 refresh endpoint
- `LOGOUT_URL`: External logout redirect URL
- `APP_VERSION`: displayed version (set at image build)

**Docker Volumes:**
- `ytcg_db_data`: PostgreSQL data persistence
- `ytcg_caddy_data`: Caddy certificates
- `ytcg_caddy_config`: Caddy configuration
- `ytcg_uploads_data`: Vich uploads (`/app/public/uploads`) — the only app-content volume; `public/images` stays image-baked

## Development Guidelines

### Adding New Card Types or Extensions

1. Create entity via `make:entity` or manually extend existing
2. Add status enum if needed (follow CardStatusEnum pattern)
3. Create migration: `make doctrine.diff`
4. Run migration: `make doctrine.migrate` then `make doctrine.migrate.ci` (test DB)
5. Add EasyAdmin CRUD controller in `src/Controller/Admin/`
6. Register in DashboardController menu

### Modifying Card Display

- **CSS changes**: Edit `assets/styles/cards/base.css` (3D core)
- **JavaScript interactions**: Edit `assets/controllers/card_controller.js`
- **Template structure**: Edit `templates/components/CardComponent.html.twig`
- **Card selection logic**: Modify `CardRepository::findRandomCardId()`

### Adding JWT Event Listeners

All JWT listeners must:
1. Use `#[AsEventListener(event: '...')]` attribute
2. Be placed in `src/EventListener/`
3. Follow naming pattern: Jwt{EventName}.php
4. Handle stateless authentication context

### Testing Strategy

- Unit tests in `tests/Unit/`, service/repository tests against the real DB in `tests/Integration/` (KernelTestCase), HTTP + Live Component tests in `tests/Functional/`
- The test database is **PostgreSQL** (`dbname_suffix: _test`), NOT SQLite: migrate it (`make doctrine.migrate.ci`) after every migration and reload its fixtures (`make doctrine.load_fixtures.ci`) before concluding a branch is green — CI always does both
- Some functional tests depend on the CONTENT of `fixtures/test` (e.g. Bleach must stay a universe without published cards): editing it is a contract change
- **Dev fixtures** (`fixtures/dev`, see `docs/dev-fixtures.md`): prod catalogue (YoulzAssets manifests × prod stats snapshot, no prod player) + a 75-day simulated history where Barlito has a scenario ready for every feature (pending offers both ways, market, wishlist alerts, fusion, recycling, streak reward to pick, codes, notifications). GENERATED by `tools/dev-fixtures/scenario.py` (deterministic, checks the business rules) — regenerate instead of hand-editing `Opening.yaml` / `Collection.yaml`, which must stay consistent with each other. Dates go through the dev-only `ParisClockProvider` (`<parisAt(daysAgo, "HH:MM")>`, Paris day → UTC, clamped to now); entities in a notification payload are replaced by their uuid by `NotificationPayloadProcessor`
- Tests only run inside the `ytcg_php` container mounted on the main checkout → no parallel work in git worktrees
- PHPUnit 12 (`#[DataProvider]` attributes), configured in `phpunit.xml.dist`
- A green local run proves nothing when `composer.lock` changed: the container's `vendor/` is not reinstalled — CI installs from scratch

### Code Quality Standards

- PSR-12 coding standard via PHP CS Fixer
- PHPStan level 8, **zero baseline** (never reintroduce one)
- Declare strict types: `declare(strict_types=1);`
- Use typed properties and return types
- Enum over constants for fixed value sets
- Code comments in English (user-facing strings in French); no multi-line explanatory comment blocks — short one-liners stating a non-obvious constraint only
- Dev-only behaviour = a `#[When(env: 'dev')]` decorator + a var in `.env.dev`, never a flag read by prod code. `#[When]` does not exclude routes: dev routes are declared under `when@dev` in `config/routes.yaml`

## Important Notes

- **Never commit** JWT keys or .env files
- **Never modify** roles manually in database; roles are managed by JWT sync
- **Always run** `make quality` before committing. The pre-commit hook (`.claude/settings.json`) only fires when the Bash command STARTS with `git commit` — never chain `git add && git commit`
- `config/reference.php` is regenerated by Symfony on composer runs: commit it only alongside a `composer.lock` change
- Dependabot bumps can drift `symfony/*` to 8.x (it ignores `extra.symfony.require: 7.4.*`); fix with `composer update --with-all-dependencies` inside the container (Flex active)
- Dev tooling: `app:dev:forge-jwt [discordId]` (dev only) forges an auth cookie for browser checks; `/dev/card-effects` and `/dev/card-frames` are visual playgrounds
- **Use Castor** for project-specific tasks, **Make** for generic PHP tasks
- **Docker Swarm** is used (not docker-compose), use `docker stack` or Make rules
- **AssetMapper** handles frontend assets; no npm build needed
- **Custom ImageField** required for VichUploader in EasyAdmin; don't use default ImageField
