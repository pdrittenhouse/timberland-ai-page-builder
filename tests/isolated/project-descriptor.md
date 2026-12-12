# Project descriptor (isolated harness)

One JSON file names everything project-specific the isolated harness needs; `project_descriptor.py` validates it and every cooperating script loads it through that module (`--project-descriptor FILE` or `TAIPB_PROJECT_DESCRIPTOR`). Shape: `project-descriptor.schema.json`. An example is in the framework's `docs/operations/matrix-entrypoint.md`; `make_synthetic_project.py` generates complete synthetic projects and their descriptors.

Refusals carry a stable code (`DescriptorError.code`), asserted by `test_project_descriptor.py`:

| code | meaning |
|---|---|
| `missing-input` | no descriptor, an absent required key, or a declared source root that does not exist |
| `malformed` | invalid JSON, unknown key, bad slug / vendor path / layout, duplicate locations |
| `wrong-parent-relationship` | `themes.child_template` differs from `themes.parent`, the child source `style.css` `Template:` header names another theme, or the parent `package.json` `timberland.childTheme` names another child |
| `symlink-escape` | a declared location resolves, through a symlink, outside the workspace |
| `path-escape` | a source root path is absolute, uses `..` or `~` |
| `forbidden-destination` | an output or projection path is absolute, uses `..`/`~`, or points into a `wp-content/themes` directory; or the workspace is the home directory or contains it, is inside a protected home folder (Local Sites, Documents, Desktop, Library, Downloads) or a live theme directory, or is not under the private temporary directory |

The runtime view handed to node (`TAIPB_PROJECT_RUNTIME`, generated inside the scratch tree) and PHP (`/web/project-runtime.json`) carries theme slugs, the vendor path, the supported layouts and plugin names only; it contains no host path.

`--installed-framework` selects the physical layout and `--runtime-framework` (or the default) the development link; the runner refuses a selection the descriptor's `layouts` do not list.


`image_block_plugin: null` declares no component-plugin image tier. The disposable installer independently finds the intended image template among child, parent, the explicitly declared component plugin (if any), and framework. It records the canonical expected path; browser checks require real rendered provenance to equal it. Missing/wrong provenance fails. Development ACF inputs include the component plugin only when it is declared; null never becomes a filesystem path. The shared AI page-builder remains an application plugin, not a required component tier.

Focused controls: `python3 tests/isolated/test_project_template_contract.py` and `node --test tests/js/project-template-contract.test.mjs`. These tests are DB-free; a native browser pilot remains separate.
