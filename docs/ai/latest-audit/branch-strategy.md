# Branch strategy — 2026-12-23

Owner decision 2026-12-23: `develop` = staging, `main` = production.

| Branch | Purpose | Remote | Deploys to |
|---|---|---|---|
| `main` | Production. Changes only by an owner-approved merge from `develop`. | yes | `/var/www/luvzy/production/` (after owner approval) |
| `develop` | Release candidate / staging. Pushed only after review. | yes (after review) | `/var/www/luvzy/staging/` (`staging.luvzy.in`) |
| `backup-2` | Frozen backup. Never deleted, overwritten or force-pushed. | yes | none |
| `feature/play-billing` | Parked Google Play Billing Phase 2 (backend, app). | no (local only) | none |
| `snapshot/2026-12-23-uncommitted` | Point-in-time copy of uncommitted work. | no (local only, never push) | none |

## Rules

- No force push to any shared branch.
- Pushing `main` is a production deploy: it needs explicit owner approval each time.
- `develop` -> `main` happens by fast-forward or a merge commit after staging verification and owner sign-off; never by rewriting history.
- Feature work branches from `develop` and returns to it after review.
- The parked Play Billing branch must not be merged into `develop` until the owner releases the payment hold. It contains payment migrations (`2026_12_23_000001`, `2026_12_23_000002`).
- Every commit is reviewed (reviewer + security for risky changes) and its tests are run before push.

## Rollback

Production rollback = redeploy the previous release directory (see `rollback-plan.md`), not a git history rewrite.
