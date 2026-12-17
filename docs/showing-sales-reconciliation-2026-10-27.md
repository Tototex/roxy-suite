# Showing sales reconciliation - October 27, 2026

## Findings

- Audited 25 published/draft/private showings dated September 27 onward against
  canonical Woo order items, quantities, payment eligibility, and refund quantities.
- Streetfighter showing 31344 (October 30, 2:30 PM) had order 31851 pending in
  WooCommerce despite Stripe confirming a captured, unrefunded USD 24 payment
  for two tickets. The Stripe intent metadata matched the order identity.
- Wildwood showing 31333 (October 24, 7:30 PM) similarly had order 31844 pending
  despite a captured, unrefunded USD 40 payment for four tickets.
- Checkout logs recorded 512 MB memory exhaustion at the payment response times.
- On this site's CPT order storage, Woo ignored the Sales meta_query parameter:
  the showing-marker query returned 8,770 eligible orders rather than one.

## Fix and verification

Sales now translates only its scoped marker query through Woo's CPT query hook,
ANDs existing restrictions, and removes the temporary hook in finally. HPOS
retains its native meta_query. Legacy product discovery narrows candidate order
IDs before constructing Woo objects, retaining full-scan semantics if item
getter extensions are present. An empty candidate list explicitly returns no
orders rather than triggering Woo's empty-include all-order behavior.

- Passed 8 isolated query checks and 43 payment/refund regressions.
- Live candidate marker query returned exactly order 31851.
- Deployed only class-roxy-st-sales.php after verifying the prior file hash,
  retaining a private backup. Local and deployed candidate hashes match:
  `4ca99d60c8f9f0b112cb4260851521e4249002d4680921bda618d60cdb5338a2`.
- Reconciled Streetfighter using the existing Stripe response handler; no new
  charge was created. Verified processing/paid, original charge identity,
  actual processor payment timestamp, two valid tickets for the current order
  line, and the rendered Sold column equals 2. A bounded diagnostic guard
  stopped the original excessive reads before deployment; the fixed final
  response reconciliation completed with 10 metadata reads.
- No prior processing confirmation was recorded for Streetfighter. Triggered
  the standard customer processing-order confirmation after tickets were valid;
  triggering mail does not establish recipient delivery.
- Refreshed all 25 sales projections through the normal lock-protected method.
  Independent post-refresh item audit found no mismatches against eligible
  orders. Comedy remains 7; the other upcoming Streetfighter showings remain 0.

## Manager review outstanding

Wildwood order 31844 is now on hold with verified charge evidence retained.
The normal seat confirmation guard refuses confirmation after sales cutoff.
Do not bypass this guard, issue expired-show tickets, or refund the captured
payment automatically. The owner needs to decide the historical payment's
disposition; its four tickets are not currently included in Sold.

Private audit reports, before-order backups, guarded reconciliation helper,
and regression results are outside the web root in
`/home1/anrvxfmy/deploy-backups/roxy-sales-20261027/`.
