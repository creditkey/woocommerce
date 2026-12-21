# Credit Key WooCommerce release source

Date: 2026-12-18

Status: proposed in SC-26330; effective after merge.

## Context

GitHub `master` and the plugin published as 2.3.2 diverged. WordPress.org SVN `tags/2.3.2` and `trunk` at r3770712 are the historical source of the published archive (SHA-256 `59225062d3e62f086e4ebee0f2f7b135df0bc44ba3417d037e532f0b8cb73c6d`). The archive is tested separately from the GitHub source.

## Decision

Use GitHub `master` as the source for future releases. Port published behaviors individually; if they conflict with an existing safeguard on `master`, preserve the safeguard. Legacy callback order numbers may be mapped only when the returned Credit Key order validates that mapping. Newly issued completion URLs still use the internal WooCommerce order ID. Retain the local Credit Key JS bundle, live checkout eligibility, callback and status safeguards, and partial refund accounting.

## Consequences

Build the package from the reviewed Git commit. Record matrix results and the package hash before publishing; make no compatibility claim for combinations without passing evidence. Do not carry `.idea/`, `assets/js/modal-mode.js`, `includes/class-wc-credit-key-modal-mode.php`, or `includes/class-wc-credit-key-promotion.php` forward from SVN. This work grants no publishing authorization.
