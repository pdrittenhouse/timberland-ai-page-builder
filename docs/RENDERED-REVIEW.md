# Isolated rendered design review

Read framework `docs/guides/rendered-design-review.md` for independent reference/profile/state contracts, actual preview markers/bindings, DOM/style/image/pixel evidence, operator artifacts, target feedback and post-change acceptance.

`FidelityReport` remains plan-to-tree coverage, not a visual design score. The framework `review:rendered` CLI and `tests/visual/design-review.mjs` runner use existing isolated preview transport. Read-only `POST /taipb/v1/project/edits/binding` uses native edit-policy scope and trusted measured inputs. No real-site editing is enabled.

Content/settings use scoped edit tickets; source changes return to the effective catalogue owner and Phase 4 development handoff. Reports/handoffs have `authorization: none`, not signed destination readiness. Unknowns and explicit deferrals never become accepted deviations.

The private `tests/isolated/run.py --review` harness exercises actual consumers, pointer/keyboard/transition frames, safe native search-form controls, scoped correction, preservation, content-aware builds and fresh checks. Independent reference frames are labelled synthetic fixtures; they never replace a real supplied design.
