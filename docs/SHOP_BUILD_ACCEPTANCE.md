# Shop build acceptance — v1.68.0

Scores apply to the software criteria and isolated automated checks below.
All listed criteria must pass; 10/10 does not certify a merchant account or a
live payment. Hosted CI, including deployment packaging, must pass before merge.

| Section | Software score | Completion evidence |
| --- | --- | --- |
| Public storefront | 10/10 | Real product pages, database category/search/price filtering, gallery, Load more/retry and hidden-category boundaries: `shop-store.php`, `shop-store-browser.py`, homepage browser acceptance |
| Product administration | 10/10 | Product/stock/photo/category edits, stale request protection, permissions, protected Stripe settings and redacted keys: `shop-store.php`, `shop-store-browser.py` |
| Guest and account carts | 10/10 | Native add/update/remove, account separation, guest-cookie isolation, exact login merge, replay receipts, stale revisions and CSRF: `shop-cart.php`, `shop-cart-browser.py` |
| One payment / several products | 10/10 | Atomic holds/snapshots, current price/stock review, exact signed totals and provider line proof, real shared payment intent, unique payment claims, duplicate events, uncertain creation and verified expiry/cancellation: `shop-cart.php` |
| Item receipts and after-sale work | 10/10 | Owned grouped receipts, independent fulfillment, signed item refund metadata, explicit Dashboard refund allocation, shared-payment disputes, inspected restock and same-SKU exchanges: cart/variant PHP and browser suites, existing returns/provider suites |
| Sizes, colors and SKU stock | 10/10 | Independent option price/stock, required selection, duplicate and foreign SKU rejection, reserved-stock protections, immutable purchased identity, option-bound quotes, cart and existing single checkout: `shop-variants.php`, `shop-variants-browser.py` |
| Responsive interaction and regressions | 10/10 | 1440/768/390/320px browser journeys, existing commerce/feed/Club regressions, Node/PHP/SQLite suites, safe deployment archive checks |

`tests/shop-cart.php` and `tests/shop-variants.php` include signed fixture events
and isolated Stripe/carrier transports. Browser tests use a marked disposable
application copy; transport overrides are never enabled for production HTTP.
No real charge, refund, label purchase or creator payout was performed.

Deployment acceptance still needs the operator's actual stock, product parcel
settings, Stripe test keys/webhook delivery, shipping-provider settings where
used, and an end-to-end test purchase on the deployed host. Existing products
start with zero tracked stock when imported; no stock is inferred from samples.
Product options use separate inventory and are opt-in. Cash fulfillment remains
available for products without enabled options. Exchanges are like-for-like.


Customer order notifications — 10/10 for the specified software criteria:
verified source events and rollback; recipient ownership and bell boundaries;
customer preferences; protected settings; authenticated SMTP/TLS/STARTTLS;
persistent claims and overlap protection; duplicate/source/admin-POST safety;
bounded pre-acceptance retries; post-DATA uncertainty and interrupted-send review;
admin Send test/history and responsive Load more. Evidence:
`tests/shop-notifications.php`, `tests/shop-mail-protocol.py`, and
`tests/shop-notifications-browser.py`, alongside the existing commerce suites.
Actual SMTP account/inbox delivery and installing the host cron remain deployment
acceptance; no real customer email is sent by these tests.

## Coupons — 10/10 against software acceptance criteria

1. Admin-only creation/editing with fresh role checks, CSRF, revision conflicts and idempotent saves.
2. Percentage/fixed integer discounts, minimum spend and inclusive/exclusive time boundaries.
3. Case-insensitive stable codes and draft/active/paused/archived states with audit revisions.
4. Atomic global/per-account quotas across open and paid checkouts, separated by Stripe mode.
5. Guest apply/remove and preserved account sign-in; Buy now server preview.
6. Stable per-checkout Stripe coupons/payloads and signed discount/line verification.
7. Net merchandise and affiliate estimates; explicit code/discount and gross-refund receipts.
8. Verified cancellation, safe pre-session failure recovery and retained uncertain-payment holds.
9. Discounted return approval snapshots and exact final-unit penny handling.
10. Native admin/customer browser acceptance, Load more, ownership and widths down to 320 px.

Scope: paid USD Stripe merchandise, one code per checkout; shipping/tax excluded and at least $0.50 in items remains. Fixtures verify software behavior without live card charges; configured Stripe test-mode acceptance remains a deployment check.

## Promotions — 10/10 against software acceptance criteria

1. Admin-only, CSRF-protected, idempotent and revision-checked campaign saves with audit history.
2. Real category/product targeting, searched multi-selection and Load more across the catalog.
3. Inclusive/exclusive Phoenix scheduling enforced by server reads without an open browser.
4. Deterministic best-sale pricing, option prices and database sorting from the same rules.
5. Storefront banners and actual sale filtering preserved through category/search/Load more.
6. Explicit coupon stacking; sale-first calculations and clear conflicts for excluded carts.
7. Stale-price/cart rejection before checkout, including campaign revisions.
8. Agreed price/title snapshots retained by checkout and owned receipts after withdrawal.
9. Tagged main-feed posts for all account roles; current visibility protects engagement reads.
10. Native browser acceptance, role/CSRF boundaries, deployment preservation and responsive views to 320 px.

Scope: automatic sales for Stripe products and their enabled cash option, with each discounted unit at least $0.50. External seller pricing stays with the seller. Software fixtures do not substitute for configured host/Stripe/SMTP acceptance.
