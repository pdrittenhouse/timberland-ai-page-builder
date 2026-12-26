// One resolver for "which framework checkout do the JavaScript tests use".
// Order: TAIPB_TEST_FRAMEWORK_ROOT (an explicit but wrong value is an error, never a fall back),
// then a sibling checkout next to this plugin's repository (`framework`, `timberland`), then a framework vendored under a theme.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const plugin = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const marker = 'src/tools/project-promotion/expected-identity.mjs';

export function frameworkRoot() {
  const chosen = process.env.TAIPB_TEST_FRAMEWORK_ROOT;
  if (chosen) {
    if (!fs.existsSync(path.join(chosen, marker))) throw new Error(`TAIPB_TEST_FRAMEWORK_ROOT=${chosen} does not contain ${marker}`);
    return path.resolve(chosen);
  }
  for (const name of ['framework', 'timberland']) {
    const candidate = path.resolve(plugin, '..', name);
    if (fs.existsSync(path.join(candidate, marker))) return candidate;
  }
  // A framework vendored under a theme: wp-content/themes/<theme>/vendor/<vendor>/<package>.
  const themes = path.resolve(plugin, '../../themes');
  for (const theme of fs.existsSync(themes) ? fs.readdirSync(themes) : []) {
    const vendor = path.join(themes, theme, 'vendor');
    for (const org of fs.existsSync(vendor) ? fs.readdirSync(vendor) : []) {
      const orgDir = path.join(vendor, org);
      if (!fs.statSync(orgDir).isDirectory()) continue;
      for (const pkg of fs.readdirSync(orgDir)) {
        const candidate = path.join(orgDir, pkg);
        if (fs.existsSync(path.join(candidate, marker))) return candidate;
      }
    }
  }
  throw new Error('No framework checkout found. Set TAIPB_TEST_FRAMEWORK_ROOT to a checkout of the framework, or place one next to this plugin as ../framework or ../timberland, or vendor it under a theme.');
}

export const frameworkUrl = (relative) => pathToFileURL(path.join(frameworkRoot(), relative)).href;
