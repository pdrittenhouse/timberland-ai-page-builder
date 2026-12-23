const defaultConfig = require('@wordpress/scripts/config/webpack.config');

// The editor sidebar (index) and the conversations dashboard (dashboard) are separate bundles.
module.exports = {
    ...defaultConfig,
    entry: {
        index: './src/index.js',
        dashboard: './src/dashboard/index.js',
    },
};
