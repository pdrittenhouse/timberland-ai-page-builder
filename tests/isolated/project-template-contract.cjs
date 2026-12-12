// Compare real rendered provenance with the independent source-tier contract from the disposable installer.
const assert = require('node:assert/strict');
function assertImageTemplate(actual, expected) {
  assert.equal(typeof expected, 'string', 'intended image template must be supplied by installer');
  assert.ok(expected.startsWith('/') && expected.endsWith('/src/templates/blocks/image/image.twig'), 'intended image template is invalid');
  assert.equal(typeof actual, 'string', 'rendered image template provenance is required');
  assert.equal(actual, expected, 'image must render the independently intended source template');
}
module.exports = {assertImageTemplate};
