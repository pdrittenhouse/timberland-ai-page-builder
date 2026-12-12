# Request help completing a design

A site editor can prepare a developer request without running a development agent or calling an AI service. This is a manual export, not a submitted/queued job, automatic dispatcher, native content save, execution grant or deployment.

## For editors

1. Describe or import the design in the page-builder sidebar. You can request help before generation, or after a reported gap. Existing design import/generation controls retain their usual provider costs; preparing/exporting this request adds no model call.
2. Open **Get help completing this design** (it opens when a generation reports missing capabilities). Choose the work area, describe a particular section/component where applicable, and say what should remain unchanged.
3. Choose **Prepare request for help**. Review the text, then **Copy request** or **Download request**. Clipboard-denied browsers expose manual selection and the download alternative.
4. Send the request to a developer, or open a Claude Code/Codex session with access to the project and paste it there. Attach the original screenshot/design file when its recorded reference cannot be accessed. No agent needs to have been running when the request was prepared.
5. The recipient verifies access/scope, works in isolation and returns the result plus exact editor continuation/install steps. Exporting the request never means that a change was applied to the original site.

Download a copy before leaving/reloading the editor. This version does not retain a server-side development job or offer cross-device resume, progress polling, worker dispatch, automated merge/apply or paid execution. A connected worker service is a later feature.

## Context and boundaries

The allowlisted snapshot contains public source site/blog/page/theme identity, original description, exact augmented direct-generation request, selected pattern IDs, available plan/reference data, original screenshot attachment identity/confidence, current proposed block tree, reported gaps and withheld context. The plan survives normal temporary-plan cleanup. Updated descriptions are explicitly distinguished from the older attempt; preparation is invalidated when relevant editor inputs change. Proposed trees and model-reported gaps are advisory and need current registration/field validation.

Absent metadata stays absent. References and IDs are source identities, not destination permission, verified asset hashes or proof of visual fidelity. No reference is fetched during preparation. There is no automatic screenshot-byte export; attach the original file where needed. Site/page existence and access must be checked by the recipient. Partial work requires a described target; global/site scope must be selected explicitly.

The exporter does not serialize the whole store, settings, editor HTML or raw provider responses. Known credential/transport fields, URL credentials, nonces and secret-bearing query parameters are excluded; obvious free-text credentials are redacted: labelled values (including values with spaces, such as a WordPress application password or `password is ...`), a secret key written after the word `secret`, AWS access/secret key examples, bearer and known token shapes, and private-key blocks. The browser and PHP sanitizers are pinned to the same synthetic corpus (`tests/fixtures/handoff-redaction-corpus.json`); URL clean-up is browser-side only. This is best-effort pattern matching, a guard against accidental exposure, not a guarantee that arbitrary prose contains no confidential material. Review before sharing.

Oversized/deep payloads fail explicitly rather than silently truncating. An optional snapshot failure never blocks/repeats generation; a visible, exported limitation asks for the original design instead of calling a shortened plan complete. Source secrets, broker keys, native tickets and destination credentials must not be added to a request.

The prompt directs the recipient to re-inspect the effective catalogue; use child-tier development by default; preserve unrelated content/settings; use real generators/field mapping/builds; refresh manifests/catalogue; and verify native rendering, behavior, accessibility and performance. Withheld context is not a missing component. It requires an explicit return summary and editor steps, and does not authorize additional paid model calls or real-site mutation.

## Verification

Run `npm run test:handoff` for formatter/privacy and actual store-action lifecycle tests. Run `npm run build` to emit the shipped editor bundle and asset metadata. Existing plugin PHP tests remain required when changing backend/localized identity fields.

The optional disposable harness mode is `tests/isolated/run.py --handoff --core-cache <copied-core> --project-cache <private-runtime-project> --output <private-output>`. It requires a task-owned OS-temporary root with `.handoff-isolated`, separate synthetic Docker DB and the built private plugin. It refuses combination with other test modes. The browser uses real Gutenberg and plugin controls; one model HTTP response is intercepted deterministically. It tests scope errors, request capture through actual store actions, original-plan cleanup, public identity, secret exclusion, current/previous intent, stale export invalidation, actual file download, clipboard API wiring/denial fallback and unchanged native post state. It does not prove real provider output quality or automatic development.

Server-owned gate, sealed-catalogue matching and the trusted build-record producer: see [handoff-trusted-build](handoff-trusted-build.md).
