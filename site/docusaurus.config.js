// @ts-check
// Local documentation site for the plugin. The canonical content is the plugin's own docs/ folder
// (referenced below by path); this folder only holds the site's configuration. It is built and
// browsed locally. There is no publishing workflow for it.

/** @type {import('@docusaurus/types').Config} */
const config = {
  title: 'Timberland AI Page Builder',
  tagline: 'Plugin documentation',

  // Placeholder values: this site is not published anywhere.
  url: 'http://localhost',
  baseUrl: '/',
  trailingSlash: false,

  // Broken links, anchors and Markdown links fail the build.
  onBrokenLinks: 'throw',
  onBrokenAnchors: 'throw',
  markdown: {
    // .md files are CommonMark (the plugin docs contain angle-bracket text and autolinks);
    // only .mdx files are parsed as MDX.
    format: 'detect',
    hooks: {
      onBrokenMarkdownLinks: 'throw',
    },
  },

  i18n: {
    defaultLocale: 'en',
    locales: ['en'],
  },

  presets: [
    [
      'classic',
      {
        docs: {
          path: '../docs',
          routeBasePath: '/',
          sidebarPath: './sidebars.js',
        },
        blog: false,
        theme: {
          customCss: './src/css/custom.css',
        },
      },
    ],
  ],

  themeConfig: {
    navbar: {
      title: 'AI Page Builder',
      items: [
        { to: '/', label: 'Introduction', position: 'left' },
        { to: '/everyday-use', label: 'Everyday use', position: 'left' },
        { to: '/configuration', label: 'Configuration', position: 'left' },
        { to: '/troubleshooting', label: 'Troubleshooting', position: 'left' },
      ],
    },
    footer: {
      style: 'dark',
      copyright: 'Built locally from the plugin docs/ folder.',
    },
  },
};

module.exports = config;
