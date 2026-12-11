'use strict';
// Runtime view of the validated project descriptor (see project_descriptor.py / project-descriptor.md).
// The isolated runner writes it inside the scratch tree and points TAIPB_PROJECT_RUNTIME at it; there is NO default theme name.
const fs = require('fs');
const path = require('path');
const file = process.env.TAIPB_PROJECT_RUNTIME;
if (!file || !fs.existsSync(file)) throw new Error('TAIPB_PROJECT_RUNTIME must name the runner-generated project descriptor runtime view (no theme name is assumed)');
const view = JSON.parse(fs.readFileSync(file, 'utf8'));
for (const key of ['parent', 'child', 'vendor_path']) if (typeof view[key] !== 'string' || !view[key]) throw new Error('project runtime view lacks ' + key);
module.exports = {
  ...view,
  themeRel: (name) => 'wp-content/themes/' + name,
  // The visual configuration lives in the project cache copy of the child theme.
  visualConfigPath: () => {
    const cache = process.env.TAIPB_PROJECT_CACHE;
    if (!cache) throw new Error('TAIPB_PROJECT_CACHE is required to locate the visual configuration');
    return path.join(cache, 'wp-content/themes', view.child, view.visual_config || 'tests/visual.config.js');
  },
};
