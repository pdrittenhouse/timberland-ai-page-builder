// @ts-check
/** @type {import('@docusaurus/plugin-content-docs').SidebarsConfig} */
const sidebars = {
  docsSidebar: [
    'introduction',
    'installation',
    'configuration',
    'everyday-use',
    'design-intake',
    'manual-development-handoff',
    'CONFIGURATION-EDITING',
    'privacy-and-costs',
    'troubleshooting',
    {
      type: 'category',
      label: 'Reference and operators',
      items: [
        'OPERATOR-TESTING',
        'GENERATION-VERIFICATION',
        'PROJECT-CATALOGUE',
        'DESIGN-DEVELOPMENT',
        'RENDERED-REVIEW',
        'handoff-trusted-build',
        'isolated-verification',
      ],
    },
  ],
};

module.exports = sidebars;
