# Isolated verification tools added with the reviewed-identity and installed-layout work

All of these run only against disposable, task-owned copies. None reads real credentials, a real database or a shared checkout, and none grants approval of any kind.

| Tool | What it proves |
| --- | --- |
| `tests/isolated/run.py --handoff-chain` | producer-to-application handoff in disposable WordPress (see `handoff-trusted-build.md`) |
| `tools/handoff/DisposableRootGuard.php`, `provision-disposable-root.php` | the trusted producer refuses a root the provisioner did not mark, before the loader is included |
| `tests/isolated/package-parity-check.py` | the Composer-INSTALLED framework (a real directory) equals the archives and the reviewed framework identity; 5 tamper controls |
| `tests/isolated/skill-entrypoints-check.py` | inherited agent-skill entrypoints resolve for both providers through the installed package; 5 controls |
| `tests/isolated/promotion-entry.mjs` (per-root block) | the installed framework, plugin, parent and child each equal the identity derived from reviewed base + patch + receipted build outputs + production dependencies; changed byte, extra file, missing file and mode change in every root are refused |
| `framework/src/tools/lint-regression-check.py` | the repository lint tools (red on the reviewed base itself) report no NEW finding in the candidate |

Two layouts are verified. The development layout keeps `vendor/pdrittenhouse/timberland` as a symlink (recorded as a repository reference); the installed layout has the framework as a real
extracted package in `vendor/` and no symlink anywhere. The parent's production dependency set is pinned by `parent/dependencies/production/composer.lock`.
